<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\ZoektClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Tests unitaires de ZoektClient.
 *
 * La normalisation des clés (lowerKeys) et la lecture tolante la casse
 * (jget) sont testées directement (méthodes statiques publiques).
 * Le comportement HTTP (search, printFile, health) est testé avec
 * MockHttpClient : aucune requête réseau réelle n'est émise.
 */
final class ZoektClientTest extends TestCase
{
    // ---------------------------------------------------------------- lowerKeys / jget

    public function testLowerKeysLowercasesTopLevelKeys(): void
    {
        $in = ['MatchCount' => 3, 'FileName' => 'src/Foo.php'];
        $out = ZoektClient::lowerKeys($in);

        $this->assertSame(['matchcount' => 3, 'filename' => 'src/Foo.php'], $out);
    }

    public function testLowerKeysRecursesIntoNestedArrays(): void
    {
        $in = [
            'RepoMatches' => [
                ['RepoName' => 'zoekt', 'FileMatches' => [['FileName' => 'a.go', 'LineMatches' => [['LineNumber' => 42]]]]],
            ],
        ];
        $out = ZoektClient::lowerKeys($in);

        $this->assertSame([
            'repomatches' => [
                [
                    'reponame' => 'zoekt',
                    'filematches' => [
                        ['filename' => 'a.go', 'linematches' => [['linenumber' => 42]]],
                    ],
                ],
            ],
        ], $out);
    }

    public function testLowerKeysPreservesNumericKeysAndScalarValues(): void
    {
        $in = ['Liste' => [1, 2, 'Trois' => 'valeur'], 'NOMBRE' => 7];
        $out = ZoektClient::lowerKeys($in);

        // Clés numériques inchangées (is_string($k) faux), valeurs scalaires intactes.
        $this->assertIsArray($out['liste'] ?? null);
        $this->assertSame(0, array_key_first($out['liste']));
        $this->assertSame('valeur', $out['liste']['trois']);
        $this->assertSame(7, $out['nombre']);
    }

    public function testJgetIsCaseInsensitive(): void
    {
        $data = ['MatchCount' => 5, 'nested' => ['RepoName' => 'x']];

        $this->assertSame(5, ZoektClient::jget($data, 'matchcount'));
        $this->assertSame(5, ZoektClient::jget($data, 'MATCHCOUNT'));
        $this->assertSame(5, ZoektClient::jget($data, 'MatchCount'));
        $this->assertSame('x', ZoektClient::jget($data['nested'], 'reponame'));
        $this->assertSame('x', ZoektClient::jget($data['nested'], 'RepoName'));
    }

    public function testJgetReturnsDefaultWhenKeyMissing(): void
    {
        $this->assertNull(ZoektClient::jget([], 'absent'));
        $this->assertSame('fallback', ZoektClient::jget(['a' => 1], 'absent', 'fallback'));
    }

    // ---------------------------------------------------------------- search() via MockHttpClient

    public function testSearchNormalizesKeysOfZoektResponse(): void
    {
        $zoektBody = json_encode([
            'MatchCount' => 2,
            'RepoMatches' => [
                ['RepoName' => 'demo', 'FileMatches' => [['FileName' => 'a.php', 'LineMatches' => []]]],
            ],
        ], \JSON_THROW_ON_ERROR);

        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse($zoektBody));
        $client = new ZoektClient('http://zoekt.test', $http);

        $result = $client->search('foo');

        $this->assertTrue($result['ok']);
        $this->assertNull($result['error']);
        // Clés normalisées en minuscules, de façon recursive.
        $this->assertSame(2, ZoektClient::jget($result['data'], 'matchcount'));

        $repoMatches = $result['data']['repomatches'] ?? null;
        $this->assertIsArray($repoMatches);
        $firstRepo = $repoMatches[0] ?? null;
        $this->assertIsArray($firstRepo);
        $this->assertSame('demo', ZoektClient::jget($firstRepo, 'reponame'));

        $fileMatches = $firstRepo['filematches'] ?? null;
        $this->assertIsArray($fileMatches);
        $firstFile = $fileMatches[0] ?? null;
        $this->assertIsArray($firstFile);
        $this->assertSame('a.php', ZoektClient::jget($firstFile, 'filename'));
    }

    public function testSearchHandlesConnectionRefusedGracefully(): void
    {
        // Simulation d'un zoekt injoignable : l'exception HttpClient est
        // attrapée par ZoektClient::request() -> structure d'erreur, pas de crash.
        $http = new MockHttpClient(static function (): never {
            throw new TransportException('Connection refused', 0);
        });
        $client = new ZoektClient('http://127.0.0.1:1', $http);

        $result = $client->search('foo');

        $this->assertFalse($result['ok']);
        $this->assertIsString($result['error']);
        $this->assertNotSame('', $result['error']);
        $this->assertSame([], $result['data']);
    }

    public function testSearchHandlesHttpErrorStatus(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('<html>boom</html>', ['http_code' => 500]));
        $client = new ZoektClient('http://zoekt.test', $http);

        $result = $client->search('foo');

        $this->assertFalse($result['ok']);
        $this->assertSame('boom', $result['error']);
        $this->assertSame([], $result['data']);
    }

    public function testSearchHandlesInvalidJson(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('not-json'));
        $client = new ZoektClient('http://zoekt.test', $http);

        $result = $client->search('foo');

        $this->assertFalse($result['ok']);
        $this->assertSame('Reponse JSON invalide de Zoekt.', $result['error']);
    }

    public function testReposReturnsEmptyListWhenZoektIsDown(): void
    {
        $http = new MockHttpClient(static function (): never {
            throw new TransportException('Connection refused', 0);
        });
        $client = new ZoektClient('http://127.0.0.1:1', $http);

        $this->assertSame([], $client->repos());
    }

    // ---------------------------------------------------------------- printFile / health / ready

    public function testPrintFileReturnsContentOnSuccess(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse("ligne1\nligne2\n"));
        $client = new ZoektClient('http://zoekt.test', $http);

        $this->assertSame("ligne1\nligne2\n", $client->printFile('demo', 'a.php'));
    }

    public function testPrintFileReturnsNullOnTransportError(): void
    {
        $http = new MockHttpClient(static function (): never {
            throw new TransportException('Connection refused', 0);
        });
        $client = new ZoektClient('http://127.0.0.1:1', $http);

        $this->assertNull($client->printFile('demo', 'a.php'));
    }

    public function testPrintFileReturnsNullOnHttpStatus(): void
    {
        // Zoekt répond 418 (teapot) quand le fichier est introuvable.
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 418]));
        $client = new ZoektClient('http://zoekt.test', $http);

        $this->assertNull($client->printFile('demo', 'absent.php'));
    }

    public function testHealthAndReadyAreFalseWhenZoektIsDown(): void
    {
        $http = new MockHttpClient(static function (): never {
            throw new TransportException('Connection refused', 0);
        });
        $client = new ZoektClient('http://127.0.0.1:1', $http);

        $this->assertFalse($client->health());
        $this->assertFalse($client->ready());
    }

    public function testHealthIsTrueOnOkResponse(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(''));
        $client = new ZoektClient('http://zoekt.test', $http);

        $this->assertTrue($client->health());
        $this->assertTrue($client->ready());
    }

    public function testBaseUrlIsExposed(): void
    {
        $client = new ZoektClient('http://zoekt.test:6070', new MockHttpClient());
        $this->assertSame('http://zoekt.test:6070', $client->baseUrl());
    }
}
