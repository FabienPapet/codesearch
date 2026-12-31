<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\AuthConfig;
use App\Service\RepoManager;
use PHPUnit\Framework\TestCase;

/**
 * Tests unitaires d'AuthConfig : fusion des deux fichiers de config
 * (auth.php + .local), listes unionnées, scalaires premier-source-faisant,
 * défauts (require_login false, redirect '/', logout_to ''). Sans kernel.
 */
final class AuthConfigTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            RepoManager::rrmdir($dir);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed>|null $config
     * @param array<string, mixed>|null $local
     */
    private function makeConfig(?array $config = null, ?array $local = null): AuthConfig
    {
        $dir = sys_get_temp_dir() . '/codesearch-auth-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;

        if ($config !== null) {
            file_put_contents($dir . '/config/auth.php', "<?php\n\nreturn " . var_export($config, true) . ";\n");
        }
        if ($local !== null) {
            file_put_contents($dir . '/config/auth.local.php', "<?php\n\nreturn " . var_export($local, true) . ";\n");
        }

        return new AuthConfig($dir);
    }

    public function testDefaultsWhenNoFile(): void
    {
        $config = $this->makeConfig();

        self::assertFalse($config->requireLogin());
        self::assertSame([], $config->allowGroups());
        self::assertSame([], $config->allowEmails());
        self::assertSame('groups', $config->groupClaim());
        self::assertSame('/', $config->redirectAfterLogin());
        self::assertSame('', $config->logoutTo());
    }

    public function testRequireLoginFromFile(): void
    {
        $config = $this->makeConfig(['require_login' => true]);

        self::assertTrue($config->requireLogin());
    }

    public function testRequireLoginFalseIsOverridable(): void
    {
        // le template versionné dit false, la variante locale dit true :
        // les scalaires suivent la première source NON vide/false par défaut
        $config = $this->makeConfig(['require_login' => false], ['require_login' => true]);

        self::assertTrue($config->requireLogin());
    }

    public function testAllowListsAreUnioned(): void
    {
        $config = $this->makeConfig(
            ['allow_groups' => ['dev', 'ops'], 'allow_emails' => ['alice@example.com']],
            ['allow_groups' => ['ops', 'security'], 'allow_emails' => ['bob@example.com']],
        );

        self::assertSame(['dev', 'ops', 'security'], $config->allowGroups());
        self::assertSame(['alice@example.com', 'bob@example.com'], $config->allowEmails());
    }

    public function testListsTrimmedAndDeduplicated(): void
    {
        $config = $this->makeConfig(['allow_groups' => [' dev ', 'dev', '']]);

        self::assertSame(['dev'], $config->allowGroups());
    }

    public function testNonStringEntriesIgnored(): void
    {
        $config = $this->makeConfig(['allow_groups' => ['dev', 42, null, ['nested']]]);

        self::assertSame(['dev'], $config->allowGroups());
    }

    public function testGroupClaimOverride(): void
    {
        $config = $this->makeConfig(['group_claim' => 'memberOf']);

        self::assertSame('memberOf', $config->groupClaim());
    }

    public function testRedirectAfterLoginAndLogoutTo(): void
    {
        $config = $this->makeConfig([
            'redirect_after_login' => '/repos',
            'logout_to' => 'https://id.example.com/logout',
        ]);

        self::assertSame('/repos', $config->redirectAfterLogin());
        self::assertSame('https://id.example.com/logout', $config->logoutTo());
    }

    public function testMalformedFileIgnored(): void
    {
        $dir = sys_get_temp_dir() . '/codesearch-auth-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;
        file_put_contents($dir . '/config/auth.php', "<?php\n\nreturn 'not an array';\n");

        $config = new AuthConfig($dir);

        self::assertFalse($config->requireLogin());
        self::assertSame([], $config->allowGroups());
    }
}