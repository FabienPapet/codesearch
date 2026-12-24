<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Règles de limitation de débit (rate limiting), déclaratives et opt-in.
 *
 * Deux sources de configuration, fusionnées (même pattern que ApiKeyPool) :
 *
 *  1. config/rate-limits.php          (template versionné, vide par défaut)
 *  2. config/rate-limits.local.php    (gitignoré, règles réelles)
 *
 * Structure d'un fichier : une map de règles nommées.
 *
 *     return [
 *         'anonymous' => ['limit' => 60, 'window' => 60, 'paths' => ['/api/']],
 *         'api_key'   => ['limit' => 600, 'window' => 60],
 *     ];
 *
 * Seuls les noms de règles « anonymous » et « api_key » sont reconnus :
 * la classification d'une requête se fait par l'en-tête X-API-Key
 * (valide → api_key, sinon → anonymous ; voir RateLimitSubscriber).
 *
 * Opt-in : fichier absent ou vide → aucune limitation (aucun en-tête,
 * jamais de 429). La config fichier reste la source de vérité à chaud :
 * lecture tolérante à chaque appel, aucune mise en cache.
 */
final class RateLimitConfig
{
    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    public function configured(): bool
    {
        return $this->rules() !== [];
    }

    /**
     * Toutes les règles configurées, normalisées. Les entrées invalides
     * (limit/window manquants ou <= 0) sont ignorées.
     *
     * @return array<string, array{limit: int, window: int, paths: list<string>}>
     */
    public function rules(): array
    {
        $rules = [];
        foreach ($this->configFiles() as $file) {
            foreach ($this->readRules($file) as $name => $rule) {
                $rules[$name] = $rule; // la variante .local fait foi
            }
        }

        return $rules;
    }

    /**
     * Une règle nommée, ou null si elle n'est pas configurée.
     *
     * @return array{limit: int, window: int, paths: list<string>}|null
     */
    public function rule(string $name): ?array
    {
        return $this->rules()[$name] ?? null;
    }

    /**
     * La règle s'applique-t-elle au chemin donné ? Une règle sans « paths »
     * s'applique à tous les chemins ; sinon correspondance par préfixe.
     *
     * @param array{limit: int, window: int, paths: list<string>} $rule
     */
    public static function appliesTo(array $rule, string $path): bool
    {
        if ($rule['paths'] === []) {
            return true;
        }

        foreach ($rule['paths'] as $prefix) {
            if ($prefix !== '' && str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function configFiles(): array
    {
        return [
            $this->projectDir . '/config/rate-limits.php',
            $this->projectDir . '/config/rate-limits.local.php',
        ];
    }

    /**
     * Lecture tolérante d'un fichier de règles : map de règles valides ;
     * tout le reste est ignoré (fichier illisible, entrée mal formée…).
     *
     * @return array<string, array{limit: int, window: int, paths: list<string>}>
     */
    private function readRules(string $file): array
    {
        if (!is_readable($file)) {
            return [];
        }

        $config = require $file;
        if (!is_array($config)) {
            return [];
        }

        $rules = [];
        foreach ($config as $name => $entry) {
            if (!is_string($name) || trim($name) === '') {
                continue;
            }
            $rule = self::normalizeRule($entry);
            if ($rule !== null) {
                $rules[trim($name)] = $rule;
            }
        }

        return $rules;
    }

    /**
     * Normalise une entrée de règle : limit/window entiers >= 1, paths liste
     * optionnelle de préfixes non vides. null si l'entrée est invalide.
     *
     * @return array{limit: int, window: int, paths: list<string>}|null
     */
    private static function normalizeRule(mixed $entry): ?array
    {
        if (!is_array($entry)) {
            return null;
        }

        $limit = $entry['limit'] ?? null;
        $window = $entry['window'] ?? null;
        if (!is_int($limit) || $limit < 1 || !is_int($window) || $window < 1) {
            return null;
        }

        $paths = [];
        foreach (is_array($entry['paths'] ?? null) ? $entry['paths'] : [] as $prefix) {
            if (is_string($prefix) && trim($prefix) !== '') {
                $paths[] = trim($prefix);
            }
        }

        return ['limit' => $limit, 'window' => $window, 'paths' => $paths];
    }
}
