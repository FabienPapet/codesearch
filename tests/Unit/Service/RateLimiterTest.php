<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\RateLimitConfig;
use App\Service\RateLimiter;
use PHPUnit\Framework\TestCase;

/**
 * Tests unitaires de RateLimiter : fenêtre glissante en mémoire, horloge
 * injectable (aucun sleep), règles inconnues = aucune limitation (opt-in).
 * Sans kernel ni réseau.
 */
final class RateLimiterTest extends TestCase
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
     * @param array<string, array{limit: int, window: int, paths?: list<string>}> $rules
     */
    private function makeConfig(array $rules): RateLimitConfig
    {
        $dir = sys_get_temp_dir() . '/codesearch-ratelimit-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;

        file_put_contents(
            $dir . '/config/rate-limits.php',
            "<?php\n\nreturn " . var_export($rules, true) . ";\n"
        );

        return new RateLimitConfig($dir);
    }

    /**
     * Limite « anonymous » : 3 requêtes / 60 s, horloge pilotée par test.
     *
     * @return array{now: int, limiter: RateLimiter}
     */
    private function makeLimiterWithClock(): array
    {
        $now = 1000;
        $clock = function () use (&$now): int {
            return $now;
        };

        return [
            'now' => $now,
            'limiter' => new RateLimiter($this->makeConfig([
                'anonymous' => ['limit' => 3, 'window' => 60],
            ]), $clock),
        ];
    }

    public function testNoRulesConfiguredMeansNoLimiting(): void
    {
        // Opt-in : fichier absent (projectDir sans config/rate-limits.php).
        $dir = sys_get_temp_dir() . '/codesearch-ratelimit-empty-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o755, true);
        $this->tmpDirs[] = $dir;

        $limiter = new RateLimiter(new RateLimitConfig($dir));
        for ($i = 0; $i < 10; $i++) {
            $result = $limiter->hit('anonymous', '127.0.0.1');
            $this->assertTrue($result['allowed']);
            $this->assertSame(0, $result['limit']);
        }
    }

    public function testAllowsUpToLimitThenBlocks(): void
    {
        ['limiter' => $limiter] = $this->makeLimiterWithClock();

        // Les 3 premières requêtes passent (remaining décrémente).
        $remaining = [];
        foreach ([1, 2, 3] as $expected) {
            $result = $limiter->hit('anonymous', '127.0.0.1');
            $this->assertTrue($result['allowed']);
            $remaining[] = $result['remaining'];
            $this->assertSame(3 - $expected, $result['remaining']);
        }
        $this->assertSame([2, 1, 0], $remaining);

        // La 4e est refusée, avec retry_after >= 1.
        $blocked = $limiter->hit('anonymous', '127.0.0.1');
        $this->assertFalse($blocked['allowed']);
        $this->assertSame(3, $blocked['limit']);
        $this->assertSame(0, $blocked['remaining']);
        $this->assertGreaterThanOrEqual(1, $blocked['retry_after']);
    }

    public function testWindowExpiryIsDrivenByTheClock(): void
    {
        $now = 1000;
        $clock = function () use (&$now): int {
            return $now;
        };
        $limiter = new RateLimiter($this->makeConfig([
            'anonymous' => ['limit' => 1, 'window' => 60],
        ]), $clock);

        $this->assertTrue($limiter->hit('anonymous', '127.0.0.1')['allowed']);
        $this->assertFalse($limiter->hit('anonymous', '127.0.0.1')['allowed']);

        // À la frontière : t = 1059 toujours bloqué, t = 1060 la fenêtre
        // a tourné (horodatage 1000 évincé) → de nouveau autorisé.
        $now = 1059;
        $this->assertFalse($limiter->hit('anonymous', '127.0.0.1')['allowed']);
        $now = 1060;
        $this->assertTrue($limiter->hit('anonymous', '127.0.0.1')['allowed']);
    }

    public function testRetryAfterShrinksAsWindowAdvances(): void
    {
        $now = 1000;
        $clock = function () use (&$now): int {
            return $now;
        };
        $limiter = new RateLimiter($this->makeConfig([
            'anonymous' => ['limit' => 1, 'window' => 60],
        ]), $clock);

        $this->assertTrue($limiter->hit('anonymous', '127.0.0.1')['allowed']);

        $now = 1030;
        $blocked = $limiter->hit('anonymous', '127.0.0.1');
        $this->assertFalse($blocked['allowed']);
        $this->assertSame(30, $blocked['retry_after']); // 1000 + 60 - 1030

        $now = 1050;
        $blocked = $limiter->hit('anonymous', '127.0.0.1');
        $this->assertFalse($blocked['allowed']);
        $this->assertSame(10, $blocked['retry_after']);
    }

    public function testIdentifiersAreCountedIndependently(): void
    {
        ['limiter' => $limiter] = $this->makeLimiterWithClock();

        // Limite 3 par identifiant : deux IP différentes ne se brûlent pas.
        foreach ([1, 2, 3] as $i) {
            $this->assertTrue($limiter->hit('anonymous', '10.0.0.1')['allowed']);
            $this->assertTrue($limiter->hit('anonymous', '10.0.0.2')['allowed']);
        }
        $this->assertFalse($limiter->hit('anonymous', '10.0.0.1')['allowed']);
        $this->assertFalse($limiter->hit('anonymous', '10.0.0.2')['allowed']);
    }

    public function testUnknownRuleIsAlwaysAllowed(): void
    {
        // Règle non configurée (opt-in) : hit() ne bloque jamais.
        ['limiter' => $limiter] = $this->makeLimiterWithClock();
        for ($i = 0; $i < 10; $i++) {
            $result = $limiter->hit('rule-inexistante', '127.0.0.1');
            $this->assertTrue($result['allowed']);
            $this->assertSame(0, $result['limit']);
        }
    }

    public function testPathsRestrictionIsHonouredByConfig(): void
    {
        $config = $this->makeConfig([
            'anonymous' => ['limit' => 5, 'window' => 60, 'paths' => ['/api/']],
        ]);

        $rules = $config->rules();
        $this->assertSame(['anonymous'], array_keys($rules));
        $this->assertTrue(RateLimitConfig::appliesTo($rules['anonymous'], '/api/search'));
        $this->assertTrue(RateLimitConfig::appliesTo($rules['anonymous'], '/api/repos/zoekt'));
        $this->assertFalse(RateLimitConfig::appliesTo($rules['anonymous'], '/healthz'));
        $this->assertFalse(RateLimitConfig::appliesTo($rules['anonymous'], '/'));
    }
}
