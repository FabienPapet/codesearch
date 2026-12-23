<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\Process;

/**
 * Récepteurs de webhooks entrants : /webhook/github + /webhook/gitlab.
 *
 * Déterministe et hors-ligne :
 *  - les secrets sont injectés via putenv() (WEBHOOK_GITHUB_SECRET /
 *    WEBHOOK_GITLAB_TOKEN) et restaurés après chaque test ;
 *  - le « dépôt connu » est un fixture git local (file://) écrit dans
 *    var/repos.local-test.php (fichier local isolé du bloc when@test) ;
 *  - ZOEKT_INDEX_BIN=/bin/true remplace le vrai binaire d'indexation :
 *    findBinary() accepte n'importe quel exécutable → indexation « réussie »
 *    sans Zoekt, dans les deux états (up/down).
 */
final class WebhookTest extends WebTestCase
{
    private const GH_SECRET = 'test-github-webhook-secret';
    private const GL_TOKEN = 'test-gitlab-webhook-token';

    /** @var array<string, string|false> valeurs d'env à restaurer */
    private array $envBackup = [];

    /** @var list<string> */
    private array $fixtureDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['WEBHOOK_GITHUB_SECRET', 'WEBHOOK_GITHUB_TOKEN', 'WEBHOOK_GITLAB_SECRET', 'WEBHOOK_GITLAB_TOKEN', 'ZOEKT_INDEX_BIN'] as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
        }
        putenv('WEBHOOK_GITHUB_SECRET=' . self::GH_SECRET);
        putenv('WEBHOOK_GITLAB_TOKEN=' . self::GL_TOKEN);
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
        $this->cleanLocalFile();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- GitHub : auth

    public function testGithubWebhookDefaultDenyWithoutSecret(): void
    {
        putenv('WEBHOOK_GITHUB_SECRET'); // default deny : rien de configuré

        $client = self::createClient();
        $client->request('POST', '/webhook/github', [], [], $this->ghHeaders('push', '{}'), '{}');

        $this->assertSame(403, $client->getResponse()->getStatusCode());
        $json = $this->json($client);
        $this->assertFalse($json['ok']);
        $this->assertStringContainsString('non configuré', (string) $json['error']);
    }

    public function testGithubWebhookRejectsMissingSignature(): void
    {
        $client = self::createClient();
        $client->request('POST', '/webhook/github', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => 'push',
        ], '{"repository":{"clone_url":"https://github.com/x/y"}}');

        $this->assertSame(401, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('signature invalide', (string) $this->json($client)['error']);
    }

    public function testGithubWebhookRejectsBadSignature(): void
    {
        $client = self::createClient();
        $client->request('POST', '/webhook/github', [], [], $this->ghHeaders('push', '{}', 'sha256=' . str_repeat('0', 64)), '{}');

        $this->assertSame(401, $client->getResponse()->getStatusCode());
    }

    public function testGithubWebhookRejectsGet(): void
    {
        $client = self::createClient();
        $client->request('GET', '/webhook/github');

        $this->assertSame(405, $client->getResponse()->getStatusCode());
    }

    // ---------------------------------------------------------------- GitHub : payload

    public function testGithubWebhookNonPushEventIsIgnored(): void
    {
        $client = self::createClient();
        $client->request('POST', '/webhook/github', [], [], $this->ghHeaders('ping', '{}'), '{}');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $json = $this->json($client);
        $this->assertTrue($json['ok']);
        $this->assertTrue($json['ignored']);
    }

    public function testGithubWebhookBadJsonIs400(): void
    {
        $client = self::createClient();
        $client->request('POST', '/webhook/github', [], [], $this->ghHeaders('push', 'pas-du-json'), 'pas-du-json');

        $this->assertSame(400, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('JSON invalide', (string) $this->json($client)['error']);
    }

    public function testGithubWebhookMissingRepoUrlIs400(): void
    {
        $client = self::createClient();
        $client->request('POST', '/webhook/github', [], [], $this->ghHeaders('push', '{"ref":"refs/heads/main"}'), '{"ref":"refs/heads/main"}');

        $this->assertSame(400, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('URL du dépôt absente', (string) $this->json($client)['error']);
    }

    public function testGithubWebhookUnknownRepoIsIgnored(): void
    {
        $client = self::createClient();
        $payload = json_encode(['repository' => ['clone_url' => 'https://github.com/inconnu/xyz-' . bin2hex(random_bytes(6))]]);
        $client->request('POST', '/webhook/github', [], [], $this->ghHeaders('push', (string) $payload), (string) $payload);

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $json = $this->json($client);
        $this->assertTrue($json['ok']);
        $this->assertTrue($json['ignored']);
        $this->assertArrayNotHasKey('repo', $json);
    }

    public function testGithubWebhookKnownRepoTriggersReindex(): void
    {
        $url = $this->makeGitFixture();
        $this->configureLocalRepo($url, 'gh-fixture');

        $client = self::createClient();
        $payload = json_encode(['repository' => ['clone_url' => $url . '.git']]);
        $client->request('POST', '/webhook/github', [], [], $this->ghHeaders('push', (string) $payload), (string) $payload);

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $json = $this->json($client);
        $this->assertTrue($json['ok']);
        $this->assertTrue($json['reindexed']);
        $this->assertSame('gh-fixture', $json['repo']);
    }

    // ---------------------------------------------------------------- GitLab : auth + payload

    public function testGitlabWebhookDefaultDenyWithoutToken(): void
    {
        putenv('WEBHOOK_GITLAB_TOKEN'); // default deny : rien de configuré

        $client = self::createClient();
        $client->request('POST', '/webhook/gitlab', [], [], $this->glHeaders(), '{"object_kind":"push"}');

        $this->assertSame(403, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('non configuré', (string) $this->json($client)['error']);
    }

    public function testGitlabWebhookRejectsBadToken(): void
    {
        $client = self::createClient();
        $client->request('POST', '/webhook/gitlab', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITLAB_TOKEN' => 'mauvais-token',
        ], '{"object_kind":"push"}');

        $this->assertSame(401, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('token invalide', (string) $this->json($client)['error']);
    }

    public function testGitlabWebhookRejectsGet(): void
    {
        $client = self::createClient();
        $client->request('GET', '/webhook/gitlab');

        $this->assertSame(405, $client->getResponse()->getStatusCode());
    }

    public function testGitlabWebhookNonPushHookIsIgnored(): void
    {
        $client = self::createClient();
        $client->request('POST', '/webhook/gitlab', [], [], $this->glHeaders(), '{"object_kind":"tag_push"}');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $json = $this->json($client);
        $this->assertTrue($json['ok']);
        $this->assertTrue($json['ignored']);
    }

    public function testGitlabWebhookBadJsonIs400(): void
    {
        $client = self::createClient();
        $client->request('POST', '/webhook/gitlab', [], [], $this->glHeaders(), 'pas-du-json');

        $this->assertSame(400, $client->getResponse()->getStatusCode());
    }

    public function testGitlabWebhookUnknownRepoIsIgnored(): void
    {
        $client = self::createClient();
        $payload = json_encode([
            'object_kind' => 'push',
            'project' => ['git_http_url' => 'https://gitlab.com/inconnu/xyz-' . bin2hex(random_bytes(6))],
        ]);
        $client->request('POST', '/webhook/gitlab', [], [], $this->glHeaders(), (string) $payload);

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $json = $this->json($client);
        $this->assertTrue($json['ok']);
        $this->assertTrue($json['ignored']);
    }

    public function testGitlabWebhookKnownRepoTriggersReindex(): void
    {
        $url = $this->makeGitFixture();
        $this->configureLocalRepo($url, 'gl-fixture');

        $client = self::createClient();
        $payload = json_encode([
            'object_kind' => 'push',
            'project' => ['git_http_url' => $url],
        ]);
        $client->request('POST', '/webhook/gitlab', [], [], $this->glHeaders(), (string) $payload);

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $json = $this->json($client);
        $this->assertTrue($json['ok']);
        $this->assertTrue($json['reindexed']);
        $this->assertSame('gl-fixture', $json['repo']);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, string> en-têtes d'un webhook GitHub signé */
    private function ghHeaders(string $event, string $body, ?string $signature = null): array
    {
        return [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => $event,
            'HTTP_X_HUB_SIGNATURE_256' => $signature ?? ('sha256=' . hash_hmac('sha256', $body, self::GH_SECRET)),
        ];
    }

    /** @return array<string, string> en-têtes d'un webhook GitLab authentifié */
    private function glHeaders(): array
    {
        return [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITLAB_TOKEN' => self::GL_TOKEN,
        ];
    }

    /** @return array<array-key, mixed> */
    private function json(KernelBrowser $client): array
    {
        $decoded = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * Crée un petit dépôt git local (fixture) et renvoie son URL file://.
     * Le clone `git clone --depth 1` fonctionne hors-ligne avec file://.
     */
    private function makeGitFixture(): string
    {
        $dir = sys_get_temp_dir() . '/codesearch-wh-fixture-' . bin2hex(random_bytes(6));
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

    /** Écrit le fichier local de dépôts (isolé en test) avec une entrée pointant vers $url. */
    private function configureLocalRepo(string $url, string $name): void
    {
        $file = $this->localFilePath();
        $code = "<?php\n\nreturn " . var_export([$name => ['url' => $url, 'name' => $name]], true) . ";\n";
        file_put_contents($file, $code);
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
}
