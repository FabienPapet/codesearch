<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\CorsConfig;
use PHPUnit\Framework\TestCase;

/**
 * Tests unitaires de CorsConfig : opt-in (défaut = aucun CORS), origines
 * exactes / wildcard « * », fusion config/cors.php + .local, credentials.
 * Sans kernel ni réseau.
 */
final class CorsConfigTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            \App\Service\RepoManager::rrmdir($dir);
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $files */
    private function makeConfig(array $files): CorsConfig
    {
        $dir = sys_get_temp_dir() . '/codesearch-cors-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;

        foreach ($files as $name => $contents) {
            file_put_contents($dir . '/config/' . $name, "<?php\n\nreturn " . var_export($contents, true) . ";\n");
        }

        return new CorsConfig($dir);
    }

    public function testMissingFileMeansNoCors(): void
    {
        $config = $this->makeConfig([]);

        $this->assertFalse($config->configured());
        $this->assertFalse($config->allowsOrigin('https://example.com'));
        $this->assertFalse($config->allowsOrigin(null));
        $this->assertFalse($config->allowCredentials());
        $this->assertSame([], $config->allowedOrigins());
        $this->assertSame([], $config->allowedHeaders());
    }

    public function testEmptyFileMeansNoCors(): void
    {
        $config = $this->makeConfig(['cors.php' => []]);

        $this->assertFalse($config->configured());
        $this->assertFalse($config->allowsOrigin('https://example.com'));
    }

    public function testExactOriginMatchingIsCaseInsensitive(): void
    {
        $config = $this->makeConfig([
            'cors.php' => ['allowed_origins' => ['https://Example.com']],
        ]);

        $this->assertTrue($config->configured());
        $this->assertTrue($config->allowsOrigin('https://example.com'));
        $this->assertTrue($config->allowsOrigin('https://EXAMPLE.com'));
        $this->assertFalse($config->allowsOrigin('https://evil.example.com'));
        $this->assertFalse($config->allowsOrigin('http://example.com'));
        $this->assertFalse($config->allowsOrigin(null));
        $this->assertFalse($config->allowsOrigin(''));
    }

    public function testWildcardAllowsAnyOrigin(): void
    {
        $config = $this->makeConfig([
            'cors.php' => ['allowed_origins' => ['*']],
        ]);

        $this->assertTrue($config->allowsOrigin('https://anything.example'));
        $this->assertTrue($config->allowsOrigin('http://localhost:3000'));
    }

    public function testLocalFileMergesAndOverrides(): void
    {
        $config = $this->makeConfig([
            'cors.php' => [
                'allowed_origins' => ['https://a.example'],
                'allowed_headers' => ['X-Foo'],
                'allow_credentials' => false,
            ],
            'cors.local.php' => [
                'allowed_origins' => ['https://b.example'],
                'allow_credentials' => true,
            ],
        ]);

        // La variante .local fait foi pour les clés qu'elle définit.
        $this->assertTrue($config->allowsOrigin('https://b.example'));
        $this->assertFalse($config->allowsOrigin('https://a.example'));
        $this->assertTrue($config->allowCredentials());
        // Clé non redéfinie localement : conservée du fichier source.
        $this->assertSame(['X-Foo'], $config->allowedHeaders());
    }

    public function testInvalidEntriesAreIgnored(): void
    {
        $config = $this->makeConfig([
            'cors.php' => [
                'allowed_origins' => ['https://ok.example', 42, '', null],
                'allowed_headers' => 'not-a-list',
            ],
        ]);

        $this->assertSame(['https://ok.example'], $config->allowedOrigins());
        $this->assertSame([], $config->allowedHeaders());
    }

    public function testDeduplicatesOriginsAndHeaders(): void
    {
        $config = $this->makeConfig([
            'cors.php' => [
                'allowed_origins' => ['https://a.example', 'https://a.example'],
                'allowed_headers' => ['X-Foo', ' X-Foo '],
            ],
        ]);

        $this->assertSame(['https://a.example'], $config->allowedOrigins());
        $this->assertSame(['X-Foo'], $config->allowedHeaders());
    }
}
