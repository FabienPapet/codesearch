<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Requêtes de recherche sauvegardées — configuration versionnable.
 *
 * Deux sources, fusionnées (comme RepoManager/TokenPool) :
 *
 *  1. config/saved-searches.php       (source de vérité, versionnable)
 *  2. config/saved-searches.local.php (gitignoré, préférences machine)
 *
 * Structure d'un fichier :
 *
 *     return [
 *         ['name' => 'todo-fixme', 'query' => 'TODO|FIXME', 'description' => '…'],
 *     ];
 *
 * Stateless : aucun état serveur, tout tient dans ces fichiers PHP.
 */
final class SavedSearchManager
{
    /** @var list<array{name: string, query: string, description: string}>|null */
    private ?array $cache = null;

    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    /**
     * Toutes les requêtes sauvegardées (fichier source puis fichier local).
     *
     * @return list<array{name: string, query: string, description: string}>
     */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $out = [];
        foreach ($this->configFiles() as $file) {
            foreach ($this->loadFile($file) as $entry) {
                $out[] = $entry;
            }
        }

        return $this->cache = $out;
    }

    /**
     * Recherche par nom (insensible à la casse). null si inconnu.
     *
     * @return array{name: string, query: string, description: string}|null
     */
    public function find(string $name): ?array
    {
        $needle = strtolower(trim($name));
        foreach ($this->all() as $entry) {
            if (strtolower($entry['name']) === $needle) {
                return $entry;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function configFiles(): array
    {
        return [
            $this->projectDir . '/config/saved-searches.php',
            $this->projectDir . '/config/saved-searches.local.php',
        ];
    }

    /**
     * Lecture tolérante d'un fichier de config : chaque entrée doit avoir
     * au moins name + query (chaînes non vides) ; le reste est ignoré.
     *
     * @return list<array{name: string, query: string, description: string}>
     */
    private function loadFile(string $file): array
    {
        if (!is_readable($file)) {
            return [];
        }

        $list = require $file;
        if (!is_array($list)) {
            return [];
        }

        $out = [];
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = isset($entry['name']) && is_string($entry['name']) ? trim($entry['name']) : '';
            $query = isset($entry['query']) && is_string($entry['query']) ? trim($entry['query']) : '';
            if ($name === '' || $query === '') {
                continue;
            }
            $description = isset($entry['description']) && is_string($entry['description']) ? $entry['description'] : '';
            $out[] = ['name' => $name, 'query' => $query, 'description' => $description];
        }

        return $out;
    }
}
