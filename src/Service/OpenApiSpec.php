<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Spécification OpenAPI 3.1 de l'API publique.
 *
 * Stateless : la spec vit dans un fichier de configuration versionnable
 * (config/openapi.php), relu à la demande — même pattern que
 * SavedSearchManager/RepoManager. Aucune étape de build, aucune base.
 */
final class OpenApiSpec
{
    /** @var array<string, mixed>|null */
    private ?array $document = null;

    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    /**
     * Le document OpenAPI complet (tableau PHP, encodable en JSON).
     *
     * @return array<string, mixed>
     */
    public function document(): array
    {
        if ($this->document !== null) {
            return $this->document;
        }

        $file = $this->projectDir . '/config/openapi.php';
        if (!is_readable($file)) {
            throw new \RuntimeException('Fichier de spec OpenAPI introuvable : ' . $file);
        }

        $document = require $file;
        /** @var array<string, mixed> $document */
        $document = is_array($document) ? $document : [];
        if ($document === []) {
            throw new \RuntimeException('config/openapi.php doit retourner un tableau.');
        }

        return $this->document = $document;
    }

    /**
     * Le document encodé en JSON (une ligne, clés d'origine).
     */
    public function json(): string
    {
        return json_encode($this->document(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }
}
