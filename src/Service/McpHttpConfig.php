<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpFoundation\Request;

/**
 * Pool de clés du transport MCP HTTP (POST /mcp).
 *
 * Même pattern que ApiKeyPool (fichiers config fusionnés + env, default deny,
 * clé jamais loguée) mais avec un espace de clés dédié : une clé d'API
 * d'écriture ne doit pas ouvrir le transport MCP et inversement.
 *
 * Deux sources de configuration, fusionnées :
 *
 *  1. config/mcp-http.php          (template versionné, vide par défaut)
 *  2. config/mcp-http.local.php    (gitignoré, clés réelles)
 *
 * Structure d'un fichier : une simple liste de clés.
 *
 *     return ['mcp_xxx', 'mcp_yyy'];
 *
 * Les clés peuvent aussi venir des variables d'environnement
 * MCP_HTTP_KEYS (liste CSV) / MCP_HTTP_KEY (clé simple).
 *
 * Default deny : si keys() est vide (aucune clé configurée), POST /mcp doit
 * répondre 403 — le transport HTTP MCP est désactivé tant qu'aucune clé n'est
 * déclarée (même philosophie que l'API d'écriture, ADR D-016).
 */
final class McpHttpConfig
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

        // 2. Environnement : MCP_HTTP_KEYS (CSV) puis MCP_HTTP_KEY.
        $list = getenv('MCP_HTTP_KEYS');
        if (is_string($list) && $list !== '') {
            foreach (explode(',', $list) as $key) {
                $key = trim($key);
                if ($key !== '') {
                    $keys[] = $key;
                }
            }
        }

        $single = getenv('MCP_HTTP_KEY');
        if (is_string($single) && $single !== '') {
            $keys[] = trim($single);
        }

        return array_values(array_unique($keys));
    }

    /**
     * Le transport HTTP MCP est-il activé (au moins une clé configurée) ?
     * Sert aussi la page de statut (visibility opt-in, comme webhooks/clés).
     */
    public function configured(): bool
    {
        return $this->keys() !== [];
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
     * (même convention que ApiKeyPool/WebhookConfig pour les secrets).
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
            $this->projectDir . '/config/mcp-http.php',
            $this->projectDir . '/config/mcp-http.local.php',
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