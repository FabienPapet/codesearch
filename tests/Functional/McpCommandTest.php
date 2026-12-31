<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Test fonctionnel de la commande app:mcp : un vrai processus `php
 * bin/console app:mcp` (APP_ENV=test, kernel de test) avec un stdin simule
 * (Process::setInput) ; les reponses JSON-RPC sont lues sur stdout.
 *
 * Zoekt peut etre absent (CI) : le tool search doit alors renvoyer une
 * erreur structuree (isError), jamais un crash ni du bruit sur stdout.
 */
final class McpCommandTest extends TestCase
{
    private const TIMEOUT = 120;

    public function testInitializeToolsListAndSearchCall(): void
    {
        $lines = $this->runCommand([
            $this->encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'codesearch-test', 'version' => '0'],
            ]]),
            $this->encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']),
            $this->encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']),
            $this->encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => [
                'name' => 'search',
                'arguments' => ['query' => 'TokenPool', 'num' => 5],
            ]]),
        ]);

        // Une reponse par requete (la notification n'en produit pas).
        $this->assertCount(3, $lines);

        // 1. Handshake initialize.
        $init = $lines[0];
        $this->assertSame('2.0', $init['jsonrpc']);
        $this->assertSame(1, $init['id']);
        $this->assertSame('2025-06-18', $init['result']['protocolVersion']);
        $this->assertArrayHasKey('tools', $init['result']['capabilities']);
        $this->assertSame('codesearch', $init['result']['serverInfo']['name']);

        // 2. tools/list : les 7 tools, avec annotations (spec 2025-06-18).
        $names = array_column($lines[1]['result']['tools'], 'name');
        $this->assertSame([
            'search', 'repos', 'read_file', 'search_repos', 'add_repo', 'remove_repo', 'health',
        ], $names);
        $annotations = [];
        /** @var list<array{name: string, annotations?: array<string, bool>}> $tools */
        $tools = $lines[1]['result']['tools'];
        foreach ($tools as $tool) {
            $annotations[$tool['name']] = $tool['annotations'] ?? null;
        }
        $this->assertSame(['readOnlyHint' => true], $annotations['search']);
        $this->assertSame(['destructiveHint' => true], $annotations['add_repo']);
        $this->assertSame(['destructiveHint' => true], $annotations['remove_repo']);

        // 3. tools/call search : quel que soit l'etat de Zoekt (present en local,
        //    absent en CI), la reponse est un contenu textuel non vide ; Zoekt en
        //    ligne -> payload JSON {ok:true,...} ; absent -> isError + message brut.
        $content = $lines[2]['result']['content'];
        $this->assertCount(1, $content);
        $this->assertSame('text', $content[0]['type']);
        $this->assertNotSame('', $content[0]['text']);

        $payload = json_decode((string) $content[0]['text'], true);
        if (($lines[2]['result']['isError'] ?? false) === true) {
            // Zoekt absent : le texte est le message d'erreur brut (pas du JSON).
            $this->assertNull($payload);
            $this->assertNotSame('', $content[0]['text']);
        } else {
            // Zoekt en ligne : payload JSON structure.
            $this->assertIsArray($payload);
            $this->assertArrayHasKey('ok', $payload);
            $this->assertTrue($payload['ok']);
            $this->assertArrayHasKey('data', $payload);
        }
    }

    public function testUnknownMethodReturnsMethodNotFound(): void
    {
        $lines = $this->runCommand([
            $this->encode(['jsonrpc' => '2.0', 'id' => 42, 'method' => 'methode/inconnue']),
        ]);

        $this->assertCount(1, $lines);
        $this->assertSame(42, $lines[0]['id']);
        $this->assertSame(-32601, $lines[0]['error']['code']);
        $this->assertStringContainsString('methode/inconnue', $lines[0]['error']['message']);
    }

    public function testStdoutCarriesOnlyProtocolLines(): void
    {
        // Chaque ligne de stdout doit etre un JSON-RPC valide : aucun log de
        // debug ne doit polluer le canal protocole (les logs vont sur STDERR).
        $lines = $this->runCommand([
            $this->encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => new \stdClass()]),
            $this->encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']),
            $this->encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => [
                'name' => 'health',
                'arguments' => new \stdClass(),
            ]]),
        ]);

        $this->assertCount(3, $lines);
        foreach ($lines as $line) {
            $this->assertSame('2.0', $line['jsonrpc']);
        }

        // Le tool health repond toujours (Zoekt up ou down).
        $payload = json_decode((string) $lines[2]['result']['content'][0]['text'], true);
        $this->assertIsArray($payload);
        $this->assertTrue($payload['ok']);
        $this->assertArrayHasKey('zoekt', $payload);
        $this->assertArrayHasKey('repos_configured', $payload);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param list<string> $inputLines
     *
     * @return list<array<string, mixed>>
     */
    private function runCommand(array $inputLines): array
    {
        $process = new Process(
            [PHP_BINARY, '-d', 'display_errors=Off', '-d', 'error_reporting=0', 'bin/console', 'app:mcp'],
            \dirname(__DIR__, 2),
            ['APP_ENV' => 'test', 'SHELL_VERBOSITY' => '-1'],
            null,
            self::TIMEOUT,
        );
        $process->setInput(implode("\n", $inputLines) . "\n");
        $process->mustRun();

        $output = trim($process->getOutput());
        $this->assertNotSame('', $output, 'Aucune sortie sur stdout.');

        $lines = [];
        foreach (explode("\n", $output) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            $this->assertIsArray($decoded, 'Ligne stdout non JSON : ' . $line);
            $lines[] = $decoded;
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encode(array $payload): string
    {
        return json_encode($payload, \JSON_THROW_ON_ERROR);
    }
}