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
    /** @var array<string, array<string, mixed>>|null */
    private ?array $repos = null;

    public function __construct(
        private readonly string $dataDir,
        private readonly string $projectDir,
        private readonly ?string $localFileOverride = null,
    ) {
    }

    /** @return array<string, array<string, mixed>> depots configures, indexes par slug */
    public function repos(): array
    {
        if ($this->repos !== null) {
            return $this->repos;
        }

        /** @var array<string, array<string, mixed>> $repos */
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
                if (!is_array($entry)) {
                    continue;
                }
                $url = $entry['url'] ?? null;
                if (!is_string($url) || $url === '') {
                    continue;
                }
                $name = $entry['name'] ?? null;
                $entry['url'] = $url;
                $entry['slug'] = strtolower(is_string($name) && $name !== '' ? $name : self::slugForUrl($url));
                $entry['provider'] = self::providerForUrl($url);
                $entry['source'] = basename($file);
                $repos[$entry['slug']] = $entry;
            }
        }

        return $this->repos = $repos;
    }

    /** @return array<string, mixed>|null */
    public function repo(string $slug): ?array
    {
        return $this->repos()[$slug] ?? null;
    }

    /**
     * Trouve un dépôt configuré à partir d'une URL de clone (webhooks
     * entrants) : la comparaison se fait sur les URLs normalisées via
     * slugForUrl(), donc « https://host/o/r.git », « git@host:o/r » et
     * « https://host/o/r » se matchent entre eux. null si aucun match —
     * l'appelant ne doit alors rien révélé sur l'existence des dépôts.
     *
     * @return array<string, mixed>|null
     */
    public function findByUrl(string $url): ?array
    {
        $needle = self::slugForUrl($url);
        if ($needle === '') {
            return null;
        }

        foreach ($this->repos() as $entry) {
            $entryUrl = is_string($entry['url'] ?? null) ? $entry['url'] : '';
            if ($entryUrl !== '' && self::slugForUrl($entryUrl) === $needle) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Ajoute un depot au fichier local (config/repos.local.php).
     *
     * @param array<string, mixed> $entry
     */
    public function addLocalRepo(array $entry): void
    {
        $file = $this->localFile();
        $url = $entry['url'] ?? '';
        $entry['url'] = is_string($url) ? $url : '';
        $name = $entry['name'] ?? null;
        $entry['slug'] = strtolower(is_string($name) && $name !== '' ? $name : self::slugForUrl($entry['url']));
        $entry['provider'] = self::providerForUrl($entry['url']);

        $existing = [];
        if (is_readable($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                foreach ($loaded as $slug => $loadedEntry) {
                    $existing[(string) $slug] = is_array($loadedEntry) ? $loadedEntry : [];
                }
            }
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
        $this->writeLocalFile($file, self::stringKeyed($existing));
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

    /** @return array<string, mixed> */
    public function buildInfo(): array
    {
        $file = $this->buildInfoPath();
        if (is_readable($file)) {
            $info = json_decode((string) file_get_contents($file), true);
            if (is_array($info)) {
                return self::stringKeyed($info);
            }
        }

        return [];
    }

    /** @param array<string, mixed> $info */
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
        $url = self::pregReplace('#^(https?|ssh|git)://#i', '', $url);
        $url = self::pregReplace('#^git@#i', '', $url);
        $url = self::pregReplace('#[/:]#', '_', $url);
        $url = self::pregReplace('#\.git$#i', '', $url);
        $url = self::pregReplace('#_+#', '_', $url);

        return strtolower(trim($url, '_'));
    }


    public static function providerForUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            // Format scp-like (git@github.com:owner/repo) : parse_url ne
            // renvoie pas de host ; on extrait le host avant les ':'
            if (preg_match('#^git@([^:/]+)#', $url, $m) === 1) {
                $host = $m[1];
            }
        }
        $host = (string) $host;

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

        return self::pregReplace('#^https://#', 'https://' . $user . ':' . $token . '@', $url, 1);
    }

    // ---------------------------------------------------------------- interne
    /**
     * preg_replace sans surprise : le motif est interne au code, un null
     * (impossible ici) retomberait sur la chaine d'origine.
     */
    private static function pregReplace(string $pattern, string $replacement, string $subject, int $limit = -1): string
    {
        return preg_replace($pattern, $replacement, $subject, $limit) ?? $subject;
    }

    /**
     * Force les cles d'un tableau charge depuis un fichier config en string
     * (PHPStan ne peut pas connaitre la structure du fichier require).
     *
     * @param array<array-key, mixed> $array
     *
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $array): array
    {
        $out = [];
        foreach ($array as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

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
        return $this->localFileOverride ?? $this->projectDir . '/config/repos.local.php';
    }

    /** @param array<string, mixed> $repos */
    private function writeLocalFile(string $file, array $repos): void
    {
        $export = [];
        foreach ($repos as $slug => $entry) {
            // Clé = slug (minuscules) : c'est ce que removeLocalRepo() recherche.
            // Écrire une liste (clés numériques) rend la suppression impossible.
            $slugKey = strtolower(is_string($entry['slug'] ?? null) ? $entry['slug'] : (string) $slug);
            $export[$slugKey] = [
                'url' => is_string($entry['url'] ?? null) ? $entry['url'] : '',
                'name' => $slugKey,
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
