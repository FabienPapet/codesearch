<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\RateLimitConfig;
use PHPUnit\Framework\TestCase;

/**
 * Tests unitaires de RateLimitConfig : lecture tolérante (fichier absent,
 * entrée invalide ignorée), fusion config/rate-limits.php + .local (la
 * variante locale fait foi), normalisation limit/window/paths.
 * Sans kernel ni réseau.
 */
final class RateLimitConfigTest extends TestCase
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

    /**
     * @param array<string, mixed> $files
     */
    private function makeProjectDir(array $files): string
    {
        $dir = sys_get_temp_dir() . '/codesearch-rlcfg-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;

        foreach ($files as $name => $contents) {
            file_put_contents($dir . '/config/' . $name, "<?php\n\nreturn " . var_export($contents, true) . ";\n");
        }

        return $dir;
    }

    public function testMissingFileMeansNotConfigured(): void
    {
        $dir = $this->makeProjectDir([]);
        $config = new RateLimitConfig($dir);

        $this->assertFalse($config->configured());
        $this->assertSame([], $config->rules());
        $this->assertNull($config->rule('anonymous'));
    }

    public function testEmptyFileMeansNotConfigured(): void
    {
        $config = new RateLimitConfig($this->makeProjectDir(['rate-limits.php' => []]));

        $this->assertFalse($config->configured());
    }

    public function testRulesAreNormalized(): void
    {
        $config = new RateLimitConfig($this->makeProjectDir([
            'rate-limits.php' => [
                'anonymous' => ['limit' => 60, 'window' => 60],
                'api_key' => ['limit' => 600, 'window' => 60, 'paths' => [' /api/ ', '', 42]],
            ],
        ]));

        $this->assertTrue($config->configured());
        $this->assertSame([
            'limit' => 60,
            'window' => 60,
            'paths' => [],
        ], $config->rule('anonymous'));
        // paths : préfixes trimés, entrées non-chaînes ignorées.
        $this->assertSame(['limit' => 600, 'window' => 60, 'paths' => ['/api/']], $config->rule('api_key'));
    }

    public function testInvalidEntriesAreSkipped(): void
    {
        $config = new RateLimitConfig($this->makeProjectDir([
            'rate-limits.php' => [
                'anonymous' => ['limit' => 0, 'window' => 60],      // limit < 1
                'broken1' => ['window' => 60],                        // limit manquant
                'broken2' => ['limit' => '60', 'window' => 60],       // limit non entier
                'broken3' => 'nope',                                    // entrée non tableau
                'valid' => ['limit' => 5, 'window' => 10],
            ],
        ]));

        $this->assertSame(['valid'], array_keys($config->rules()));
    }

    public function testLocalFileOverridesSameRuleName(): void
    {
        $config = new RateLimitConfig($this->makeProjectDir([
            'rate-limits.php' => ['anonymous' => ['limit' => 60, 'window' => 60]],
            'rate-limits.local.php' => ['anonymous' => ['limit' => 5, 'window' => 30]],
        ]));

        // La variante .local fait foi pour les règles de même nom.
        $this->assertSame(['limit' => 5, 'window' => 30, 'paths' => []], $config->rule('anonymous'));
    }

    public function testAppliesToPrefixes(): void
    {
        $unrestricted = ['limit' => 1, 'window' => 1, 'paths' => []];
        $restricted = ['limit' => 1, 'window' => 1, 'paths' => ['/api/', '/status']];

        $this->assertTrue(RateLimitConfig::appliesTo($unrestricted, '/anything'));
        $this->assertTrue(RateLimitConfig::appliesTo($restricted, '/api/search'));
        $this->assertTrue(RateLimitConfig::appliesTo($restricted, '/status.json'));
        $this->assertFalse(RateLimitConfig::appliesTo($restricted, '/healthz'));
    }
}
