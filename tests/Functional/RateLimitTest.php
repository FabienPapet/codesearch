<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Rate limiting HTTP (opt-in) : règles écrites dans var/test-config/config/
 * (projectDir factice du bloc when@test), supprimées à chaque tearDown.
 *
 * Les compteurs étant en mémoire éphémère (D-018), les tests qui comptent
 * plusieurs requêtes sur le même client appellent disableReboot() : sans
 * cela, Symfony 8 redémarre le noyau à chaque requête et les compteurs
 * repartent de zéro.
 *
 * Déterministe avec Zoekt up ou down : les routes testées (/healthz,
 * /api/saved) ne dépendent pas du moteur.
 */
final class RateLimitTest extends WebTestCase
{
    private string $configDir;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configDir = \dirname(__DIR__, 2) . '/var/test-config/config';
        foreach (['CODESEARCH_API_KEYS', 'CODESEARCH_API_KEY'] as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
        }
        $this->cleanRules();
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            $value === false ? putenv($key) : putenv($key . '=' . $value);
        }
        $this->cleanRules();
        parent::tearDown();
    }

    /** @param array<string, array<string, mixed>> $rules */
    private function writeRules(array $rules): void
    {
        if (!is_dir($this->configDir)) {
            mkdir($this->configDir, 0o755, true);
        }
        file_put_contents(
            $this->configDir . '/rate-limits.php',
            "<?php\n\nreturn " . var_export($rules, true) . ";\n"
        );
    }

    private function cleanRules(): void
    {
        $file = $this->configDir . '/rate-limits.php';
        if (is_file($file)) {
            unlink($file);
        }
    }

    public function testNoLimitingWhenUnconfigured(): void
    {
        // Opt-in : aucun fichier de règles → aucune limitation, aucun en-tête.
        $client = self::createClient();
        for ($i = 0; $i < 5; $i++) {
            $client->request('GET', '/healthz');
            $this->assertSame(200, $client->getResponse()->getStatusCode());
            $this->assertFalse($client->getResponse()->headers->has('X-RateLimit-Limit'));
        }
    }

    public function testAnonymousRuleTriggers429(): void
    {
        $this->writeRules([
            'anonymous' => ['limit' => 2, 'window' => 60],
        ]);

        $client = self::createClient();
        $client->disableReboot(); // compteurs éphémères : même noyau sur toutes les requêtes

        // Les 2 premières requêtes passent, avec en-têtes X-RateLimit-*.
        foreach ([1, 0] as $expectedRemaining) {
            $client->request('GET', '/healthz');
            $response = $client->getResponse();
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('2', $response->headers->get('X-RateLimit-Limit'));
            $this->assertSame((string) $expectedRemaining, $response->headers->get('X-RateLimit-Remaining'));
        }

        // La 3e est refusée : 429 + Retry-After + corps JSON français.
        $client->request('GET', '/healthz');
        $response = $client->getResponse();
        $this->assertSame(429, $response->getStatusCode());
        $this->assertNotFalse($response->headers->get('Retry-After'));
        $this->assertGreaterThanOrEqual(1, (int) $response->headers->get('Retry-After'));
        $this->assertSame('2', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $response->headers->get('X-RateLimit-Remaining'));

        $json = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);
        $this->assertFalse($json['ok']);
        $this->assertArrayHasKey('error', $json);
        $this->assertArrayHasKey('retry_after', $json);
        $this->assertGreaterThanOrEqual(1, $json['retry_after']);
    }

    public function testApiKeyRuleIsABucketOfItsOwn(): void
    {
        putenv('CODESEARCH_API_KEYS=ck_ratelimit_test');
        $this->writeRules([
            'anonymous' => ['limit' => 2, 'window' => 60],
            'api_key' => ['limit' => 5, 'window' => 60],
        ]);

        $client = self::createClient();
        $client->disableReboot(); // compteurs éphémères : même noyau sur toutes les requêtes

        // Requête anonymes : bloquée après 2.
        $client->request('GET', '/healthz');
        $client->request('GET', '/healthz');
        $client->request('GET', '/healthz');
        $this->assertSame(429, $client->getResponse()->getStatusCode());

        // Requête avec X-API-Key valide : compteurs séparés, jamais 429 ici.
        for ($i = 0; $i < 5; $i++) {
            $client->request('GET', '/healthz', [], [], ['HTTP_X_API_KEY' => 'ck_ratelimit_test']);
            $this->assertSame(200, $client->getResponse()->getStatusCode());
            $this->assertSame('5', $client->getResponse()->headers->get('X-RateLimit-Limit'));
        }

        // Clé invalide → classée « anonymous » donc limitée comme les anonymes.
        $client->request('GET', '/healthz', [], [], ['HTTP_X_API_KEY' => 'mauvaise-cle']);
        $this->assertSame(429, $client->getResponse()->getStatusCode());
    }

    public function testPathsRestrictionLimitsOnlyMatchingRoutes(): void
    {
        $this->writeRules([
            'anonymous' => ['limit' => 1, 'window' => 60, 'paths' => ['/api/']],
        ]);

        $client = self::createClient();
        $client->disableReboot(); // compteurs éphémères : même noyau sur toutes les requêtes

        // /healthz n'est pas préfixé par /api/ → jamais limité.
        foreach ([1, 2, 3] as $ignored) {
            $client->request('GET', '/healthz');
            $this->assertSame(200, $client->getResponse()->getStatusCode());
            $this->assertFalse($client->getResponse()->headers->has('X-RateLimit-Limit'));
        }

        // /api/saved est limité : 1re OK, 2e en 429.
        $client->request('GET', '/api/saved');
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $client->request('GET', '/api/saved');
        $this->assertSame(429, $client->getResponse()->getStatusCode());
    }

    public function testStatusJsonExposesRateLimitState(): void
    {
        // Par défaut : pas de règles.
        $client = self::createClient();
        $client->request('GET', '/status.json');
        $json = self::decodeJson((string) $client->getResponse()->getContent());
        $this->assertFalse($json['rate_limits']['configured']);
        $this->assertSame([], $json['rate_limits']['rules']);

        // Règles configurées → exposées (noms triés).
        $this->writeRules([
            'api_key' => ['limit' => 600, 'window' => 60],
            'anonymous' => ['limit' => 60, 'window' => 60],
        ]);
        $client->request('GET', '/status.json');
        $json = self::decodeJson((string) $client->getResponse()->getContent());
        $this->assertTrue($json['rate_limits']['configured']);
        $this->assertSame(['anonymous', 'api_key'], $json['rate_limits']['rules']);
    }

    /**
     * json_decode typé pour PHPStan : les valeurs restent mixtes par nature
     * (même convention que les autres tests fonctionnels).
     *
     * @return array<string, mixed>
     */
    private static function decodeJson(string $content): array
    {
        $json = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        return is_array($json) ? $json : [];
    }
}
