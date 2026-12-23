<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Indexer;
use App\Service\RepoManager;
use App\Service\ZoektClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:serve',
    description: "Serve l'application (et optionnellement le sidecar zoekt-webserver en mode local).",
)]
final class ServeCommand extends Command
{
    public function __construct(
        private readonly ZoektClient $zoekt,
        private readonly RepoManager $repoManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('host', null, InputOption::VALUE_REQUIRED, "Hôte d'écoute du serveur web", (string) (getenv('APP_HOST') ?: '127.0.0.1'))
            ->addOption('port', null, InputOption::VALUE_REQUIRED, 'Port du serveur web', (string) (getenv('APP_PORT') ?: '8080'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $host = (string) $input->getOption('host');
        $port = (int) $input->getOption('port');
        $spawn = getenv('ZOEKT_SPAWN') !== '0';

        /** @var list<resource> $children */
        $children = [];

        if ($spawn) {
            $zoektProc = $this->spawnZoekt($io);
            if ($zoektProc !== false) {
                $children[] = $zoektProc;
            }
            $this->waitForZoekt($io);
        } else {
            $io->writeln("<comment>ZOEKT_SPAWN=0 : zoekt-webserver tourne ailleurs (sidecar K8s) — attente qu'il soit prêt…</comment>");
            $this->waitForZoekt($io, quiet: true);
        }

        // Signal forwarding (SIGINT/SIGTERM) vers les enfants, si pcntl est dispo.
        $serverProc = $this->spawnPhpServer($host, $port, $io);
        $children[] = $serverProc;

        $this->installSignalHandlers(function () use ($children, $io): void {
            foreach ($children as $proc) {
                @proc_terminate($proc);
            }
            $io->writeln('Arrêt demandé — processus enfants terminés.');
        });

        $io->success(sprintf(
            'CodeSearch prêt sur http://%s:%d  (zoekt : %s)',
            $host === '0.0.0.0' ? '127.0.0.1' : $host,
            $port,
            $spawn ? 'lancé en enfant' : 'sidecar externe (ZOEKT_SPAWN=0)'
        ));

        // Boucle d'attente : on survit tant que le serveur web tourne.
        while (true) {
            $status = proc_get_status($serverProc);
            if (!$status['running']) {
                $io->error('Le serveur PHP est arrêté (code ' . $status['exitcode'] . ').');

                return (int) $status['exitcode'] !== 0 ? Command::FAILURE : Command::SUCCESS;
            }
            usleep(250000);
        }
    }

    /** @return resource|false */
    private function spawnZoekt(SymfonyStyle $io)
    {
        $bin = Indexer::findBinary('ZOEKT_WEBSERVER_BIN', 'zoekt-webserver');
        $addr = (string) (getenv('ZOEKT_ADDR') ?: '127.0.0.1:6070');
        $indexDir = $this->repoManager->zoektIndexDir();
        if (!is_dir($indexDir)) {
            mkdir($indexDir, 0o755, true);
        }

        $logFile = $this->repoManager->dataDir() . '/zoekt-webserver.log';
        $cmd = [$bin, '-listen', $addr, '-index', $indexDir];

        $io->writeln('<comment>zoekt-webserver : ' . $cmd[0] . ' -listen ' . $addr . ' -index ' . $indexDir . '</comment>');
        $io->writeln('<comment>log zoekt : ' . $logFile . '</comment>');

        $proc = @proc_open($cmd, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $logFile, 'a'],
            2 => ['file', $logFile, 'a'],
        ], $pipes);

        if (!is_resource($proc)) {
            $io->error('Impossible de lancer zoekt-webserver.');

            return false;
        }

        return $proc;
    }

    /** @return resource */
    private function spawnPhpServer(string $host, int $port, SymfonyStyle $io)
    {
        $publicDir = \dirname(__DIR__, 2) . '/public';
        $cmd = [PHP_BINARY, '-S', $host . ':' . $port, '-t', $publicDir, $publicDir . '/router.php'];

        $io->writeln('<comment>php -S ' . $host . ':' . $port . ' -t public</comment>');

        $proc = @proc_open($cmd, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', 'php://stdout', 'w'],
            2 => ['file', 'php://stderr', 'w'],
        ], $pipes);

        if (!is_resource($proc)) {
            $io->error('Impossible de lancer le serveur PHP intégré.');
            exit(1);
        }

        return $proc;
    }

    private function waitForZoekt(SymfonyStyle $io, bool $quiet = false): void
    {
        $deadline = time() + 30;
        while (time() < $deadline) {
            if ($this->zoekt->health()) {
                if (!$quiet) {
                    $io->writeln('<fg=green>zoekt-webserver répond (healthz ok)</>');
                }

                return;
            }
            usleep(400000);
        }
        $io->warning("Zoekt ne répond pas après 30s — l'application démarre quand même (bannière « moteur hors ligne »).");
    }

    private function installSignalHandlers(callable $onSignal): void
    {
        if (!function_exists('pcntl_signal')) {
            return; // Ctrl-C tuera déjà le groupe de processus (mode local) ; en K8s, ZOEKT_SPAWN=0 et un seul processus.
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGINT, $onSignal);
        pcntl_signal(SIGTERM, $onSignal);
    }
}
