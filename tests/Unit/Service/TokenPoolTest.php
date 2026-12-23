<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\TokenPool;
use PHPUnit\Framework\TestCase;

final class TokenPoolTest extends TestCase
{
    /** @var list<string> */
    private array $envKeys = ['GITHUB_TOKENS', 'GITHUB_TOKEN', 'GITLAB_TOKENS', 'GITLAB_TOKEN', 'GITEA_TOKENS', 'GITEA_TOKEN'];

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->envKeys as $key) {
            putenv($key);
        }
        foreach ($this->tmpFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, list<string>> $config
     */
    private function makePoolWithFileConfig(array $config): TokenPool
    {
        $dir = sys_get_temp_dir() . '/codesearch-tokenpool-' . uniqid();
        mkdir($dir . '/config', 0o755, true);
        $file = $dir . '/config/tokens.php';
        file_put_contents($file, "<?php\n\nreturn " . var_export($config, true) . ";\n");
        $this->tmpFiles[] = $file;

        return new TokenPool($dir);
    }

    public function testTokensForMergesListAndSingleToken(): void
    {
        putenv('GITHUB_TOKENS=a, b ,,c');
        putenv('GITHUB_TOKEN=d');

        $pool = new TokenPool(sys_get_temp_dir());

        $this->assertSame(['a', 'b', 'c', 'd'], $pool->tokensFor('github'));
        $this->assertSame(4, $pool->count('github'));
    }

    public function testFileConfigProvidesProviderKeyedArrays(): void
    {
        $pool = $this->makePoolWithFileConfig([
            'github' => ['ghp_aaa', 'ghp_bbb'],
            'gitlab' => ['glpat_xxx'],
            'gitea'  => ['tea_tok'],
        ]);

        $this->assertSame(['ghp_aaa', 'ghp_bbb'], $pool->tokensFor('github'));
        $this->assertSame(['glpat_xxx'], $pool->tokensFor('gitlab'));
        $this->assertSame(['tea_tok'], $pool->tokensFor('gitea'));
        $this->assertSame(['github', 'gitlab', 'gitea'], $pool->providers());
    }

    public function testFileConfigAndEnvAreMergedPerProvider(): void
    {
        putenv('GITHUB_TOKENS=env1,env2');

        $pool = $this->makePoolWithFileConfig([
            'github' => ['file1'],
        ]);

        // Fichier d'abord, puis env, dédupliqué.
        $this->assertSame(['file1', 'env1', 'env2'], $pool->tokensFor('github'));
    }

    public function testGetRotatesRoundRobin(): void
    {
        putenv('GITHUB_TOKENS=a,b,c');
        putenv('GITHUB_TOKEN=d');

        $pool = new TokenPool(sys_get_temp_dir());

        $this->assertSame(['a', 'b', 'c', 'd', 'a'], [
            $pool->get('github'),
            $pool->get('github'),
            $pool->get('github'),
            $pool->get('github'),
            $pool->get('github'),
        ]);
    }

    public function testMarkFailedAdvancesCursor(): void
    {
        putenv('GITHUB_TOKENS=a,b,c');

        $pool = new TokenPool(sys_get_temp_dir());

        $this->assertSame('a', $pool->get('github')); // curseur -> 1
        $pool->markFailed('github');                   // curseur -> 2
        $this->assertSame('c', $pool->get('github')); // saute 'b', curseur -> 0
        $pool->markFailed('github');                   // curseur -> 1
        $this->assertSame('b', $pool->get('github')); // curseur -> 2
    }

    public function testMarkFailedIsNoopWithZeroOrOneToken(): void
    {
        $pool = new TokenPool(sys_get_temp_dir());

        // Aucun token : markFailed ne doit pas planter ni changer le resultat.
        $pool->markFailed('github');
        $this->assertSame('', $pool->get('github'));
        $this->assertSame(0, $pool->count('github'));

        // Un seul token : toujours le meme, markFailed est sans effet.
        putenv('GITHUB_TOKEN=only');
        $single = new TokenPool(sys_get_temp_dir());
        $single->markFailed('github');
        $this->assertSame('only', $single->get('github'));
        $this->assertSame('only', $single->get('github'));
        $single->markFailed('github');
        $this->assertSame('only', $single->get('github'));
    }

    public function testProviderWithoutTokenReturnsEmptyStringAndZeroCount(): void
    {
        $pool = new TokenPool(sys_get_temp_dir());

        $this->assertSame([], $pool->tokensFor('gitlab'));
        $this->assertSame(0, $pool->count('gitlab'));
        $this->assertSame('', $pool->get('gitlab'));
    }

    public function testTokensForDeduplicates(): void
    {
        putenv('GITHUB_TOKENS=a,b,a');
        putenv('GITHUB_TOKEN=b');

        $pool = new TokenPool(sys_get_temp_dir());

        $this->assertSame(['a', 'b'], $pool->tokensFor('github'));
        $this->assertSame(2, $pool->count('github'));
    }
}
