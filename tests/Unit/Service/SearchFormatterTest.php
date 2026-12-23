<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\SearchFormatter;
use PHPUnit\Framework\TestCase;

/**
 * Formatage de la recherche (app:search) : construction de la requête Zoekt
 * et rendu table/json/csv. Tout est pur (statique) : aucun kernel, aucun réseau.
 */
final class SearchFormatterTest extends TestCase
{
    // ---------------------------------------------------------------- buildQuery

    public function testBuildQueryJoinsWordsWithSpaces(): void
    {
        $this->assertSame('foo bar baz', SearchFormatter::buildQuery(['foo', 'bar', 'baz'], null, false));
    }

    public function testBuildQueryTrimsAndDropsEmptyWords(): void
    {
        $this->assertSame('foo bar', SearchFormatter::buildQuery(['  foo ', '', 'bar'], null, false));
        $this->assertSame('', SearchFormatter::buildQuery(['', '  '], null, false));
    }

    public function testBuildQueryPrependsRepoTerm(): void
    {
        $this->assertSame('repo:zoekt TokenPool', SearchFormatter::buildQuery(['TokenPool'], 'zoekt', false));
    }

    public function testBuildQueryAppendsCaseYes(): void
    {
        $this->assertSame('TokenPool case:yes', SearchFormatter::buildQuery(['TokenPool'], null, true));
    }

    public function testBuildQueryCombinesAllParts(): void
    {
        $this->assertSame(
            'repo:zoekt regex:func \\w+\\( case:yes',
            SearchFormatter::buildQuery(['regex:func', '\\w+\\('], 'zoekt', true),
        );
    }

    public function testBuildQueryParenthesizesBooleanOrWhenCombinedWithRepo(): void
    {
        // Un « or » de haut niveau ne doit pas changer de priorité face à repo:.
        $this->assertSame(
            'repo:zoekt (foo or bar)',
            SearchFormatter::buildQuery(['foo or bar'], 'zoekt', false),
        );
    }

    public function testBuildQueryKeepsSimpleQueryUnparenthesized(): void
    {
        $this->assertSame('repo:zoekt foo bar', SearchFormatter::buildQuery(['foo', 'bar'], 'zoekt', false));
    }

    public function testBuildQueryIgnoresEmptyRepoOption(): void
    {
        $this->assertSame('foo', SearchFormatter::buildQuery(['foo'], '   ', false));
    }

    // ---------------------------------------------------------------- extractResults

    public function testExtractResultsReadsLowercasedZoektPayload(): void
    {
        // Payload déjà normalisé (clés minuscules) comme le produit ZoektClient.
        $data = [
            'result' => [
                'filematches' => [
                    [
                        'repo' => 'zoekt',
                        'filename' => 'api.go',
                        'matches' => [
                            ['linenum' => 90, 'fragments' => [['pre' => '', 'match' => 'func', 'post' => ' main() {']]],
                            ['linenum' => 91, 'line' => '  return nil'],
                        ],
                    ],
                    [
                        'repo' => 'flask',
                        'filename' => 'app.py',
                        'matches' => [
                            ['linenum' => 7, 'fragments' => [['pre' => 'def ', 'match' => 'main', 'post' => '():']]],
                        ],
                    ],
                ],
            ],
        ];

        $rows = SearchFormatter::extractResults($data);

        $this->assertCount(3, $rows);
        $this->assertSame(['zoekt', 'api.go', 90, 'func main() {'], [$rows[0]['repo'], $rows[0]['file'], $rows[0]['line'], $rows[0]['text']]);
        // La ligne brute de repli est passée par trim() comme les fragments.
        $this->assertSame('return nil', $rows[1]['text']);
        $this->assertSame(91, $rows[1]['line']);
        $this->assertSame(7, $rows[2]['line']);
        $this->assertSame('def main():', $rows[2]['text']);
    }

    public function testExtractResultsToleratesEmptyAndMalformedPayloads(): void
    {
        $this->assertSame([], SearchFormatter::extractResults([]));
        $this->assertSame([], SearchFormatter::extractResults(['result' => null]));
        $this->assertSame([], SearchFormatter::extractResults(['result' => ['filematches' => 'not-an-array']]));
        $this->assertSame([], SearchFormatter::extractResults(['result' => ['filematches' => ['nope', 42]]]));
    }

    // ---------------------------------------------------------------- json

