<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\ApiKeyPool;
use App\Service\RepoManager;
use PHPUnit\Framework\TestCase;

/**
 * Tests unitaires d'ApiKeyPool : fusion fichier (config/api-keys.php +
 * .local) / variables d'environnement, comparaison en temps constant,
 * default deny. Sans kernel ni réseau.
 */
final class ApiKeyPoolTest extends TestCase
{
    /** @var list<string> */
    private array $envKeys = ['CODESEARCH_API_KEYS', 'CODESEARCH_API_KEY'];

    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->envKeys as $key) {
            putenv($key);
        }
        foreach ($this->tmpDirs as $dir) {
            RepoManager::rrmdir($dir);
        }
        parent::tearDown();
    }

    /** @param list<string>|null $fileKeys */
    private function makePool(?array $fileKeys = null, bool $withLocal = false): ApiKeyPool
    {
        $dir = sys_get_temp_dir() . '/codesearch-apikeys-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;

        if ($fileKeys !== null) {
            file_put_contents(
                $dir . '/config/api-keys.php',
                "<?php\n\nreturn " . var_export($fileKeys, true) . ";\n"
            );
        }
        if ($withLocal) {
            file_put_contents(
                $dir . '/config/api-keys.local.php',
                "<?php\n\nreturn ['ck_local'];\n"
            );
        }

        return new ApiKeyPool($dir);
    }

    // ---------------------------------------------------------------- keys

    public function testKeysIsEmptyByDefault(): void
    {
        $this->assertSame([], $this->makePool([])->keys());
    }

    public function testKeysReadsFileConfig(): void
    {
        $pool = $this->makePool(['ck_aaa', 'ck_bbb']);

        $this->assertSame(['ck_aaa', 'ck_bbb'], $pool->keys());
    }

    public function testKeysMergesFileAndEnvAndDeduplicates(): void
    {
        putenv('CODESEARCH_API_KEYS=ck_env1, ck_env2,,ck_env1');
        putenv('CODESEARCH_API_KEY=ck_env3');

        $pool = $this->makePool(['ck_file', 'ck_env1']);

        // Fichier d'abord, puis env CSV, puis env simple — dédupliqué.
        $this->assertSame(['ck_file', 'ck_env1', 'ck_env2', 'ck_env3'], $pool->keys());
    }

    public function testLocalFileKeysAreIncluded(): void
    {
        $pool = $this->makePool([], withLocal: true);

        $this->assertSame(['ck_local'], $pool->keys());
    }

    public function testKeysToleratesGarbageFile(): void
    {
        $dir = sys_get_temp_dir() . '/codesearch-apikeys-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;
        file_put_contents($dir . '/config/api-keys.php', "<?php\n\nreturn 'pas un tableau';\n");

        $this->assertSame([], (new ApiKeyPool($dir))->keys());
    }

    // ---------------------------------------------------------------- isValid

    public function testIsValidAgainstConfiguredKeys(): void
    {
        putenv('CODESEARCH_API_KEYS=ck_aaa,ck_bbb');

        $pool = $this->makePool([]);

        $this->assertTrue($pool->isValid('ck_aaa'));
        $this->assertTrue($pool->isValid('ck_bbb'));
        $this->assertFalse($pool->isValid('ck_inconnue'));
        $this->assertFalse($pool->isValid(''));
    }

    public function testIsValidIsFalseWhenNoKeyConfigured(): void
    {
        // Default deny : aucune clé configurée → jamais valide, même avec ''.
        $pool = $this->makePool([]);

        $this->assertFalse($pool->isValid(''));
        $this->assertFalse($pool->isValid('ck_tentative'));
    }

    // ---------------------------------------------------------------- mask

    public function testMaskShowsOnlyLastFourCharacters(): void
    {
        $this->assertSame('…wxyz', ApiKeyPool::mask('ck_abcdefghwxyz'));
        $this->assertSame('…', ApiKeyPool::mask('abc'));
        $this->assertSame('…', ApiKeyPool::mask(''));
    }
}
