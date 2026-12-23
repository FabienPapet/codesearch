<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Clés d'API de l'API d'écriture (POST/DELETE /api/repos).
 *
 * Deux sources de configuration, fusionnées (même pattern que TokenPool) :
 *
 *  1. config/api-keys.php          (template versionné, vide par défaut)
 *  2. config/api-keys.local.php    (gitignoré, clés réelles)
 *
 * Structure d'un fichier : une simple liste de clés.
 *
 *     return ['ck_xxx', 'ck_yyy'];
 *
 * Les clés peuvent aussi venir des variables d'environnement
 * CODESEARCH_API_KEYS (liste CSV) / CODESEARCH_API_KEY (clé simple).
 *
 * Default deny : si keys() est vide (aucune clé configurée), les endpoints
 * d'écriture doivent répondre 403 — jamais d'accès non authentifié.
 *
 * La clé elle-même n'est jamais loguée : utiliser mask() pour l'affichage
 * (même convention que app:doctor pour les tokens du pool).
 *
 * Stateless : lecture à chaque appel (fichiers minuscules, aucune mise en
 * cache — la config fichier reste la source de vérité à chaud).
 */
final class ApiKeyPool
{
    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    /**
     * Toutes les clés configurées (fichiers puis env, dédoublonnées).
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = [];

        // 1. Fichiers de configuration.
        foreach ($this->configFiles() as $file) {
            foreach ($this->readKeyList($file) as $key) {
                $keys[] = $key;
            }
        }

        // 2. Environnement : CODESEARCH_API_KEYS (CSV) puis CODESEARCH_API_KEY.
        $list = getenv('CODESEARCH_API_KEYS');
        if (is_string($list) && $list !== '') {
            foreach (explode(',', $list) as $key) {
                $key = trim($key);
                if ($key !== '') {
                    $keys[] = $key;
                }
            }
        }

        $single = getenv('CODESEARCH_API_KEY');
        if (is_string($single) && $single !== '') {
            $keys[] = trim($single);
        }

        return array_values(array_unique($keys));
    }

    /**
     * Vérifie une clé fournie (en-tête X-API-Key) en temps constant contre
     * chaque clé configurée. False si aucune clé n'est configurée (default deny).
     */
    public function isValid(string $key): bool
    {
        $key = trim($key);
        if ($key === '') {
            return false;
        }

        foreach ($this->keys() as $configured) {
            if (hash_equals($configured, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Masque une clé pour les logs : seuls 4 caractères finissent visibles
     * (même convention que app:doctor pour les tokens du pool).
     */
    public static function mask(string $key): string
    {
        $length = strlen($key);

        return $length > 4 ? '…' . substr($key, -4) : '…';
    }

    /** @return list<string> */
    private function configFiles(): array
    {
        return [
            $this->projectDir . '/config/api-keys.php',
            $this->projectDir . '/config/api-keys.local.php',
        ];
    }

    /**
     * Lecture tolérante d'un fichier de clés : tableau de chaînes non vides,
     * trimées ; tout le reste est ignoré.
     *
     * @return list<string>
     */
    private function readKeyList(string $file): array
    {
        if (!is_readable($file)) {
            return [];
        }

        $config = require $file;
        if (!is_array($config)) {
            return [];
        }

        $keys = [];
        foreach ($config as $key) {
            if (is_string($key) && trim($key) !== '') {
                $keys[] = trim($key);
            }
        }

        return $keys;
    }
}