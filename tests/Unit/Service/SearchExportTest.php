<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\SearchExport;
use PHPUnit\Framework\TestCase;

final class SearchExportTest extends TestCase
{
    /** @var list<array{repo: string, file: string, line: int, text: string}> */
    private array $rows = [
        ['repo' => 'demo', 'file' => 'src/a.php', 'line' => 12, 'text' => 'function test() {}'],
    ];

    public function testCsvIsDownloadableAndUsesNormalizedColumns(): void
    {
        $response = (new SearchExport())->csv($this->rows);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="codesearch-results.csv"', $response->headers->get('Content-Disposition'));
        $this->assertSame('1', $response->headers->get('X-CodeSearch-Match-Count'));
        $this->assertSame(
            "repo,file,line,content\ndemo,src/a.php,12,function test() {}\n",
            $response->getContent(),
        );
    }

    public function testJsonIsDownloadableAndUsesNormalizedResults(): void
    {
        $response = (new SearchExport())->json($this->rows, 'function');
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="codesearch-results.json"', $response->headers->get('Content-Disposition'));
        $this->assertSame('1', $response->headers->get('X-CodeSearch-Match-Count'));
        $this->assertTrue($data['ok']);
        $this->assertSame('function', $data['query']);
        $this->assertSame(1, $data['match_count']);
        $this->assertSame($this->rows, $data['results']);
    }

    public function testJsonSubstitutesInvalidUtf8InsteadOfFailing(): void
    {
        $response = (new SearchExport())->json([
            ['repo' => 'demo', 'file' => 'a.php', 'line' => 1, 'text' => "\xB0\x80"],
        ], 'query');
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame(1, $data['match_count']);
        $this->assertArrayHasKey('text', $data['results'][0]);
    }

    public function testEmptyCsvKeepsHeader(): void
    {
        $response = (new SearchExport())->csv([]);

        $this->assertSame("repo,file,line,content\n", $response->getContent());
        $this->assertSame('0', $response->headers->get('X-CodeSearch-Match-Count'));
    }
}
