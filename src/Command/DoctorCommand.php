<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\RepoManager;
use App\Service\TokenPool;
use App\Service\ZoektClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * app:doctor — diagnostic complet de l'installation, sans rien écrire :
 *
 *   (a) binaires zoekt-webserver / zoekt-git-index (PATH, ~/go/bin, env)
 *   (b) sonde health/ready du sidecar Zoekt (ZOEKT_ADDR)
 *   (c) ping de chaque token du pool (GitHub /user, GitLab /api/v4/user)
 *   (d) atteignabilité de chaque dépôt configuré (git ls-remote)
 *   (e) writable de data/
 *
 * Code de sortie : 0 si tout ce qui a été testé est OK, 1 sinon.
 */
#[AsCommand(
    name: 'app:doctor',
    description: "Diagnostique l'installation : binaires Zoekt, sidecar, tokens d'API, dépôts configurés, writabilité de data/.",
)]
final class DoctorCommand extends Command
{
    public function __construct(
        private readonly RepoManager $repoManager,
        private readonly TokenPool $tokens,
        private readonly ZoektClient $zoekt,
        private readonly HttpClientInterface $http,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('skip-network', null, InputOption::VALUE_NONE, 'Ne tester que les éléments locaux (binaires, sidecar Zoekt, writabilité data/)')
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Timeout réseau en secondes (défaut : 10)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $skipNetwork = (bool) $input->getOption('skip-network');
        $timeoutOption = $input->getOption('timeout');
        $timeout = is_string($timeoutOption) && ctype_digit($timeoutOption) && (int) $timeoutOption > 0
            ? (int) $timeoutOption
            : 10;

        $failures = 0;

        // -------------------------------------------------- (a) binaires
        $io->section('(a) Binaires Zoekt');
        foreach (['zoekt-webserver' => 'ZOEKT_WEBSERVER_BIN', 'zoekt-git-index' => 'ZOEKT_INDEX_BIN'] as $name => $envKey) {
            $path = $this->findBinary($envKey, $name);
            $failures += $this->report($io, $name, $path !== null, $path !== null ? $path : 'introuvable (PATH, ~/go/bin, ' . $envKey . ')');
        }

        // -------------------------------------------------- (b) Zoekt health/ready
        // (aussi testé avec --skip-network : la sonde vise 127.0.0.1, pas l'extérieur)
        $io->section('(b) Sidecar Zoekt (' . $this->zoekt->baseUrl() . ')');
        $health = $this->zoekt->health();
        $ready = $this->zoekt->ready();
        $failures += $this->report($io, 'healthz', $health, $health ? 'ok' : 'injoignable');
        $failures += $this->report($io, 'readyz', $ready, $ready ? 'ok' : 'non prêt');

        // -------------------------------------------------- (e) writable data/
        $io->section('(e) Writabilité de data/');
        $dataDir = $this->repoManager->dataDir();
        $dataOk = is_dir($dataDir) ? is_writable($dataDir) : is_writable(dirname($dataDir) ?: '/');
        $failures += $this->report($io, 'data/', $dataOk, $dataDir . ($dataOk ? ' ( writable)' : ' (non writable)'));

        if ($skipNetwork) {
            $io->note("--skip-network : tokens d'API et dépôts git non testés.");

            return $failures === 0 ? Command::SUCCESS : Command::FAILURE;
        }

        // -------------------------------------------------- (c) tokens du pool
        $io->section("(c) Tokens d'API");
        $providers = $this->tokens->providers();
        foreach (['github', 'gitlab'] as $provider) {
            if (!in_array($provider, $providers, true)) {
                $providers[] = $provider;
            }
        }
        foreach ($providers as $provider) {
            $tokens = $this->tokens->tokensFor($provider);
            if ($tokens === []) {
                $io->writeln(sprintf('  <fg=yellow>–</> %s : aucun token configuré (accès anonyme)', $provider));
                continue;
            }
            foreach ($tokens as $token) {
                $masked = '…' . substr($token, -4);
                $status = $this->pingToken($provider, $token, $timeout);
                $failures += $this->report($io, sprintf('%s token %s', $provider, $masked), $status === 'ok', $status);
            }
        }

        // -------------------------------------------------- (d) dépôts configurés
        $io->section('(d) Dépôts configurés (git ls-remote, timeout ' . $timeout . 's)');
        $repos = $this->repoManager->repos();
        if ($repos === []) {
            $io->writeln('  <fg=yellow>–</> aucun dépôt configuré (config/repos.php)');
        }
        foreach ($repos as $slug => $repo) {
            $url = is_string($repo['url'] ?? null) ? $repo['url'] : '';
            $token = $this->tokenForRepo($repo);
            $authUrl = RepoManager::authUrl($url, $token);
            $process = new Process(['git', 'ls-remote', '--exit-code', $authUrl, 'HEAD'], null, null, null, $timeout);
            try {
                $process->mustRun();
                $head = trim(explode("\t", trim($process->getOutput()))[0]);
                $failures += $this->report($io, $slug, true, substr($head, 0, 12) !== '' ? $url . ' @ ' . substr($head, 0, 12) : $url);
            } catch (\Throwable $e) {
                $failures += $this->report($io, $slug, false, 'inaccessible : ' . trim($this->firstLine($e->getMessage())));
            }
        }

        if ($failures === 0) {
            $io->success('Diagnostic complet : tout est OK.');

            return Command::SUCCESS;
        }

        $io->error(sprintf('Diagnostic : %d problème(s) détecté(s).', $failures));

        return Command::FAILURE;
    }

