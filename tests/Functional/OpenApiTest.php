<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Documentation API : spec OpenAPI 3.1 (config/openapi.php) servie sur
 * /api/openapi.json + page Redoc sur /api/doc.
 */
final class OpenApiTest extends WebTestCase
{
    public function testOpenApiJsonServesTheSpec(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/openapi.json');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));

        $spec = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($spec);
        $this->assertSame('3.1.0', $spec['openapi']);
        $this->assertSame('CodeSearch', $spec['info']['title']);
        $this->assertArrayHasKey('paths', $spec);

        // La surface publique documentée correspond aux routes réelles.
        foreach ([
            '/api/search', '/api/repos', '/api/browse', '/api/saved',
            '/metrics', '/opensearch.xml', '/badge.svg', '/badge/{repo}.svg',
            '/widget', '/widget/search', '/healthz', '/file', '/file/raw',
            '/api/openapi.json', '/api/doc',
            '/api/repos/{name}', '/webhook/github', '/webhook/gitlab',
        ] as $path) {
            $this->assertArrayHasKey($path, $spec['paths'], 'path manquant dans la spec : ' . $path);
        }
    }

    public function testWriteApiAndWebhookOperationsAreDocumented(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/openapi.json');

        $spec = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($spec);

        // Opérations d'écriture + webhooks présents avec la bonne méthode.
        $this->assertArrayHasKey('post', $spec['paths']['/api/repos']);
        $this->assertArrayHasKey('delete', $spec['paths']['/api/repos/{name}']);
        $this->assertArrayHasKey('post', $spec['paths']['/webhook/github']);
        $this->assertArrayHasKey('post', $spec['paths']['/webhook/gitlab']);

        // Schémas de sécurité X-API-Key + Bearer OIDC déclarés et référencés
        // par l'API d'écriture (issue #3 : les deux mécanismes sont acceptés).
        $this->assertArrayHasKey('apiKey', $spec['components']['securitySchemes']);
        $this->assertSame('X-API-Key', $spec['components']['securitySchemes']['apiKey']['name']);
        $this->assertArrayHasKey('bearerAuth', $spec['components']['securitySchemes']);
        $this->assertSame('bearer', $spec['components']['securitySchemes']['bearerAuth']['scheme']);
        $this->assertSame([['apiKey' => []], ['bearerAuth' => []]], $spec['paths']['/api/repos']['post']['security']);
        $this->assertSame([['apiKey' => []], ['bearerAuth' => []]], $spec['paths']['/api/repos/{name}']['delete']['security']);
    }

    public function testOpenApiJsonIsOneLineAndMatchesTheConfigFile(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/openapi.json');

        $content = (string) $client->getResponse()->getContent();
        $this->assertStringNotContainsString("\n", $content);

        // La spec servie est bien celle du fichier de configuration versionnable
        // (comparaison sémantique : les flags d'encodage de JsonResponse —
        // JSON_HEX_* par défaut — n'intéressent pas le test).
        $fromFile = require \dirname(__DIR__, 2) . '/config/openapi.php';
        $served = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame($fromFile, $served);
    }

    public function testApiSearchPathDocumentsQueryParameters(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/openapi.json');

        $spec = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($spec);

        /** @var array<string, mixed> $search */
        $search = $spec['paths']['/api/search'];
        $this->assertIsArray($search['get']);
        /** @var list<array<string, mixed>> $parameters */
        $parameters = $search['get']['parameters'];
        $names = array_column($parameters, 'name');
        $this->assertContains('q', $names);
        $this->assertContains('num', $names);
        $this->assertContains('ctx', $names);
    }

    public function testDocPageRendersRedocFromCdn(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/doc');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));

        $body = (string) $response->getContent();
        $this->assertStringContainsString('redoc.standalone.js', $body);
        $this->assertStringContainsString('unpkg.com/redoc', $body);
        $this->assertStringContainsString('/api/openapi.json', $body);
        $this->assertStringContainsString('<redoc', $body);
    }
}
