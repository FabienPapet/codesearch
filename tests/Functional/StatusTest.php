<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\ApiKeyPool;
use App\Service\AppVersion;
use App\Service\RateLimitConfig;
use App\Service\RepoManager;
use App\Service\SavedSearchManager;
use App\Service\ZoektClient;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Page de statut : GET /status (HTML) + GET /status.json.
 *
 * Déterministe dans les deux états Zoekt : les champs structurels sont
 *toujours assertés ; les compteurs dépendant de Zoekt (dépôts indexés)
 * sont assertés de façon adaptative (null ↔ Zoekt absent, entier ↔ en ligne).
 * Les variables d'environnement d'authentification (webhooks, clés d'API)
 * sont neutralisées dans setUp pour un « non configuré » déterministe.
 */
final class StatusTest extends WebTestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['WEBHOOK_GITHUB_SECRET', 'WEBHOOK_GITHUB_TOKEN', 'WEBHOOK_GITLAB_SECRET', 'WEBHOOK_GITLAB_TOKEN', 'CODESEARCH_API_KEYS', 'CODESEARCH_API_KEY', 'MCP_HTTP_KEYS', 'MCP_HTTP_KEY'] as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            $value === false ? putenv($key) : putenv($key . '=' . $value);
        }
        parent::tearDown();
    }

    public function testStatusJsonStructureIsAlwaysPresent(): void
    {
        $client = self::createClient();
        $client->request('GET', '/status.json');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));

        $json = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);

        // Structure attendue (toujours présente, Zoekt up ou down).
        $this->assertSame(['application', 'zoekt', 'repos', 'saved_searches', 'webhooks', 'api_keys', 'mcp_http', 'rate_limits', 'cors', 'oidc'], array_keys($json));

        // Version de l'application : même source que la spec OpenAPI.
        /** @var AppVersion $appVersion */
        $appVersion = self::getContainer()->get(AppVersion::class);
        $this->assertSame($appVersion->version(), $json['application']['version']);
        $this->assertSame(\PHP_VERSION, $json['application']['php']);

        // Zoekt : booléen + adresse (le booléen reflète l'état réel du sidecar).
        /** @var ZoektClient $zoekt */
        $zoekt = self::getContainer()->get(ZoektClient::class);
        $this->assertIsBool($json['zoekt']['online']);
        $this->assertSame($zoektOnline = $zoekt->health(), $json['zoekt']['online']);
        $this->assertSame($zoekt->baseUrl(), $json['zoekt']['address']);

        // Dépôts : configurés = config fichier ; indexés = null si Zoekt absent.
        /** @var RepoManager $repoManager */
        $repoManager = self::getContainer()->get(RepoManager::class);
        $this->assertSame(count($repoManager->repos()), $json['repos']['configured']);
        if ($zoektOnline) {
            $this->assertIsInt($json['repos']['indexed']);
            $this->assertSame(count($zoekt->repos()), $json['repos']['indexed']);
        } else {
            $this->assertNull($json['repos']['indexed']);
        }

        // Contenu : requêtes sauvegardées (config versionnable).
        /** @var SavedSearchManager $savedSearches */
        $savedSearches = self::getContainer()->get(SavedSearchManager::class);
        $this->assertSame(count($savedSearches->all()), $json['saved_searches']);

        // Déterministe : env neutralisées dans setUp → « non configuré ».
        $this->assertFalse($json['webhooks']['configured']);
        $this->assertFalse($json['api_keys']['configured']);
        $this->assertFalse($json['mcp_http']['configured']);

        // Opt-in : rate limiting et CORS désactivés par défaut en test.
        $this->assertFalse($json['rate_limits']['configured']);
        $this->assertSame([], $json['rate_limits']['rules']);
        $this->assertFalse($json['cors']['configured']);
    }

    public function testStatusJsonCarriesVersionHeader(): void
    {
        $client = self::createClient();
        $client->request('GET', '/status.json');

        /** @var AppVersion $appVersion */
        $appVersion = self::getContainer()->get(AppVersion::class);
        $this->assertSame($appVersion->version(), $client->getResponse()->headers->get('X-CodeSearch-Version'));
    }

    public function testVersionHeaderOnOtherEndpoints(): void
    {
        $client = self::createClient();

        /** @var AppVersion $appVersion */
        $appVersion = self::getContainer()->get(AppVersion::class);
        $version = $appVersion->version();

        foreach (['/healthz', '/metrics'] as $path) {
            $client->request('GET', $path);
            $this->assertSame($version, $client->getResponse()->headers->get('X-CodeSearch-Version'), 'header sur ' . $path);
        }
    }

    public function testStatusHtmlPage(): void
    {
        $client = self::createClient();
        $client->request('GET', '/status');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));

        /** @var AppVersion $appVersion */
        $appVersion = self::getContainer()->get(AppVersion::class);
        $this->assertSame($appVersion->version(), $response->headers->get('X-CodeSearch-Version'));

        $html = (string) $response->getContent();
        $this->assertStringContainsString('Statut', $html);
        $this->assertStringContainsString($appVersion->version(), $html);
        $this->assertStringContainsString(\PHP_VERSION, $html);
        $this->assertStringContainsString('/status.json', $html);

        // État Zoekt affiché en français, selon l'état réel du sidecar.
        /** @var ZoektClient $zoekt */
        $zoekt = self::getContainer()->get(ZoektClient::class);
        $this->assertStringContainsString($zoekt->health() ? 'en ligne' : 'hors ligne', $html);

        // Rate limiting / CORS : mention « désactivé » par défaut.
        $this->assertStringContainsString('désactivé', $html);
    }

    public function testStatusReflectsConfiguredSecrets(): void
    {
        // Les env d'authentification alimentent le statut (oui/non).
        putenv('CODESEARCH_API_KEYS=ck_status_test');
        putenv('WEBHOOK_GITHUB_SECRET=hmac-status-test');
        putenv('MCP_HTTP_KEYS=mcp_status_test');

        $client = self::createClient();
        $client->request('GET', '/status.json');

        $json = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertTrue($json['api_keys']['configured']);
        $this->assertTrue($json['webhooks']['configured']);
        $this->assertTrue($json['mcp_http']['configured']);

        // Cohérence avec les services sous-jacentes.
        /** @var RateLimitConfig $rateLimitConfig */
        $rateLimitConfig = self::getContainer()->get(RateLimitConfig::class);
        /** @var ApiKeyPool $apiKeyPool */
        $apiKeyPool = self::getContainer()->get(ApiKeyPool::class);
        $this->assertSame([], $rateLimitConfig->rules());
        $this->assertNotSame([], $apiKeyPool->keys());
    }
}
