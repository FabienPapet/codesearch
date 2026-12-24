<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Version de l'application.
 *
 * Source de vérité unique : `info.version` dans config/openapi.php (le
 * fichier de config versionnable déjà relu à chaque requête par OpenApiSpec).
 * Garder cette valeur synchronisée avec CHANGELOG.md à chaque release — la
 * page de statut (GET /status), l'en-tête X-CodeSearch-Version et la spec
 * OpenAPI affichent tous la même chaîne.
 *
 * Stateless : mémoïsé par instance de service (une valeur par noyau), relue
 * à chaud comme les autres fichiers de config.
 */
final class AppVersion
{
    private ?string $version = null;

    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    public function version(): string
    {
        if ($this->version !== null) {
            return $this->version;
        }

        $file = $this->projectDir . '/config/openapi.php';
        if (!is_readable($file)) {
            return $this->version = 'unknown';
        }

        /** @var mixed $spec */
        $spec = require $file;
        $version = is_array($spec) ? ($spec['info']['version'] ?? null) : null;

        return $this->version = is_string($version) && $version !== '' ? $version : 'unknown';
    }
}
