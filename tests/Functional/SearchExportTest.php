<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SearchExportTest extends WebTestCase
{
    private KernelBrowser $client;
    private MockHttpClient $http;

    protected function setUp(): void
    {
        $this->http = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            json_encode([
                'Result' => [
                    'FileMatches' => [
                        [
                            'Repo' => 'demo',
                            'FileName' => 'src/a.php',
                            'Matches' => [
                                ['LineNum' => 12, 'Fragments' => [
                                    ['Pre' => '', 'Match' => 'function test() {}', 'Post' => ''],
                                ]],
                            ],
                        ],
                    ],
                ],
            ], \JSON_THROW_ON_ERROR),
        ));
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->client->getContainer()->set('http_client', $this->http);
    }

    public function testCsvExportReturnsNormalizedDownload(): void
    {
        $this->client->request('GET', '/api/search', ['q' => 'function', 'format' => 'csv']);
        $response = $this->client->getResponse();

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="codesearch-results.csv"', $response->headers->get('Content-Disposition'));
        $this->assertSame("repo,file,line,content\ndemo,src/a.php,12,function test() {}\n", $response->getContent());
    }

    public function testJsonExportReturnsNormalizedDownload(): void
    {
        $this->client->request('GET', '/api/search', ['q' => 'function', 'format' => 'json']);
        $response = $this->client->getResponse();
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('attachment; filename="codesearch-results.json"', $response->headers->get('Content-Disposition'));
        $this->assertSame(1, $data['match_count']);
        $this->assertSame('demo', $data['results'][0]['repo']);
        $this->assertSame('src/a.php', $data['results'][0]['file']);
        $this->assertSame(12, $data['results'][0]['line']);
    }

    public function testRawSearchResponseRemainsUnchanged(): void
    {
        $this->client->request('GET', '/api/search', ['q' => 'function']);
        $response = $this->client->getResponse();
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertArrayHasKey('data', $data);
        $this->assertArrayHasKey('result', $data['data']);
        $this->assertArrayNotHasKey('results', $data);
        $this->assertNull($response->headers->get('Content-Disposition'));
    }

    public function testMissingQueryAndUnknownFormatReturn400(): void
    {
        $this->client->request('GET', '/api/search', ['format' => 'csv']);
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/api/search', ['q' => 'function', 'format' => 'xml']);
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testSearchPageLinksToBothExports(): void
    {
        $this->client->request('GET', '/search', ['q' => 'function', 'num' => 25, 'ctx' => 2]);
        $response = $this->client->getResponse();
        $content = (string) $response->getContent();

        $this->assertSame(200, $response->getStatusCode(), $content);
        $this->assertStringContainsString('/api/search?', $content);
        $this->assertStringContainsString('format=csv', $content);
        $this->assertStringContainsString('format=json', $content);
        $this->assertStringContainsString('num=25', $content);
        $this->assertStringContainsString('ctx=2', $content);
    }

    public function testZoektFailureReturnsJson502ForEveryFormat(): void
    {
        $this->http->setResponseFactory(static fn (): MockResponse => new MockResponse('unavailable', ['http_code' => 503]));

        foreach (['', 'csv', 'json'] as $format) {
            $query = ['q' => 'function'];
            if ($format !== '') {
                $query['format'] = $format;
            }
            $this->client->request('GET', '/api/search', $query);
            $response = $this->client->getResponse();
            $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

            $this->assertSame(502, $response->getStatusCode());
            $this->assertFalse($data['ok']);
            $this->assertSame('unavailable', $data['error']);
        }
    }
}
