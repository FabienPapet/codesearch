<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * CORS (opt-in) : config écrite dans var/test-config/ (projectDir factice
 * du bloc when@test), supprimée à chaque tearDown. Déterministe avec Zoekt
 * up ou down : aucune route testée ne dépend du moteur.
 */
final class CorsTest extends WebTestCase
{
    private string $configDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configDir = \dirname(__DIR__, 2) . '/var/test-config/config';
        $this->cleanCors();
    }

    protected function tearDown(): void
    {
        $this->cleanCors();
        parent::tearDown();
    }

    /** @param array<string, mixed> $config */
    private function writeCors(array $config): void
    {
        if (!is_dir($this->configDir)) {
            mkdir($this->configDir, 0o755, true);
        }
        file_put_contents(
            $this->configDir . '/cors.php',
            "<?php\n\nreturn " . var_export($config, true) . ";\n"
        );
    }

    private function cleanCors(): void
    {
        $file = $this->configDir . '/cors.php';
        if (is_file($file)) {
            unlink($file);
        }
    }

    public function testNoCorsHeadersByDefault(): void
    {
        // Opt-in : aucun fichier → aucun en-tête Access-Control-*.
        $client = self::createClient();

        $client->request('GET', '/healthz', [], [], ['HTTP_ORIGIN' => 'https://allowed.example']);
        $this->assertFalse($client->getResponse()->headers->has('Access-Control-Allow-Origin'));

        $client->request('OPTIONS', '/api/search', [], [], ['HTTP_ORIGIN' => 'https://allowed.example']);
        $this->assertFalse($client->getResponse()->headers->has('Access-Control-Allow-Origin'));
    }

    public function testPreflightWithAllowedOrigin(): void
    {
        $this->writeCors([
            'allowed_origins' => ['https://allowed.example'],
            'allowed_headers' => ['X-Foo'],
        ]);

        $client = self::createClient();
        $client->request('OPTIONS', '/api/search', [], [], [
            'HTTP_ORIGIN' => 'https://allowed.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'X-Foo',
        ]);

        $response = $client->getResponse();
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('https://allowed.example', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('GET', $response->headers->get('Access-Control-Allow-Methods'));
        $this->assertSame('X-Foo', $response->headers->get('Access-Control-Allow-Headers'));
        $this->assertSame('86400', $response->headers->get('Access-Control-Max-Age'));
        $this->assertSame('Origin', $response->headers->get('Vary'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        // Header de version présent sur le preflight aussi.
        $this->assertTrue($response->headers->has('X-CodeSearch-Version'));
    }

    public function testActualRequestGetsCorsHeaders(): void
    {
        $this->writeCors([
            'allowed_origins' => ['https://allowed.example'],
        ]);

        $client = self::createClient();

        // Origine autorisée → en-têtes CORS sur la réponse réelle.
        $client->request('GET', '/healthz', [], [], ['HTTP_ORIGIN' => 'https://allowed.example']);
        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('https://allowed.example', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('Origin', $response->headers->get('Vary'));

        // Origine non listée → aucun en-tête CORS.
        $client->request('GET', '/healthz', [], [], ['HTTP_ORIGIN' => 'https://evil.example']);
        $this->assertFalse($client->getResponse()->headers->has('Access-Control-Allow-Origin'));
    }

    public function testWildcardOriginAndCredentials(): void
    {
        $this->writeCors([
            'allowed_origins' => ['*'],
            'allow_credentials' => true,
        ]);

        $client = self::createClient();

        $client->request('OPTIONS', '/api/search', [], [], [
            'HTTP_ORIGIN' => 'https://any.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);
        $response = $client->getResponse();
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('https://any.example', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('POST', $response->headers->get('Access-Control-Allow-Methods'));
        $this->assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));

        // Requête réelle avec wildcard → l'origine est renvoyée explicitement.
        $client->request('GET', '/healthz', [], [], ['HTTP_ORIGIN' => 'https://any.example']);
        $this->assertSame('https://any.example', $client->getResponse()->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $client->getResponse()->headers->get('Access-Control-Allow-Credentials'));
    }

    public function testStatusJsonExposesCorsState(): void
    {
        $client = self::createClient();

        $client->request('GET', '/status.json');
        $json = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertFalse($json['cors']['configured']);

        $this->writeCors(['allowed_origins' => ['https://allowed.example']]);
        $client->request('GET', '/status.json');
        $json = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertTrue($json['cors']['configured']);
    }
}
