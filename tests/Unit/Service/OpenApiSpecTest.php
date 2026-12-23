<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\OpenApiSpec;
use PHPUnit\Framework\TestCase;

/**
 * Spec OpenAPI : le document est un fichier de configuration versionnable
 * (config/openapi.php), relu à la demande — testé sans kernel ni réseau.
 */
final class OpenApiSpecTest extends TestCase
{
    public function testDocumentIsValidOpenApi31(): void
    {
        $spec = (new OpenApiSpec(\dirname(__DIR__, 3)))->document();

        $this->assertSame('3.1.0', $spec['openapi']);
        $this->assertSame('CodeSearch', $spec['info']['title']);
        $this->assertArrayHasKey('version', $spec['info']);
        $this->assertArrayHasKey('servers', $spec);
        $this->assertNotEmpty($spec['servers']);
        $this->assertArrayHasKey('paths', $spec);
    }

    public function testDocumentCoversThePublicHttpSurface(): void
    {
        $paths = (new OpenApiSpec(\dirname(__DIR__, 3)))->document()['paths'];

        // Lectures publiques (GET) — toutes les routes historiques.
        foreach ([
            '/api/search', '/api/repos', '/api/browse', '/api/saved',
            '/metrics', '/opensearch.xml', '/badge.svg', '/badge/{repo}.svg',
            '/widget', '/widget/search', '/healthz', '/file', '/file/raw',
            '/api/openapi.json', '/api/doc',
        ] as $path) {
            $this->assertArrayHasKey($path, $paths, 'path documenté manquant : ' . $path);
            $this->assertArrayHasKey('get', $paths[$path], 'GET documenté manquant : ' . $path);
        }

        // Écriture (POST /api/repos) + webhooks entrants (POST).
        $this->assertArrayHasKey('post', $paths['/api/repos'], 'POST documenté manquant : /api/repos');
        $this->assertArrayHasKey('delete', $paths['/api/repos/{name}'], 'DELETE documenté manquant : /api/repos/{name}');
        $this->assertArrayHasKey('post', $paths['/webhook/github'], 'POST documenté manquant : /webhook/github');
        $this->assertArrayHasKey('post', $paths['/webhook/gitlab'], 'POST documenté manquant : /webhook/gitlab');
    }

    public function testJsonEncodesTheDocument(): void
    {
        $spec = new OpenApiSpec(\dirname(__DIR__, 3));

        $json = $spec->json();
        $this->assertStringNotContainsString("\n", $json);
        $this->assertSame($spec->document(), json_decode($json, true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testMissingConfigFileThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        (new OpenApiSpec(\dirname(__DIR__, 3) . '/does-not-exist'))->document();
    }
}
