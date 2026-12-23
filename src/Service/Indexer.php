<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Process\Process;

/**
 * Orchestration de l'indexation : clone/fetch git + zoekt-git-index.
 *
 * Utilisée par les commandes app:build / app:sync et par le bouton
 * « synchroniser » de l'interface. L'index produit dans data/zoekt-index
 * est relu à chaud par zoekt-webserver (watcher fsnotify) — y compris
 * lorsque zoekt tourne dans un conteneur sidecar K8s partageant le volume.
 */
final class Indexer
{
    public function __construct(
        private readonly RepoManager $repos,
        private readonly GitManager $git,
        private readonly TokenPool $tokens,
    ) {
    }

    // ---------------------------------------------------------------- résolution des binaires

    /**
     * Trouve un binaire Zoekt : variable d'env dédiée, puis ~/go/bin, puis PATH.
     */
    public static function findBinary(string $envKey, string $name): string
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

        throw new \RuntimeException(sprintf(
            'Binaire « %s » introuvable. Installez-le (go install github.com/sourcegraph/zoekt/cmd/%s@latest), '
            . "ou définissez la variable d'environnement %s.",
            $name,
            $name,
            $envKey
        ));
    }

    public function indexBinary(): string
    {
        return self::findBinary('ZOEKT_INDEX_BIN', 'zoekt-git-index');
    }

    public function webserverBinary(): string
    {
        return self::findBinary('ZOEKT_WEBSERVER_BIN', 'zoekt-webserver');
    }

    // ---------------------------------------------------------------- indexation

    /**
     * Indexe (de façon incrémentale) un dépôt déjà cloné.
     *
     * @return array{ok: bool, error: ?string, duration_ms: int}
     */
    public function indexRepo(string $slug, ?string $branch = null): array
    {
        $cloneDir = $this->repos->cloneDir($slug);
        if (!is_dir($cloneDir . '/.git')) {
            return ['ok' => false, 'error' => 'clone absent (' . $cloneDir . ')', 'duration_ms' => 0];
        }

        $indexDir = $this->repos->zoektIndexDir();
        if (!is_dir($indexDir)) {
            mkdir($indexDir, 0o755, true);
        }

        $cmd = [
            $this->indexBinary(),
            '-index', $indexDir,
            '-incremental=true',
        ];
        if ($branch !== null && $branch !== '') {
            $cmd[] = '-branches';
            $cmd[] = $branch;
        }
        $cmd[] = $cloneDir;

        $start = microtime(true);
        $process = new Process($cmd, null, null, null, 3600);
        try {
            $process->mustRun();
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => trim($e->getMessage()),
                'duration_ms' => (int) ((microtime(true) - $start) * 1000),
            ];
        }

        return ['ok' => true, 'error' => null, 'duration_ms' => (int) ((microtime(true) - $start) * 1000)];
    }

    /**
     * Construction complète : clone (ou fetch) puis indexation de chaque dépôt configuré.
     *
     * @return array{build_id: string, built_at: string, mode: string, repos: array<string, array<string, mixed>>}
     */
    public function buildAll(?string $onlySlug = null): array
    {
        $repos = $this->filter($onlySlug);
        $results = [];
        $okCount = 0;

        foreach ($repos as $slug => $entry) {
            $result = $this->buildOne($entry);
            $results[$slug] = $result;
            $okCount += $result['ok'] ? 1 : 0;
        }

        $info = [
            'build_id' => date('Ymd-His') . '-' . getmypid(),
            'built_at' => date('c'),
            'mode' => 'incremental',
            'repos' => $results,
        ];
        $this->repos->writeBuildInfo($info);

        return $info;
    }

    /**
     * Synchro incrémentale : fetch + reset dur + re-indexation seule des dépôts changés.
     *
     * @return array{build_id: string, built_at: string, mode: string, repos: array<string, array<string, mixed>>}
     */
    public function syncAll(?string $onlySlug = null): array
    {
        $repos = $this->filter($onlySlug);
        $results = [];
        $okCount = 0;

        foreach ($repos as $slug => $entry) {
            $result = $this->syncOne($entry);
            $results[$slug] = $result;
            $okCount += $result['ok'] ? 1 : 0;
        }

        $info = [
            'build_id' => date('Ymd-His') . '-' . getmypid(),
            'built_at' => date('c'),
            'mode' => 'sync',
            'repos' => $results,
        ];
        $this->repos->writeBuildInfo($info);

        return $info;
    }

    /**
     * Clone (si absent) + indexe un dépôt.
     *
     * @param array<string, mixed> $entry
     *
     * @return array{ok: bool, commit: string, error: ?string, duration_ms: int, cloned: bool}
     */
    public function buildOne(array $entry): array
    {
        $slug = is_string($entry['slug'] ?? null) ? $entry['slug'] : '';

        try {
            $cloneDir = $this->git->clone(is_string($entry['url'] ?? null) ? $entry['url'] : '', $slug, $this->tokenFor($entry), is_string($entry['branch'] ?? null) ? $entry['branch'] : null);
        } catch (\Throwable $e) {
            return ['ok' => false, 'commit' => '', 'error' => $e->getMessage(), 'duration_ms' => 0, 'cloned' => false];
        }

        $cloned = !is_dir($cloneDir . '/.git') || $this->wasJustCloned($cloneDir);
        $commit = $this->git->head($cloneDir);
        $indexed = $this->indexRepo($slug, is_string($entry['branch'] ?? null) ? $entry['branch'] : null);

        return [
            'ok' => $indexed['ok'],
            'commit' => $commit,
            'error' => $indexed['error'],
            'duration_ms' => $indexed['duration_ms'],
            'cloned' => $cloned,
        ];
    }

    /**
     * Fetch + reset dur + indexation incrémentale d'un dépôt.
     *
     * @param array<string, mixed> $entry
     *
     * @return array{ok: bool, commit: string, error: ?string, duration_ms: int, changed: bool}
     */
    public function syncOne(array $entry): array
    {
        $slug = is_string($entry['slug'] ?? null) ? $entry['slug'] : '';

        try {
            $cloneDir = $this->git->clone(is_string($entry['url'] ?? null) ? $entry['url'] : '', $slug, $this->tokenFor($entry), is_string($entry['branch'] ?? null) ? $entry['branch'] : null);
            $sync = $this->git->sync($cloneDir, is_string($entry['branch'] ?? null) ? $entry['branch'] : null);
        } catch (\Throwable $e) {
            return ['ok' => false, 'commit' => '', 'error' => $e->getMessage(), 'duration_ms' => 0, 'changed' => false];
        }

        $commit = $this->git->head($cloneDir);
        $indexed = $this->indexRepo($slug, is_string($entry['branch'] ?? null) ? $entry['branch'] : null);

        return [
            'ok' => $indexed['ok'],
            'commit' => $commit,
            'error' => $indexed['error'],
            'duration_ms' => $indexed['duration_ms'],
            'changed' => $sync['changed'],
        ];
    }

    // ---------------------------------------------------------------- interne

    /** @return array<string, array<string, mixed>> */
    private function filter(?string $onlySlug): array
    {
        $all = $this->repos->repos();
        if ($onlySlug === null || $onlySlug === '') {
            return $all;
        }
        if (!isset($all[$onlySlug])) {
            throw new \RuntimeException('Dépôt inconnu : ' . $onlySlug);
        }

        return [$onlySlug => $all[$onlySlug]];
    }

    /**
     * Token d'acces pour une entree de depot : 'token_env' explicite en
     * priorite, sinon pool round-robin du provider (GITHUB_TOKENS/GITHUB_TOKEN).
     *
     * @param array<string, mixed> $entry
     */
    private function tokenFor(array $entry): string
    {
        $envKey = $entry['token_env'] ?? null;
        if (is_string($envKey) && $envKey !== '') {
            return (string) (getenv($envKey) ?: '');
        }

        $provider = (string) ($entry['provider'] ?? '');

        return $provider !== '' ? $this->tokens->get($provider) : '';
    }

    private function wasJustCloned(string $cloneDir): bool
    {
        // Heuristique : le HEAD a été créé il y a moins de 2 minutes.
        $headFile = $cloneDir . '/.git/HEAD';
        return is_file($headFile) && (time() - (int) filemtime($headFile)) < 120;
    }
}
