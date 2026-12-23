<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/**
 * Clonage / synchro des dépôts git (clones peu profonds, jetables).
 *
 * Le répertoire de clones (data/repos/) est un artefact de build :
 * `make rebuild` le recreate de zéro à partir de config/repos.php.
 */
final class GitManager
{
    public function __construct(
        private readonly string $reposDir,
    ) {
    }

    public function reposDir(): string
    {
        return $this->reposDir;
    }

    /**
     * Clone peu profond (shallow) d'un dépôt. Sans effet si déjà cloné.
     *
     * @throws \RuntimeException si le clone échoue
     */
    public function clone(string $url, string $slug, string $token = '', ?string $branch = null): string
    {
        $this->ensureDir();
        $target = $this->reposDir . '/' . $slug;

        if (is_dir($target . '/.git')) {
            return $target; // déjà cloné
        }

        $authUrl = RepoManager::authUrl($url, $token);

        $cmd = ['git', 'clone', '--depth', '1', '--single-branch'];
        if ($branch !== null && $branch !== '') {
            $cmd[] = '--branch';
            $cmd[] = $branch;
        }
        $cmd[] = $authUrl;
        $cmd[] = $target;

        $process = new Process($cmd, $this->reposDir, null, null, 900);
        try {
            $process->mustRun();
        } catch (ProcessFailedException $e) {
            throw new \RuntimeException(
                'Échec du clone de ' . $url . ' : ' . trim($e->getProcess()->getErrorOutput()),
                previous: $e
            );
        }

        return $target;
    }

    /**
     * Met à jour un clone existant (fetch + reset dur).
     *
     * @return array{old: string, new: string, changed: bool}
     */
    public function sync(string $cloneDir, ?string $branch = null): array
    {
        if (!is_dir($cloneDir . '/.git')) {
            throw new \RuntimeException('Clone introuvable : ' . $cloneDir);
        }

        $old = $this->head($cloneDir);

        $fetch = ['git', 'fetch', '--depth', '1', 'origin'];
        if ($branch !== null && $branch !== '') {
            $fetch[] = $branch;
        }
        $this->run($fetch, $cloneDir, 600);
        $this->run(['git', 'reset', '--hard', 'FETCH_HEAD'], $cloneDir, 120);

        $new = $this->head($cloneDir);

        return ['old' => $old, 'new' => $new, 'changed' => $old !== $new];
    }

    /** SHA du HEAD d'un clone ('' si indisponible). */
    public function head(string $cloneDir): string
    {
        if (!is_dir($cloneDir . '/.git')) {
            return '';
        }
        try {
            return trim($this->run(['git', 'rev-parse', 'HEAD'], $cloneDir, 30));
        } catch (\Throwable) {
            return '';
        }
    }

    public function ensureDir(): void
    {
        if (!is_dir($this->reposDir)) {
            mkdir($this->reposDir, 0o755, true);
        }
    }

    /** @param list<string> $cmd */
    private function run(array $cmd, string $cwd, int $timeout): string
    {
        $process = new Process($cmd, $cwd, null, null, $timeout);
        $process->mustRun();

        return $process->getOutput();
    }
}