    public function testJsonIsSingleLineWithExpectedEnvelope(): void
    {
        $rows = [
            ['repo' => 'zoekt', 'file' => 'api.go', 'line' => 90, 'text' => 'func main() {'],
            ['repo' => 'flask', 'file' => 'app.py', 'line' => 7, 'text' => 'def main():'],
        ];

        $json = SearchFormatter::json($rows, 'func');

        $this->assertStringNotContainsString("\n", $json);

        $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(['ok', 'query', 'match_count', 'results'], array_keys($decoded));
        $this->assertTrue($decoded['ok']);
        $this->assertSame('func', $decoded['query']);
        $this->assertSame(2, $decoded['match_count']);
        $this->assertCount(2, $decoded['results']);
        $this->assertSame($rows, $decoded['results']);
    }

    public function testJsonEncodesInvalidUtf8AsException(): void
    {
        $rows = [['repo' => "\xB0\x80", 'file' => 'f', 'line' => 1, 'text' => 'x']];

        $this->expectException(\JsonException::class);
        SearchFormatter::json($rows, 'q');
    }

    // ---------------------------------------------------------------- csv

    public function testCsvHasHeaderAndPlainRows(): void
    {
        $rows = [
            ['repo' => 'zoekt', 'file' => 'api.go', 'line' => 90, 'text' => 'func main() {'],
        ];

        $this->assertSame("repo,file,line,content\nzoekt,api.go,90,func main() {\n", SearchFormatter::csv($rows));
    }

    public function testCsvQuotesPerRfc4180(): void
    {
        $rows = [
            // Virgule, guillemets et saut de ligne dans le contenu.
            ['repo' => 'a,b', 'file' => 'say "hi".go', 'line' => 1, "text" => "line1\nline2"],
        ];

        $csv = SearchFormatter::csv($rows);

        $this->assertSame(
            "repo,file,line,content\n\"a,b\",\"say \"\"hi\"\".go\",1,\"line1\nline2\"\n",
            $csv,
        );
    }

    public function testCsvWithNoRowsKeepsHeaderOnly(): void
    {
        $this->assertSame("repo,file,line,content\n", SearchFormatter::csv([]));
    }

    // ---------------------------------------------------------------- table

    public function testTableAlignsColumnsAndTruncatesLongLines(): void
    {
        $rows = [
            ['repo' => 'zoekt', 'file' => 'api.go', 'line' => 90, 'text' => str_repeat('x', 200)],
            ['repo' => 'flask', 'file' => 'app.py', 'line' => 7, 'text' => 'short'],
        ];

        $table = SearchFormatter::table($rows, 120);
        $lines = explode("\n", $table);

        $this->assertCount(2, $lines);
        $this->assertStringStartsWith('zoekt', $lines[0]);
        $this->assertStringStartsWith('flask', $lines[1]);
        // Colonnes alignées : le fichier commence à la même position.
        $this->assertSame(mb_strpos($lines[0], 'api.go'), mb_strpos($lines[1], 'app.py'));
        // Ligne longue tronquée avec ellipse, jamais plus large que le terminal.
        $this->assertStringContainsString('…', $lines[0]);
        $this->assertLessThanOrEqual(120, mb_strwidth($lines[0]));
        $this->assertLessThanOrEqual(120, mb_strwidth($lines[1]));
        // La ligne courte n'est pas tronquée.
        $this->assertStringContainsString('short', $lines[1]);
    }

    public function testTableTruncatesLongRepoNames(): void
    {
        $rows = [
            ['repo' => str_repeat('r', 60), 'file' => 'f.go', 'line' => 1, 'text' => 'body'],
        ];

        $line = SearchFormatter::table($rows, 120);

        $this->assertStringContainsString(str_repeat('r', 19) . '…', $line);
        $this->assertStringNotContainsString(str_repeat('r', 20), $line);
    }

    public function testTableWithNoRowsIsEmpty(): void
    {
        $this->assertSame('', SearchFormatter::table([], 120));
    }

    public function testTableRespectsNarrowTerminalWidth(): void
    {
        $rows = [
            ['repo' => 'a-very-long-repository-name', 'file' => 'a/very/long/path/to/file.php', 'line' => 12, 'text' => str_repeat('y', 100)],
        ];

        $line = SearchFormatter::table($rows, 40);

        $this->assertLessThanOrEqual(40, mb_strwidth($line));
        $this->assertStringContainsString('…', $line);
    }
}
