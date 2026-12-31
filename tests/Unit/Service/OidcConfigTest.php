<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\OidcConfig;
use App\Service\RepoManager;
use PHPUnit\Framework\TestCase;

/**
 * Tests unitaires d'OidcConfig : fusion des deux fichiers de config
 * (config/oidc.php + .local), lecture du secret EXCLUSIVEMENT depuis
 * l'environnement (OIDC_<PROVIDER>_SECRET), default deny. Sans kernel.
 */
final class OidcConfigTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    /** @var list<string> */
    private array $envKeys = [];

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

    /**
     * @param array<string, array<string, string>>|null $config
     * @param array<string, array<string, string>>|null $local
     */
    private function makeConfig(?array $config = null, ?array $local = null): OidcConfig
    {
        $dir = sys_get_temp_dir() . '/codesearch-oidc-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;

        if ($config !== null) {
            file_put_contents($dir . '/config/oidc.php', "<?php\n\nreturn " . var_export($config, true) . ";\n");
        }
        if ($local !== null) {
            file_put_contents($dir . '/config/oidc.local.php', "<?php\n\nreturn " . var_export($local, true) . ";\n");
        }

        return new OidcConfig($dir);
    }

    public function testEmptyByDefault(): void
    {
        $config = $this->makeConfig();

        self::assertSame([], $config->providers());
        self::assertFalse($config->isConfigured());
        self::assertNull($config->firstProvider());
    }

    public function testProvidersFromVersionedFile(): void
    {
        $config = $this->makeConfig([
            'keycloak' => [
                'issuer' => 'https://id.example.com/realms/main',
                'client_id' => 'codesearch',
                'display_name' => 'Keycloak',
            ],
        ]);

        self::assertTrue($config->isConfigured());
        self::assertSame([
            'keycloak' => [
                'issuer' => 'https://id.example.com/realms/main',
                'client_id' => 'codesearch',
                'display_name' => 'Keycloak',
            ],
        ], $config->providers());
    }

    public function testLocalFileAddsProviders(): void
    {
        $config = $this->makeConfig(
            ['keycloak' => ['issuer' => 'https://id.example.com', 'client_id' => 'cs']],
            ['gitlab' => ['issuer' => 'https://gitlab.com', 'client_id' => 'cs-gitlab']],
        );

        $providers = $config->providers();
        self::assertSame(['keycloak', 'gitlab'], array_keys($providers));
    }

    public function testVersionedFileWinsOnSameKey(): void
    {
        $config = $this->makeConfig(
            ['keycloak' => ['issuer' => 'https://id.example.com', 'client_id' => 'cs-versioned']],
            ['keycloak' => ['issuer' => 'https://other.example.com', 'client_id' => 'cs-local']],
        );

        $providers = $config->providers();
        self::assertSame('https://id.example.com', $providers['keycloak']['issuer']);
        self::assertSame('cs-versioned', $providers['keycloak']['client_id']);
    }

    public function testEntryWithoutIssuerOrClientIdIgnored(): void
    {
        $config = $this->makeConfig([
            'bad1' => ['issuer' => '', 'client_id' => 'cs'],
            'bad2' => ['issuer' => 'https://id.example.com'],
            'good' => ['issuer' => 'https://id.example.com', 'client_id' => 'cs'],
        ]);

        $providers = $config->providers();
        self::assertSame(['good'], array_keys($providers));
    }

    public function testDisplayNameDefaultsToKey(): void
    {
        $config = $this->makeConfig(['acme' => ['issuer' => 'https://id.example.com', 'client_id' => 'cs']]);

        self::assertSame('', $config->providers()['acme']['display_name']);
        $first = $config->firstProvider();
        self::assertNotNull($first);
        self::assertSame('acme', $first['key']);
    }

    public function testClientSecretComesFromEnvOnly(): void
    {
        $config = $this->makeConfig(['keycloak' => ['issuer' => 'https://id.example.com', 'client_id' => 'cs']]);

        // pas de secret dans le fichier → ''
        self::assertSame('', $config->clientSecret('keycloak'));

        // le secret vient de l'environnement, OIDC_<PROVIDER>_SECRET
        $this->envKeys[] = 'OIDC_KEYCLOAK_SECRET';
        putenv('OIDC_KEYCLOAK_SECRET=shhh');
        self::assertSame('shhh', $config->clientSecret('keycloak'));

        // clé inconnue → ''
        self::assertSame('', $config->clientSecret('inconnu'));
    }

    public function testClientSecretNeverFromConfigFile(): void
    {
        // un client_secret mis par erreur dans le fichier de config est ignoré
        $config = $this->makeConfig([
            'keycloak' => [
                'issuer' => 'https://id.example.com',
                'client_id' => 'cs',
                'client_secret' => 'must-not-be-read',
            ],
        ]);

        self::assertSame('', $config->clientSecret('keycloak'));
        self::assertArrayNotHasKey('client_secret', $config->providers()['keycloak']);
    }

    public function testMask(): void
    {
        self::assertSame('…last', OidcConfig::mask('abcdefgh-last'));
        self::assertSame('…', OidcConfig::mask('abc'));
        self::assertSame('…', OidcConfig::mask(''));
    }

    public function testMalformedFileIgnored(): void
    {
        $dir = sys_get_temp_dir() . '/codesearch-oidc-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0o755, true);
        $this->tmpDirs[] = $dir;
        file_put_contents($dir . '/config/oidc.php', "<?php\n\nreturn 'not an array';\n");

        $config = new OidcConfig($dir);

        self::assertFalse($config->isConfigured());
    }
}