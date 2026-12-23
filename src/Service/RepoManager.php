<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Gestion des depots a indexer.
 *
 * Stateless : la liste des depots vient des fichiers source config/repos.php
 * (+ config/repos.local.php, gitignoré, ecrit par l'interface). Aucun etat
 * utilisateur en base : tout est reinjectable via `make rebuild`.
 */
final class RepoManager
{
    /** @var array<string, array>|null */
    private ?array $repos = null;

    public function __construct(
        private readonly string $dataDir,
        private readonly string $projectDir,
    ) {
    }

    /** @return array<string, array> depots configures, indexes par slug */
    public function repos(): array
    {
        if ($this->repos !== null) {
            return $this->repos;
        }

        $repos = [];
        foreach ($this->configFiles() as $file) {
            if (!is_readable($file)) {
                continue;
            }
            $list = require $file;
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $entry) {
                if (!is_array($entry) || empty($entry['url'])) {
                    continue;
                }
                $entry['url'] = (string) $entry['url'];
                $entry['slug'] = strtolower((string) ($entry['name'] ?? self::slugForUrl($entry['url'])));
                $entry['provider'] = self::providerForUrl($entry['url']);
                $entry['source'] = basename($file);
                $repos[$entry['slug']] = $entry;
            }
        }

        return $this->repos = $repos;
    }

    public function repo(string $slug): ?array
    {
        return $this->repos()[$slug] ?? null;
    }

    /** Ajoute un depot au fichier local (config/repos.local.php). */
    public function addLocalRepo(array $entry): void
    {
        $file = $this->localFile();
        $entry['url'] = (string) ($entry['url'] ?? '');
        $entry['slug'] = strtolower((string) ($entry['name'] ?? self::slugForUrl($entry['url'])));
        $entry['provider'] = self::providerForUrl($entry['url']);

        $existing = is_readable($file) ? (require $file) : [];
        if (!is_array($existing)) {
            $existing = [];
        }
        $existing[$entry['slug']] = $entry;
        $this->repos = null;

        $this->writeLocalFile($file, $existing);
    }

    /** Retire un depot du fichier local. Retourne false s'il n'y etait pas. */
    public function removeLocalRepo(string $slug): bool
    {
        $file = $this->localFile();
        if (!is_readable($file)) {
            return false;
        }
        $existing = require $file;
        if (!is_array($existing) || !isset($existing[$slug])) {
            return false;
        }
        unset($existing[$slug]);
        $this->repos = null;
        $this->writeLocalFile($file, $existing);
        return true;
    }

    public function cloneDir(string $slug): string
    {
        return $this->dataDir . '/repos/' . $slug;
    }

    public function cloneExists(string $slug): bool
    {
        return is_dir($this->dataDir . '/repos/' . $slug . '/.git');
    }

    public function removeClone(string $slug): void
    {
        $dir = $this->cloneDir($slug);
        if (is_dir($dir)) {
            self::rrmdir($dir);
        }
    }

    public function dataDir(): string
    {
        return $this->dataDir;
    }

    public function zoektIndexDir(): string
    {
        return $this->dataDir . '/zoekt-index';
    }

    public function buildInfoPath(): string
    {
        return $this->dataDir . '/build-info.json';
    }

    public function buildInfo(): array
    {
        $file = $this->buildInfoPath();
        if (is_readable($file)) {
            $info = json_decode((string) file_get_contents($file), true);
            if (is_array($info)) {
                return $info;
            }
        }
        return [];
    }

    public function writeBuildInfo(array $info): void
    {
        if (!is_dir($this->dataDir)) {
            mkdir($this->dataDir, 0o755, true);
        }
        file_put_contents($this->buildInfoPath(), json_encode($info, \JSON_PRETTY_PRINT) . "\n");
    }

    // ---------------------------------------------------------------- helpers statiques

    public static function slugForUrl(string $url): string
    {
        $url = preg_replace('#^(https?|ssh|git)://#', '', $url);
        $url = preg_replace('#^git@#', '', $url);
        $url = preg_replace('#[/:]#', '_', $url);
        $url = preg_replace('#\.git$#', '', $url);
        $url = preg_replace('#_+#', '_', $url);
        return strtolower(trim((string) $url, '_'));
    }

    public static function providerForUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST) ?? '';
        return match (true) {
            str_contains($host, 'github') => 'github',
            str_contains($host, 'gitlab') => 'gitlab',
            default => 'generic',
        };
    }

    /** URL de clone avec credentials si un token est disponible. */
    public static function authUrl(string $url, string $token): string
    {
        if ($token === '' || !str_starts_with($url, 'https://')) {
            return $url;
        }
        $user = str_contains($url, 'github') ? 'x-access-token' : 'oauth2';
        return preg_replace('#^https://#', 'https://' . $user . ':' . $token . '@', $url, 1);
    }

    // ---------------------------------------------------------------- interne

    /** @return list<string> */
    private function configFiles(): array
    {
        return [
            $this->projectDir . '/config/repos.php',
            $this->localFile(),
        ];
    }

    private function localFile(): string
    {
        return $this->projectDir . '/config/repos.local.php';
    }

    /** @param array<string, array> $repos */
    private function writeLocalFile(string $file, array $repos): void
    {
        $export = [];
        foreach ($repos as $entry) {
            $export[] = [
                'url' => $entry['url'],
                'name' => $entry['slug'],
                'token_env' => $entry['token_env'] ?? null,
                'branch' => $entry['branch'] ?? null,
            ];
        }
        $code = "<?php\n\n// Genere par CodeSearch - depots ajoutes via l'interface web.\nreturn " . var_export($export, true) . ";\n";
        if (file_put_contents($file, $code) === false) {
            throw new \RuntimeException('Impossible d ecrire ' . $file);
        }
    }

    public static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) && !is_link($path) ? self::rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
