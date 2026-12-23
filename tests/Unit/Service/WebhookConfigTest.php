<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\WebhookConfig;
use PHPUnit\Framework\TestCase;

/**
 * Tests unitaires de WebhookConfig : fusion fichier (config/webhooks.php +
 * .local) / variables d'environnement, vérification HMAC GitHub et token
 * GitLab en temps constant. Sans kernel ni réseau.
 */
final class WebhookConfigTest extends TestCase
{
    /** @var list<string> */
    private array $envKeys = ['WEBHOOK_GITHUB_SECRET', 'WEBHOOK_GITHUB_TOKEN', 'WEBHOOK_GITLAB_SECRET', 'WEBHOOK_GITLAB_TOKEN'];

    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->envKeys as $key) {
            putenv($key);
        }
        foreach ($this->tmpDirs as $dir) {
            \App\Service\RepoManager::rrmdir($dir);
        }
        parent::tearDown();
    }

    /** @param array<string, array<string, string>>|null $fileConfig */
    private function makeConfig(?array $fileConfig = null, bool $withLocal = false): WebhookConfig
    {
        $dir = sys_get_temp_dir() . '/codesearch-webhooks-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;

        if ($fileConfig !== null) {
            file_put_contents(
                $dir . '/config/webhooks.php',
                "<?php\n\nreturn " . var_export($fileConfig, true) . ";\n"
            );
        }
        if ($withLocal) {
            file_put_contents(
                $dir . '/config/webhooks.local.php',
                "<?php\n\nreturn ['github' => ['secret' => 'local-secret'], 'gitlab' => ['token' => 'local-token']];\n"
            );
        }

        return new WebhookConfig($dir);
    }

    // ---------------------------------------------------------------- secretFor

    public function testSecretForReturnsEmptyStringWhenNothingConfigured(): void
    {
        $config = $this->makeConfig([]);

        $this->assertSame('', $config->secretFor('github'));
        $this->assertSame('', $config->secretFor('gitlab'));
        $this->assertSame('', $config->secretFor(''));
    }

    public function testSecretForReadsFileConfig(): void
    {
        $config = $this->makeConfig([
            'github' => ['secret' => 'gh-secret'],
            'gitlab' => ['token' => 'gl-token'],
        ]);

        $this->assertSame('gh-secret', $config->secretFor('github'));
        $this->assertSame('gl-token', $config->secretFor('gitlab'));
    }

    public function testSecretForAcceptsSecretOrTokenKey(): void
    {
        // GitHub utilise 'secret', GitLab 'token' — les deux clés sont acceptées.
        $config = $this->makeConfig([
            'github' => ['token' => 'via-token-key'],
            'gitlab' => ['secret' => 'via-secret-key'],
        ]);

        $this->assertSame('via-token-key', $config->secretFor('github'));
        $this->assertSame('via-secret-key', $config->secretFor('gitlab'));
    }

    public function testSecretForIsCaseInsensitiveOnProvider(): void
    {
        $config = $this->makeConfig(['github' => ['secret' => 's']]);

        $this->assertSame('s', $config->secretFor('GitHub'));
        $this->assertSame('s', $config->secretFor('GITHUB'));
    }

    public function testSecretForReadsEnvWhenFileIsEmpty(): void
    {
        putenv('WEBHOOK_GITHUB_SECRET=env-secret');

        $config = $this->makeConfig([]);

        $this->assertSame('env-secret', $config->secretFor('github'));
        $this->assertSame('', $config->secretFor('gitlab'));
    }

    public function testFileConfigWinsOverEnv(): void
    {
        putenv('WEBHOOK_GITHUB_SECRET=env-secret');

        $config = $this->makeConfig(['github' => ['secret' => 'file-secret']]);

        $this->assertSame('file-secret', $config->secretFor('github'));
    }

    public function testLocalFileProvidesSecrets(): void
    {
        $config = $this->makeConfig([], withLocal: true);

        $this->assertSame('local-secret', $config->secretFor('github'));
        $this->assertSame('local-token', $config->secretFor('gitlab'));
    }

    public function testSecretForToleratesGarbageFile(): void
    {
        $dir = sys_get_temp_dir() . '/codesearch-webhooks-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;
        file_put_contents($dir . '/config/webhooks.php', "<?php\n\nreturn 'pas un tableau';\n");

        $this->assertSame('', (new WebhookConfig($dir))->secretFor('github'));
    }

    // ---------------------------------------------------------------- verifyGithubSignature

    public function testVerifyGithubSignatureAcceptsValidSignature(): void
    {
        $config = $this->makeConfig();
        $body = '{"ref":"refs/heads/main"}';
        $header = 'sha256=' . hash_hmac('sha256', $body, 'topsecret');

        $this->assertTrue($config->verifyGithubSignature($body, $header, 'topsecret'));
    }

    public function testVerifyGithubSignatureRejectsBadSignature(): void
    {
        $config = $this->makeConfig();

        $this->assertFalse($config->verifyGithubSignature('{"a":1}', 'sha256=deadbeef', 'topsecret'));
        // Signature calculée avec un autre secret.
        $header = 'sha256=' . hash_hmac('sha256', '{"a":1}', 'autre');
        $this->assertFalse($config->verifyGithubSignature('{"a":1}', $header, 'topsecret'));
    }

    public function testVerifyGithubSignatureRejectsMalformedHeaderAndEmptySecret(): void
    {
        $config = $this->makeConfig();

        // Préfixe absent, secret vide, header vide.
        $this->assertFalse($config->verifyGithubSignature('x', 'deadbeef', 'topsecret'));
        $this->assertFalse($config->verifyGithubSignature('x', 'sha256=' . hash_hmac('sha256', 'x', ''), ''));
        $this->assertFalse($config->verifyGithubSignature('x', '', 'topsecret'));
    }

    // ---------------------------------------------------------------- verifyGitlabToken

    public function testVerifyGitlabToken(): void
    {
        $config = $this->makeConfig();

        $this->assertTrue($config->verifyGitlabToken('glpat-xyz', 'glpat-xyz'));
        $this->assertFalse($config->verifyGitlabToken('glpat-abc', 'glpat-xyz'));
        $this->assertFalse($config->verifyGitlabToken('', 'glpat-xyz'));
        // Default deny : pas de token configuré → jamais valide.
        $this->assertFalse($config->verifyGitlabToken('n-importe', ''));
    }

    // ---------------------------------------------------------------- mask

    public function testMaskShowsOnlyLastFourCharacters(): void
    {
        $this->assertSame('…wxyz', WebhookConfig::mask('ghp_abcdefghwxyz'));
        $this->assertSame('…', WebhookConfig::mask('abc'));
        $this->assertSame('…', WebhookConfig::mask(''));
    }
}
