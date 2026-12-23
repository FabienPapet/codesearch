<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Écriture de la configuration des dépôts : ajout + indexation immédiate,
 * suppression + nettoyage de l'index/clone.
 *
 * Logique unique réutilisée par :
 *  - l'API d'écriture HTTP (POST/DELETE /api/repos, App\Controller\ApiWriteController) ;
 *  - les tools MCP add_repo / remove_repo (App\Service\McpServer).
 *
 * Stateless : l'ajout écrit dans config/repos.local.php (gitignoré, fusionné
 * à config/repos.php par RepoManager) — la config fichier reste la source de
 * vérité. L'indexation est synchrone (pas de file d'attente, par design —
 * voir ADR D-016).
 */
final class RepoWriter
{
    public function __construct(
        private readonly RepoManager $repoManager,
        private readonly Indexer $indexer,
    ) {
    }

    /**
     * Ajoute un dépôt git à la configuration puis relance son indexation.
     *
     * @throws \InvalidArgumentException si l'URL est invalide
     * @throws \RuntimeException si l'indexation échoue (le dépôt est déjà configuré)
     *
     * @return array<string, mixed>
     */
    public function add(string $url): array
    {
        $url = trim($url);
        if ($url === '' || preg_match('#^(https?://|git@|file://|ssh://)#', $url) !== 1) {
            throw new \InvalidArgumentException('URL invalide : attendu https://, git@, ssh:// ou file://.');
        }

        $this->repoManager->addLocalRepo(['url' => $url]);
        $slug = strtolower(RepoManager::slugForUrl($url));

        /** @var array<string, mixed> $entry */
        $entry = $this->repoManager->repo($slug) ?? ['url' => $url, 'slug' => $slug];

        try {
            $result = $this->indexer->buildOne($entry);
        } catch (\Throwable $e) {
            throw new \RuntimeException(sprintf(
                'Depot « %s » ajoute a la configuration, mais indexation impossible : %s',
                $slug,
                $e->getMessage()
            ), $e->getCode(), $e);
        }

        return [
            'ok' => (bool) $result['ok'],
            'slug' => $slug,
            'url' => $url,
            'provider' => (string) ($entry['provider'] ?? RepoManager::providerForUrl($url)),
            'configured' => true,
            'indexed' => (bool) $result['ok'],
            'commit' => (string) $result['commit'],
            'error' => $result['error'],
            'duration_ms' => (int) $result['duration_ms'],
            'cloned' => (bool) $result['cloned'],
        ];
    }

    /**
     * Retire un dépôt de la configuration (fichier local) + son clone et ses
     * shards d'index.
     *
     * @throws \InvalidArgumentException si le nom est vide
     * @throws \RuntimeException si le dépôt est inconnu (rien n'est retiré)
     *
     * @return array<string, mixed>
     */
    public function remove(string $name): array
    {
        $slug = strtolower(trim($name));
        if ($slug === '') {
            throw new \InvalidArgumentException('Le parametre « name » est requis.');
        }
        if (!$this->repoManager->removeLocalRepo($slug)) {
            throw new \RuntimeException(sprintf('Depot inconnu : %s (rien retire).', $slug));
        }

        $this->repoManager->removeClone($slug);
        $removedShards = $this->removeZoektShards($slug);

        return ['ok' => true, 'removed' => $slug, 'shards_removed' => $removedShards];
    }

    /**
     * Supprime les shards Zoekt d'un dépôt si le format du repertoire d index
     * le permet (fichiers par depot). Retourne le nombre de shards supprimes.
     */
    private function removeZoektShards(string $slug): int
    {
        $indexDir = $this->repoManager->zoektIndexDir();
        if (!is_dir($indexDir)) {
            return 0;
        }

        $removed = 0;
        foreach (scandir($indexDir) ?: [] as $file) {
            if ($file === '.' || $file === '..' || !is_file($indexDir . '/' . $file)) {
                continue;
            }
            if (str_contains(strtolower($file), strtolower($slug))) {
                @unlink($indexDir . '/' . $file);
                ++$removed;
            }
        }

        return $removed;
    }
}