<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\McpHttpConfig;
use App\Service\RepoManager;
use PHPUnit\Framework\TestCase;

/**
 * Tests unitaires de McpHttpConfig : fusion fichier (config/mcp-http.php +
 * .local) / variables d'environnement, comparaison en temps constant,
 * default deny, masquage. Sans kernel ni réseau.
 */
final class McpHttpConfigTest extends TestCase
{
    /** @var list<string> */
    private array $envKeys = ['MCP_HTTP_KEYS', 'MCP_HTTP_KEY'];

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
    private function makeConfig(?array $fileKeys = null, bool $withLocal = false): McpHttpConfig
    {
        $dir = sys_get_temp_dir() . '/codesearch-mcphttp-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;

        if ($fileKeys !== null) {
            file_put_contents(
                $dir . '/config/mcp-http.php',
                "<?php\n\nreturn " . var_export($fileKeys, true) . ";\n"
            );
        }
        if ($withLocal) {
            file_put_contents(
                $dir . '/config/mcp-http.local.php',
                "<?php\n\nreturn ['mcp_local'];\n"
            );
        }

        return new McpHttpConfig($dir);
    }

    // ---------------------------------------------------------------- keys / configured

    public function testKeysIsEmptyByDefault(): void
    {
        $this->assertSame([], $this->makeConfig([])->keys());
        $this->assertFalse($this->makeConfig([])->configured());
    }

    public function testKeysReadsFileConfig(): void
    {
        $config = $this->makeConfig(['mcp_aaa', 'mcp_bbb']);

        $this->assertSame(['mcp_aaa', 'mcp_bbb'], $config->keys());
        $this->assertTrue($config->configured());
    }

    public function testKeysMergesFileAndEnvAndDeduplicates(): void
    {
        putenv('MCP_HTTP_KEYS=mcp_env1, mcp_env2,,mcp_env1');
        putenv('MCP_HTTP_KEY=mcp_env3');

        $config = $this->makeConfig(['mcp_file', 'mcp_env1']);

        // Fichier d'abord, puis env CSV, puis env simple — dédupliqué.
        $this->assertSame(['mcp_file', 'mcp_env1', 'mcp_env2', 'mcp_env3'], $config->keys());
    }

    public function testLocalFileKeysAreIncluded(): void
    {
        $config = $this->makeConfig([], withLocal: true);

        $this->assertSame(['mcp_local'], $config->keys());
        $this->assertTrue($config->configured());
    }

    public function testKeysToleratesGarbageFile(): void
    {
        $dir = sys_get_temp_dir() . '/codesearch-mcphttp-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;
        file_put_contents($dir . '/config/mcp-http.php', "<?php\n\nreturn 'pas un tableau';\n");

        $this->assertSame([], (new McpHttpConfig($dir))->keys());
    }

    // ---------------------------------------------------------------- isValid

    public function testIsValidAgainstConfiguredKeys(): void
    {
        putenv('MCP_HTTP_KEYS=mcp_aaa,mcp_bbb');

        $config = $this->makeConfig([]);

        $this->assertTrue($config->isValid('mcp_aaa'));
        $this->assertTrue($config->isValid('mcp_bbb'));
        $this->assertFalse($config->isValid('mcp_inconnue'));
        $this->assertFalse($config->isValid(''));
    }

    public function testIsValidIsFalseWhenNoKeyConfigured(): void
    {
        // Default deny : aucune clé configurée → jamais valide.
        $config = $this->makeConfig([]);

        $this->assertFalse($config->isValid(''));
        $this->assertFalse($config->isValid('mcp_tentative'));
    }

    public function testWriteApiKeysDoNotOpenTheMcpTransport(): void
    {
        // Espace de clés dédié : une clé d'API d'écriture ne vaut pas pour MCP.
        putenv('CODESEARCH_API_KEYS=ck_ecriture');
        putenv('MCP_HTTP_KEYS=mcp_http');

        $config = $this->makeConfig([]);

        $this->assertTrue($config->isValid('mcp_http'));
        $this->assertFalse($config->isValid('ck_ecriture'));
    }

    // ---------------------------------------------------------------- mask

    public function testMaskShowsOnlyLastFourCharacters(): void
    {
        $this->assertSame('…wxyz', McpHttpConfig::mask('mcp_abcdefghwxyz'));
        $this->assertSame('…', McpHttpConfig::mask('abc'));
        $this->assertSame('…', McpHttpConfig::mask(''));
    }
}