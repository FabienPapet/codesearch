<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /opensearch.xml : descripteur OpenSearch 1.1 valide, template
 * d'URL pointant vers /search?q= (host de la requête, donc portable).
 */
final class OpenSearchTest extends WebTestCase
{
    public function testDescriptionReturnsValidOpenSearchXml(): void
    {
        $client = self::createClient();
        $client->request('GET', '/opensearch.xml');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/opensearchdescription+xml', (string) $response->headers->get('Content-Type'));

        $xml = simplexml_load_string((string) $response->getContent());
        $this->assertNotFalse($xml, 'Le descripteur doit être un XML valide');
        $this->assertSame('CodeSearch', (string) $xml->ShortName);
        $this->assertNotSame('', (string) $xml->Description);

        $namespaces = $xml->getNamespaces(true);
        $this->assertArrayHasKey('', $namespaces);
        $this->assertSame('http://a9.com/-/spec/opensearch/1.1/', $namespaces['']);
    }

    public function testUrlTemplatePointsToSearchEndpoint(): void
    {
        $client = self::createClient();
        $client->request('GET', '/opensearch.xml');

        $xml = simplexml_load_string((string) $client->getResponse()->getContent());
        $this->assertNotFalse($xml);

        $url = $xml->Url;
        $this->assertCount(1, $url);
        $this->assertSame('text/html', (string) $url->attributes()->type);
        $this->assertSame('get', (string) $url->attributes()->method);
        $template = (string) $url->attributes()->template;
        $this->assertStringContainsString('/search?q={searchTerms}', $template);
        // Host de la requête (DEFAULT_URI=http://localhost en test).
        $this->assertStringContainsString('localhost', $template);
    }
}
