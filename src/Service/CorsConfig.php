<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Configuration CORS, déclarative et opt-in.
 *
 * Deux sources de configuration, fusionnées (même pattern que ApiKeyPool) :
 *
 *  1. config/cors.php          (template versionné, vide par défaut)
 *  2. config/cors.local.php    (gitignoré, valeurs réelles)
 *
 * Structure d'un fichier :
 *
 *     return [
 *         'allowed_origins'   => ['https://example.com'], // ou ['*']
 *         'allowed_headers'   => ['X-Foo', 'X-Bar'],
 *         'allow_credentials' => false,
 *     ];
 *
 * Opt-in : fichier absent ou vide → aucun en-tête Access-Control-* n'est
 * ajouté (comportement historique préservé : pas de CORS).
 *
 * Stateless : lecture à chaque appel (fichiers minuscules, aucune mise en
 * cache — la config fichier reste la source de vérité à chaud).
 */
final class CorsConfig
{
    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    public function configured(): bool
    {
        return $this->raw() !== [];
    }

    /**
     * L'origine de la requête est-elle autorisée ? False si aucune origine
     * n'est configurée (opt-in) ou si l'origine ne correspond pas. « * »
     * (wildcard) autorise toute origine.
     */
    public function allowsOrigin(?string $origin): bool
    {
        if ($origin === null || trim($origin) === '') {
            return false;
        }

        $origins = $this->allowedOrigins();
        if ($origins === []) {
            return false;
        }

        foreach ($origins as $allowed) {
            if ($allowed === '*' || strcasecmp($allowed, $origin) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Origines autorisées (fusion des fichiers, dédoublonnées).
     *
     * @return list<string>
     */
    public function allowedOrigins(): array
    {
        return $this->stringList('allowed_origins');
    }

    /**
     * En-têtes CORS autorisés en preflight (fusion des fichiers).
     *
     * @return list<string>
     */
    public function allowedHeaders(): array
    {
        return $this->stringList('allowed_headers');
    }

    public function allowCredentials(): bool
    {
        foreach ($this->rawFiles() as $file) {
            $config = $this->readFile($file);
            if (isset($config['allow_credentials']) && $config['allow_credentials'] === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function raw(): array
    {
        $merged = [];
        foreach ($this->rawFiles() as $file) {
            foreach ($this->readFile($file) as $key => $value) {
                $merged[$key] = $value; // la variante .local fait foi
            }
        }

        return $merged;
    }

    /**
     * Lecture tolérante d'un fichier de config CORS : tableau de paires
     * clé => valeur, sinon tableau vide.
     *
     * @return array<string, mixed>
     */
    private function readFile(string $file): array
    {
        if (!is_readable($file)) {
            return [];
        }

        $config = require $file;

        return is_array($config) ? $config : [];
    }

    /** @return list<string> */
    private function rawFiles(): array
    {
        return [
            $this->projectDir . '/config/cors.php',
            $this->projectDir . '/config/cors.local.php',
        ];
    }

    /**
     * Extrait une clé de la config fusionnée sous forme de liste de chaînes
     * non vides (tout le reste est ignoré).
     *
     * @return list<string>
     */
    private function stringList(string $key): array
    {
        $value = $this->raw()[$key] ?? null;
        if (!is_array($value)) {
            return [];
        }

        $list = [];
        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $list[] = trim($item);
            }
        }

        return array_values(array_unique($list));
    }
}
