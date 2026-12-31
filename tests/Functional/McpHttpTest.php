<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Transport MCP HTTP : POST /mcp (JSON-RPC 2.0, stateless).
 *
 * Déterministe et hors-ligne : les clés viennent de putenv() (restaurées
 * après chaque test), Zoekt peut être absent (le tool search répond alors
 * isError — jamais un crash). Isolation config : McpHttpConfig lit
 * var/test-config (bloc when@test) → « aucune clé » par défaut (default deny).
 */
final class McpHttpTest extends WebTestCase
{
    private const KEY = 'mcp_test_abc123';

    /** @var array<string, string|false> valeurs d'env à restaurer */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['MCP_HTTP_KEYS', 'MCP_HTTP_KEY'] as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            $value === false ? putenv($key) : putenv($key . '=' . $value);
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------- default deny

    public function testPostWithoutKeysConfiguredIs403(): void
    {
        // Aucune clé configurée (fichier de test vide + pas d'env) → 403.
        $client = self::createClient();
        $client->request('POST', '/mcp', [], [], $this->headers(null), $this->encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => new \stdClass(),
        ]));

        $this->assertSame(403, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('désactivé', (string) $this->json($client)['error']);
    }

    public function testPostWithoutKeyHeaderIs401(): void
    {
        putenv('MCP_HTTP_KEYS=' . self::KEY);

        $client = self::createClient();
        $client->request('POST', '/mcp', [], [], $this->headers(null), $this->encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping',
        ]));

        $this->assertSame(401, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('X-API-Key', (string) $this->json($client)['error']);
    }

    public function testPostWithInvalidKeyIs401(): void
    {
        putenv('MCP_HTTP_KEYS=' . self::KEY);

        $client = self::createClient();
        $client->request('POST', '/mcp', [], [], $this->headers('mauvaise-cle'), $this->encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping',
        ]));

        $this->assertSame(401, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('invalide', (string) $this->json($client)['error']);
    }

    // ---------------------------------------------------------------- protocole

    public function testInitializeHandshakeOverHttp(): void
    {
        putenv('MCP_HTTP_KEYS=' . self::KEY);

        $client = self::createClient();
        $client->request('POST', '/mcp', [], [], $this->headers(self::KEY), $this->encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'codesearch-test-http', 'version' => '0'],
            ],
        ]));

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('application/json', (string) $client->getResponse()->headers->get('Content-Type'));

        $res = $this->json($client);
        $this->assertSame('2.0', $res['jsonrpc']);
        $this->assertSame(1, $res['id']);
        $this->assertSame('2025-06-18', $res['result']['protocolVersion']);
        $this->assertArrayHasKey('tools', $res['result']['capabilities']);
        $this->assertSame('codesearch', $res['result']['serverInfo']['name']);
    }

    public function testToolsListOverHttpCarriesSevenAnnotatedTools(): void
    {
        putenv('MCP_HTTP_KEYS=' . self::KEY);

        $client = self::createClient();
        $client->request('POST', '/mcp', [], [], $this->headers(self::KEY), $this->encode([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list',
        ]));

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $res = $this->json($client);

        $tools = $res['result']['tools'];
        $this->assertCount(7, $tools);
        $this->assertSame('search', $tools[0]['name']);
        $this->assertSame(['readOnlyHint' => true], $tools[0]['annotations']);
        $this->assertSame(['destructiveHint' => true], $tools[4]['annotations']); // add_repo
    }

    public function testToolsCallSearchToleratesZoektDown(): void
    {
        putenv('MCP_HTTP_KEYS=' . self::KEY);

        $client = self::createClient();
        $client->request('POST', '/mcp', [], [], $this->headers(self::KEY), $this->encode([
            'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => [
                'name' => 'search',
                'arguments' => ['query' => 'TokenPool', 'num' => 5],
            ],
        ]));

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $res = $this->json($client);

        // Zoekt en ligne → payload JSON ; absent → isError. Jamais de crash.
        $this->assertArrayHasKey('result', $res);
        $content = $res['result']['content'];
        $this->assertCount(1, $content);
        $this->assertSame('text', $content[0]['type']);
        $this->assertNotSame('', $content[0]['text']);

        $payload = json_decode((string) $content[0]['text'], true);
        if (($res['result']['isError'] ?? false) === true) {
            $this->assertNull($payload);
        } else {
            $this->assertIsArray($payload);
            $this->assertTrue($payload['ok']);
        }
    }

    public function testUnknownMethodReturns32601InHttp200(): void
    {
        putenv('MCP_HTTP_KEYS=' . self::KEY);

        $client = self::createClient();
        $client->request('POST', '/mcp', [], [], $this->headers(self::KEY), $this->encode([
            'jsonrpc' => '2.0', 'id' => 4, 'method' => 'methode/inconnue',
        ]));

        // Les erreurs de protocole voyagent dans une réponse HTTP 200.
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $res = $this->json($client);
        $this->assertSame(-32601, $res['error']['code']);
        $this->assertSame(4, $res['id']);
    }

    public function testBatchIsRejectedOnHttpTransport(): void
    {
        putenv('MCP_HTTP_KEYS=' . self::KEY);

        $client = self::createClient();
        // Batch JSON-RPC (tableau) : refuse par le transport HTTP (-32600).
        $client->request('POST', '/mcp', [], [], $this->headers(self::KEY), $this->encodeList([
            ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'ping'],
        ]));

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $res = $this->json($client);
        $this->assertSame(-32600, $res['error']['code']);
    }

    public function testMalformedJsonReturnsParseError(): void
    {
        putenv('MCP_HTTP_KEYS=' . self::KEY);

        $client = self::createClient();
        $client->request('POST', '/mcp', [], [], $this->headers(self::KEY), '{pas du json');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $res = $this->json($client);
        $this->assertSame(-32700, $res['error']['code']);
    }

    public function testNotificationIsAccepted202WithoutBody(): void
    {
        putenv('MCP_HTTP_KEYS=' . self::KEY);

        $client = self::createClient();
        $client->request('POST', '/mcp', [], [], $this->headers(self::KEY), $this->encode([
            'jsonrpc' => '2.0', 'method' => 'notifications/initialized',
        ]));

        $this->assertSame(202, $client->getResponse()->getStatusCode());
        // Corps vide ou objet JSON vide : les deux signifient « pas de contenu ».
        $body = trim((string) $client->getResponse()->getContent());
        $this->assertContains($body, ['', '{}']);
    }

    // ---------------------------------------------------------------- methodes non supportees

    public function testGetIs405WithAllowHeader(): void
    {
        putenv('MCP_HTTP_KEYS=' . self::KEY);

        $client = self::createClient();
        $client->request('GET', '/mcp');

        $this->assertSame(405, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('POST', (string) $client->getResponse()->headers->get('Allow'));
    }

    public function testDeleteIs405(): void
    {
        putenv('MCP_HTTP_KEYS=' . self::KEY);

        $client = self::createClient();
        $client->request('DELETE', '/mcp');

        $this->assertSame(405, $client->getResponse()->getStatusCode());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $payload
     */
    private function encode(array $payload): string
    {
        return json_encode($payload, \JSON_THROW_ON_ERROR);
    }

    /**
     * Encode une liste JSON (batch JSON-RPC) — variante de encode() dont le
     * type n'accepte que des pairescle-valeur.
     *
     * @param list<array<string, mixed>> $list
     */
    private function encodeList(array $list): string
    {
        return json_encode($list, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, string>
     */
    private function headers(?string $key): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];
        if ($key !== null) {
            $headers['HTTP_X_API_KEY'] = $key;
        }

        return $headers;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client): array
    {
        // Le corps peut contenir des séquences \uXXXX (JSONéchappé par le
        // serveur MCP) : on décode d'abord, puis on décode à nouveau si le
        // résultat est une chaîne JSON elle-même (double encodage possible).
        $content = (string) $client->getResponse()->getContent();
        $decoded = json_decode($content, true);
        if (!is_array($decoded) && is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }
        if (!is_array($decoded)) {
            $decoded = json_decode(str_replace('\u0022', '"', $content), true);
        }

        $this->assertIsArray($decoded, 'Réponse non JSON : ' . $content);

        return $decoded;
    }
}