    /**
     * Trouve un binaire : variable d'env dédiée, puis ~/go/bin, puis PATH
     * (même logique qu'Indexer::findBinary, sans exception si absent).
     */
    private function findBinary(string $envKey, string $name): ?string
    {
        $env = getenv($envKey);
        if (is_string($env) && $env !== '' && @is_executable($env)) {
            return $env;
        }

        $home = getenv('HOME') ?: '';
        if ($home !== '' && @is_executable($home . '/go/bin/' . $name)) {
            return $home . '/go/bin/' . $name;
        }

        foreach (explode(':', getenv('PATH') ?: '') as $dir) {
            if ($dir !== '' && @is_executable($dir . '/' . $name)) {
                return $dir . '/' . $name;
            }
        }

        return null;
    }

    /**
     * Ping d'un token : 'ok', '401', '403', 'rate-limited (429)', 'injoignable'…
     * Le token n'est jamais divulgué (seulement ses 4 derniers caractères,
     * déjà masqués par l'appelant).
     */
    private function pingToken(string $provider, string $token, int $timeout): string
    {
        $provider = strtolower($provider);
        $base = $provider === 'gitlab'
            ? rtrim((string) (getenv('GITLAB_URL') ?: 'https://gitlab.com'), '/') . '/api/v4/user'
            : 'https://api.github.com/user';

        try {
            $response = $this->http->request('GET', $base, [
                'headers' => $provider === 'gitlab'
                    ? ['PRIVATE-TOKEN' => $token]
                    : ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/vnd.github+json'],
                'timeout' => $timeout,
                'max_duration' => $timeout . 's',
                'http_errors' => false,
            ]);
            $status = $response->getStatusCode();
        } catch (\Throwable $e) {
            return 'injoignable (' . trim($this->firstLine($e->getMessage())) . ')';
        }

        return match (true) {
            $status >= 200 && $status < 300 => 'ok',
            $status === 401 => '401 (token refusé)',
            $status === 403 => '403 (interdit / rate-limit)',
            $status === 429 => 'rate-limited (429)',
            default => 'HTTP ' . $status,
        };
    }

    /** @param array<string, mixed> $repo */
    private function tokenForRepo(array $repo): string
    {
        $envName = $repo['token_env'] ?? null;
        if (is_string($envName) && $envName !== '') {
            $env = getenv($envName);

            return is_string($env) ? trim($env) : '';
        }

        $provider = is_string($repo['provider'] ?? null) ? $repo['provider'] : '';

        return $this->tokens->get($provider);
    }

    private function firstLine(string $message): string
    {
        $line = trim(explode("\n", $message)[0]);

        return $line !== '' ? $line : '(pas de message)';
    }

    /** Affiche une ligne de diagnostic ; retourne 1 si c'est un échec. */
    private function report(SymfonyStyle $io, string $label, bool $ok, string $detail): int
    {
        $io->writeln(sprintf('  %s %s — %s', $ok ? '<fg=green>✓</>' : '<fg=red>✗</>', $label, $detail));

        return $ok ? 0 : 1;
    }
}
