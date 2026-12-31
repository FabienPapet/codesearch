<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Controller\ApiController;
use App\Service\GitManager;
use App\Service\Indexer;
use App\Service\McpServer;
use App\Service\RepoManager;
use App\Service\RepoWriter;
use App\Service\TokenPool;
use App\Service\ZoektClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Tests unitaires du handler JSON-RPC MCP — sans kernel ni processus :
 * McpServer est construit a la main avec de vrais services (RepooManager,
 * TokenPool, ...) mais un MockHttpClient pour tout le HTTP.
 */
final class McpServerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/mcp-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/config', 0o755, true);
    }

    protected function tearDown(): void
    {
        RepoManager::rrmdir($this->tmpDir);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<array-key, mixed> $payload
     */
    private function json(array $payload): string
    {
        return json_encode($payload, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param callable(string): MockResponse $http
     */
    private function server(callable $http, bool $withReposConfig = false): McpServer
    {
        $mock = new MockHttpClient($http);

        if ($withReposConfig) {
            file_put_contents(
                $this->tmpDir . '/config/repos.php',
                "<?php return [['url' => 'https://github.com/acme/widget.git']];"
            );
        }

        $repoManager = new RepoManager($this->tmpDir . '/data', $this->tmpDir, $this->tmpDir . '/var/repos.local.php');
        $tokens = new TokenPool($this->tmpDir);
        $git = new GitManager($this->tmpDir . '/data/repos');
        $indexer = new Indexer($repoManager, $git, $tokens);

        return new McpServer(
            new ZoektClient('http://zoekt.test', $mock),
            $repoManager,
            new ApiController(),
            $mock,
            $tokens,
            new RepoWriter($repoManager, $indexer),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function request(McpServer $server, string $json): array
    {
        $response = $server->handle($json);
        self::assertNotNull($response, 'Une réponse JSON-RPC était attendue.');

        $decoded = json_decode($response, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    // ---------------------------------------------------------------- handshake initialize

    public function testInitializeHandshake(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $res = $this->request($server, $this->json([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => McpServer::PROTOCOL_VERSION,
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'test', 'version' => '0'],
            ],
        ]));

        $this->assertSame('2.0', $res['jsonrpc']);
        $this->assertSame(1, $res['id']);
        $this->assertSame(McpServer::PROTOCOL_VERSION, $res['result']['protocolVersion']);
        $this->assertArrayHasKey('tools', $res['result']['capabilities']);
        $this->assertSame('codesearch', $res['result']['serverInfo']['name']);
        $this->assertSame(McpServer::SERVER_VERSION, $res['result']['serverInfo']['version']);
    }

    public function testInitializedNotificationGetsNoResponse(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $this->assertNull($server->handle($this->json([
            'jsonrpc' => '2.0',
            'method' => 'notifications/initialized',
        ])));
    }

    // ---------------------------------------------------------------- tools/list

    public function testToolsListContainsTheSevenTools(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $res = $this->request($server, $this->json(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']));

        $this->assertSame(2, $res['id']);
        $names = array_column($res['result']['tools'], 'name');
        $this->assertSame([
            'search', 'repos', 'read_file', 'search_repos', 'add_repo', 'remove_repo', 'health',
        ], $names);

        $tools = $res['result']['tools'] ?? null;
        self::assertIsArray($tools);
        foreach ($tools as $tool) {
            self::assertIsArray($tool);
            $this->assertArrayHasKey('description', $tool);
            $this->assertSame('object', $tool['inputSchema']['type']);
        }
    }

    // ---------------------------------------------------------------- tools/call

    public function testToolsCallSearchReturnsJsonText(): void
    {
        $zoektBody = $this->json([
            'MatchCount' => 2,
            'RepoMatches' => [
                ['RepoName' => 'demo', 'FileMatches' => [['FileName' => 'a.php', 'LineMatches' => []]]],
            ],
        ]);

        $server = $this->server(static fn (): MockResponse => new MockResponse($zoektBody));

        $res = $this->request($server, $this->json([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'search', 'arguments' => ['query' => 'TokenPool', 'num' => 5]],
        ]));

        $this->assertArrayNotHasKey('error', $res);
        $this->assertArrayNotHasKey('isError', $res['result']);
        $content = $res['result']['content'];
        $this->assertCount(1, $content);
        $this->assertSame('text', $content[0]['type']);

        $payload = json_decode((string) $content[0]['text'], true);
        $this->assertIsArray($payload);
        $this->assertTrue($payload['ok']);
        $this->assertSame('TokenPool', $payload['query']);
        $this->assertSame(2, $payload['data']['matchcount']);
    }

    public function testToolsCallSearchReturnsStructuredErrorWhenZoektIsDown(): void
    {
        $server = $this->server(static function (): never {
            throw new TransportException('Connection refused', 0);
        });

        $res = $this->request($server, $this->json([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => ['name' => 'search', 'arguments' => ['query' => 'foo']],
        ]));

        $this->assertTrue($res['result']['isError']);
        $this->assertNotSame('', $res['result']['content'][0]['text']);
    }

    public function testToolsCallSearchWithoutQueryIsError(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $res = $this->request($server, $this->json([
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'tools/call',
            'params' => ['name' => 'search', 'arguments' => new \stdClass()],
        ]));

        $this->assertTrue($res['result']['isError']);
        $this->assertStringContainsString('query', $res['result']['content'][0]['text']);
    }

    public function testToolsCallReposListsConfiguredRepos(): void
    {
        $server = $this->server(
            fn (): MockResponse => new MockResponse($this->json(['MatchCount' => 0])),
            withReposConfig: true,
        );

        $res = $this->request($server, $this->json([
            'jsonrpc' => '2.0',
            'id' => 6,
            'method' => 'tools/call',
            'params' => ['name' => 'repos', 'arguments' => new \stdClass()],
        ]));

        $payload = json_decode((string) $res['result']['content'][0]['text'], true);
        $this->assertTrue($payload['ok']);
        $this->assertSame(1, $payload['count']);
        $this->assertSame('github.com_acme_widget', $payload['repos'][0]['name']);
        $this->assertSame('https://github.com/acme/widget.git', $payload['repos'][0]['url']);
        $this->assertSame('github', $payload['repos'][0]['provider']);
        $this->assertFalse($payload['repos'][0]['indexed']);
    }

    public function testToolsCallHealthReportsZoektState(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $res = $this->request($server, $this->json([
            'jsonrpc' => '2.0',
            'id' => 7,
            'method' => 'tools/call',
            'params' => ['name' => 'health', 'arguments' => new \stdClass()],
        ]));

        $payload = json_decode((string) $res['result']['content'][0]['text'], true);
        $this->assertTrue($payload['ok']);
        $this->assertTrue($payload['zoekt']['health']);
        $this->assertTrue($payload['zoekt']['ready']);
        $this->assertSame('http://zoekt.test', $payload['zoekt']['base_url']);
        $this->assertSame(0, $payload['repos_configured']);
    }

    public function testToolsCallSearchReposUsesBrowseApi(): void
    {
        $githubBody = $this->json([
            'items' => [
                ['name' => 'zoekt', 'full_name' => 'sourcegraph/zoekt', 'clone_url' => 'https://github.com/sourcegraph/zoekt.git', 'stargazers_count' => 6000],
            ],
        ]);

        $server = $this->server(static fn (): MockResponse => new MockResponse($githubBody));

        $res = $this->request($server, $this->json([
            'jsonrpc' => '2.0',
            'id' => 8,
            'method' => 'tools/call',
            'params' => ['name' => 'search_repos', 'arguments' => ['query' => 'zoekt']],
        ]));

        $payload = json_decode((string) $res['result']['content'][0]['text'], true);
        $this->assertTrue($payload['ok']);
        $this->assertSame('github', $payload['provider']);
        $this->assertCount(1, $payload['items']);
        $this->assertSame('sourcegraph/zoekt', $payload['items'][0]['full_name']);
    }

    public function testToolsCallAddRepoRejectsInvalidUrl(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $res = $this->request($server, $this->json([
            'jsonrpc' => '2.0',
            'id' => 9,
            'method' => 'tools/call',
            'params' => ['name' => 'add_repo', 'arguments' => ['url' => 'pas-une-url']],
        ]));

        $this->assertTrue($res['result']['isError']);
        $this->assertStringContainsString('URL invalide', $res['result']['content'][0]['text']);
    }

    public function testToolsCallRemoveUnknownRepoIsError(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $res = $this->request($server, $this->json([
            'jsonrpc' => '2.0',
            'id' => 10,
            'method' => 'tools/call',
            'params' => ['name' => 'remove_repo', 'arguments' => ['name' => 'inexistant']],
        ]));

        $this->assertTrue($res['result']['isError']);
        $this->assertStringContainsString('inexistant', $res['result']['content'][0]['text']);
    }

    public function testToolsCallUnknownToolReturnsInvalidParams(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $res = $this->request($server, $this->json([
            'jsonrpc' => '2.0',
            'id' => 11,
            'method' => 'tools/call',
            'params' => ['name' => 'outil-inconnu', 'arguments' => new \stdClass()],
        ]));

        $this->assertSame(-32602, $res['error']['code']);
        $this->assertStringContainsString('outil-inconnu', $res['error']['message']);
    }

    // ---------------------------------------------------------------- erreurs JSON-RPC

    public function testUnknownMethodReturns32601(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $res = $this->request($server, $this->json([
            'jsonrpc' => '2.0',
            'id' => 12,
            'method' => 'resources/list',
        ]));

        $this->assertSame(-32601, $res['error']['code']);
        $this->assertStringContainsString('resources/list', $res['error']['message']);
    }

    public function testUnknownNotificationIsIgnored(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $this->assertNull($server->handle($this->json([
            'jsonrpc' => '2.0',
            'method' => 'notifications/quelque-chose',
        ])));
    }

    public function testMalformedJsonReturnsParseError(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $res = $this->request($server, '{pas du json');

        $this->assertSame(-32700, $res['error']['code']);
        $this->assertNull($res['id']);
    }

    public function testEmptyLinesAreIgnored(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $this->assertNull($server->handle(''));
        $this->assertNull($server->handle('   '));
    }

    public function testBatchRequestsReturnOneResponsePerRequest(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $batch = $this->json([
            ['jsonrpc' => '2.0', 'id' => 20, 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'id' => 21, 'method' => 'inconnu'],
        ]);

        $response = $server->handle($batch);
        $this->assertNotNull($response);

        $decoded = json_decode($response, true);
        $this->assertIsArray($decoded);
        $this->assertCount(2, $decoded);
        $this->assertSame(20, $decoded[0]['id']);
        $this->assertSame(-32601, $decoded[1]['error']['code']);
    }

    public function testBatchIsRejectedOnHttpTransport(): void
    {
        // Spec MCP 2025-06-18 : plus de batch. Le transport HTTP (allowBatch
        //=false) repond une erreur -32600 ; le stdio garde le batch (back-compat).
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $response = $server->handle(
            $this->json([
                ['jsonrpc' => '2.0', 'id' => 30, 'method' => 'ping'],
            ]),
            allowBatch: false,
        );
        $this->assertNotNull($response);

        $decoded = json_decode($response, true);
        $this->assertIsArray($decoded);
        $this->assertSame(-32600, $decoded['error']['code']);
        $this->assertNull($decoded['id']);
    }

    public function testToolsListCarriesAnnotations(): void
    {
        // Spec 2025-06-18 : chaque tool declare readOnlyHint / destructiveHint.
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $res = $this->request($server, $this->json(['jsonrpc' => '2.0', 'id' => 31, 'method' => 'tools/list']));

        $byName = [];
        /** @var list<array{name: string, annotations: array<string, bool>}> $tools */
        $tools = $res['result']['tools'];
        foreach ($tools as $tool) {
            $byName[$tool['name']] = $tool['annotations'];
        }

        foreach (['search', 'repos', 'read_file', 'search_repos', 'health'] as $name) {
            $this->assertSame(['readOnlyHint' => true], $byName[$name], "annotations du tool $name");
        }
        $this->assertSame(['destructiveHint' => true], $byName['add_repo']);
        $this->assertSame(['destructiveHint' => true], $byName['remove_repo']);
    }

    public function testPingReturnsEmptyResult(): void
    {
        $server = $this->server(static fn (): MockResponse => new MockResponse('{}'));

        $res = $this->request($server, $this->json(['jsonrpc' => '2.0', 'id' => 22, 'method' => 'ping']));

        // Decodage associe : l'objet vide JSON {} devient un tableau vide.
        $this->assertSame([], $res['result']);
    }
}