<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\Process;

/**
 * API d'écriture : POST /api/repos + DELETE /api/repos/{name}, auth par
 * en-tête X-API-Key (ApiKeyPool), default deny.
 *
 * Déterministe et hors-ligne : les clés viennent de putenv() (restaurées
 * après chaque test), le dépôt ajouté est un fixture git local (file://) et
 * ZOEKT_INDEX_BIN=/bin/true remplace le vrai binaire d'indexation.
 */
final class ApiWriteTest extends WebTestCase
{
    private const API_KEY = 'ck_test_abc123';

    /** @var array<string, string|false> valeurs d'env à restaurer */
    private array $envBackup = [];

    /** @var list<string> */
    private array $fixtureDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CODESEARCH_API_KEYS', 'CODESEARCH_API_KEY', 'ZOEKT_INDEX_BIN'] as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
        }
        putenv('ZOEKT_INDEX_BIN=/bin/true');
        $this->cleanLocalFile();
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            $value === false ? putenv($key) : putenv($key . '=' . $value);
        }
        foreach ($this->fixtureDirs as $dir) {
            \App\Service\RepoManager::rrmdir($dir);
        }
        $this->cleanClones();
        $this->cleanLocalFile();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- default deny

    public function testPostWithoutKeysConfiguredIs403(): void
    {
        // Aucune clé configurée (fichier de test vide + pas d'env) → 403.
        $client = self::createClient();
        $client->request('POST', '/api/repos', [], [], $this->authHeaders(null), '{"url":"https://github.com/x/y"}');

        $this->assertSame(403, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('désactivée', (string) $this->json($client)['error']);
    }

    public function testDeleteWithoutKeysConfiguredIs403(): void
    {
        $client = self::createClient();
        $client->request('DELETE', '/api/repos/quelque-chose', [], [], $this->authHeaders(null));

        $this->assertSame(403, $client->getResponse()->getStatusCode());
    }

    // ---------------------------------------------------------------- auth

    public function testPostWithoutApiKeyHeaderIs401(): void
    {
        putenv('CODESEARCH_API_KEYS=' . self::API_KEY);

        $client = self::createClient();
        $client->request('POST', '/api/repos', [], [], $this->authHeaders(null), '{"url":"https://github.com/x/y"}');

        $this->assertSame(401, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('X-API-Key', (string) $this->json($client)['error']);
    }

    public function testPostWithWrongApiKeyIs401(): void
    {
        putenv('CODESEARCH_API_KEYS=' . self::API_KEY);

        $client = self::createClient();
        $client->request('POST', '/api/repos', [], [], $this->authHeaders('ck_incorrecte'), '{"url":"https://github.com/x/y"}');

        $this->assertSame(401, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('invalide', (string) $this->json($client)['error']);
    }

    public function testGetReposStaysPublicWithoutKey(): void
    {
        // GET /api/repos (lecture) reste ouvert même avec des clés configurées.
        putenv('CODESEARCH_API_KEYS=' . self::API_KEY);

        $client = self::createClient();
        $client->request('GET', '/api/repos');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertTrue($this->json($client)['ok']);
    }

    // ---------------------------------------------------------------- POST : validation

    public function testPostBadJsonIs400(): void
    {
        putenv('CODESEARCH_API_KEYS=' . self::API_KEY);

        $client = self::createClient();
        $client->request('POST', '/api/repos', [], [], $this->authHeaders(self::API_KEY), 'pas-du-json');

        $this->assertSame(400, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('JSON invalide', (string) $this->json($client)['error']);
    }

    public function testPostMissingUrlIs400(): void
    {
        putenv('CODESEARCH_API_KEYS=' . self::API_KEY);

        $client = self::createClient();
        $client->request('POST', '/api/repos', [], [], $this->authHeaders(self::API_KEY), '{"autre":"chose"}');

        $this->assertSame(400, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('url', (string) $this->json($client)['error']);
    }

    public function testPostInvalidUrlIs400(): void
    {
        putenv('CODESEARCH_API_KEYS=' . self::API_KEY);

        $client = self::createClient();
        $client->request('POST', '/api/repos', [], [], $this->authHeaders(self::API_KEY), '{"url":"pas-une-url"}');

        $this->assertSame(400, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('URL invalide', (string) $this->json($client)['error']);
    }

    // ---------------------------------------------------------------- POST/DELETE : happy path

    public function testPostWithValidKeyAddsAndIndexesRepo(): void
    {
        putenv('CODESEARCH_API_KEYS=' . self::API_KEY);
        $url = $this->makeGitFixture();

        $client = self::createClient();
        $client->request('POST', '/api/repos', [], [], $this->authHeaders(self::API_KEY), (string) json_encode(['url' => $url]));

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $json = $this->json($client);
        $this->assertTrue($json['ok']);
        $this->assertTrue($json['configured']);
        $this->assertTrue($json['indexed']);
        // slugForUrl() ne retire pas le préfixe file:// : le slug contient le
        // chemin complet du fixture (séparateurs / et : → _, mise en minuscules).
        $expectedSlug = 'file_' . ltrim(strtolower(str_replace('/', '_', sys_get_temp_dir())), '_') . '_' . basename($this->fixtureDirs[0]);
        $this->assertSame($expectedSlug, $json['slug']);

        // L'entrée atterrit dans le fichier local isolé de test.
        $raw = require $this->localFilePath();
        $this->assertIsArray($raw);
        $this->assertArrayHasKey($json['slug'], $raw);

        // DELETE retire l'entrée.
        $client->request('DELETE', '/api/repos/' . $json['slug'], [], [], $this->authHeaders(self::API_KEY));
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $deleted = $this->json($client);
        $this->assertTrue($deleted['ok']);
        $this->assertSame($json['slug'], $deleted['removed']);
        $this->assertSame([], require $this->localFilePath());
    }

    public function testDeleteUnknownRepoIs404(): void
    {
        putenv('CODESEARCH_API_KEYS=' . self::API_KEY);

        $client = self::createClient();
        $client->request('DELETE', '/api/repos/depot-inexistant-' . bin2hex(random_bytes(4)), [], [], $this->authHeaders(self::API_KEY));

        $this->assertSame(404, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('inconnu', (string) $this->json($client)['error']);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, string> en-têtes (avec ou sans X-API-Key) */
    private function authHeaders(?string $key): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($key !== null) {
            $headers['HTTP_X_API_KEY'] = $key;
        }

        return $headers;
    }

    /** @return array<array-key, mixed> */
    private function json(KernelBrowser $client): array
    {
        $decoded = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /** Crée un petit dépôt git local (fixture) et renvoie son URL file://. */
    private function makeGitFixture(): string
    {
        $dir = sys_get_temp_dir() . '/codesearch-apwrite-fixture-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o755, true);
        $this->fixtureDirs[] = $dir;

        $run = static function (array $cmd) use ($dir): void {
            $process = new Process($cmd, $dir);
            $process->mustRun();
        };
        $run(['git', 'init', '-q', '-b', 'main', $dir]);
        file_put_contents($dir . '/README.md', "# fixture\n");
        $run(['git', '-c', 'user.email=fixture@test', '-c', 'user.name=fixture', '-c', 'commit.gpgsign=false', 'add', 'README.md']);
        $run(['git', '-c', 'user.email=fixture@test', '-c', 'user.name=fixture', '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', 'init']);

        return 'file://' . $dir;
    }

    private function localFilePath(): string
    {
        return \dirname(__DIR__, 2) . '/var/repos.local-test.php';
    }

    private function cleanLocalFile(): void
    {
        $file = $this->localFilePath();
        if (is_file($file)) {
            @unlink($file);
        }
    }

    private function cleanClones(): void
    {
        $reposDir = \dirname(__DIR__, 2) . '/var/data-test/repos';
        if (is_dir($reposDir)) {
            foreach (scandir($reposDir) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_dir($reposDir . '/' . $entry)) {
                    \App\Service\RepoManager::rrmdir($reposDir . '/' . $entry);
                }
            }
        }
    }
}
