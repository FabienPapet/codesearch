<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Test de fumée fonctionnel : les routes principales répondent en mode test
 * (APP_ENV=test, data isolé via le bloc when@test de services.yaml).
 *
 * Zoekt peut être up ou down selon l'environnement : les assertions tolèrent
 * les deux, mais jamais un crash 500 — le client HTTP doit tout absorber.
 */
final class SmokeTest extends WebTestCase
{
    public function testHomePageReturns200(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('CodeSearch', (string) $response->getContent());
    }

    public function testReposPageReturns200(): void
    {
        $client = self::createClient();
        $client->request('GET', '/repos');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
    }

    public function testHealthzReturns200WithJsonStructure(): void
    {
        $client = self::createClient();
        $client->request('GET', '/healthz');

        // L'app est vivante même si Zoekt est down (cf. HealthController).
        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());

        $json = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($json);
        $this->assertArrayHasKey('status', $json);
        $this->assertArrayHasKey('zoekt', $json);
        $this->assertArrayHasKey('time', $json);
        $this->assertSame('ok', $json['status']);
        $this->assertIsBool($json['zoekt']);
    }

    public function testApiSearchWithoutQReturns400(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/search');

        $response = $client->getResponse();
        $this->assertSame(400, $response->getStatusCode());

        $json = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($json);
        $this->assertFalse($json['ok']);
        $this->assertArrayHasKey('error', $json);
    }

    public function testApiSearchWithQReturnsJson(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/search', ['q' => 'test']);

        $response = $client->getResponse();
        $status = $response->getStatusCode();
        $json = json_decode((string) $response->getContent(), true);

        $this->assertIsArray($json);
        $this->assertArrayHasKey('ok', $json);
        $this->assertArrayHasKey('error', $json);
        $this->assertArrayHasKey('q', $json);
        $this->assertSame('test', $json['q']);

        if ($status === 200) {
            // Zoekt en ligne : la recherche a abouti.
            $this->assertTrue($json['ok']);
            $this->assertNull($json['error']);
        } else {
            // Zoekt injoignable : 502 propre (Bad Gateway), jamais un 500.
            $this->assertSame(502, $status);
            $this->assertFalse($json['ok']);
            $this->assertIsString($json['error']);
            $this->assertNotSame('', $json['error']);
            $this->assertNull($json['data']);
        }
    }

    public function testApiReposReturnsJson(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/repos');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());

        $json = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($json);
        $this->assertTrue($json['ok']);
        $this->assertIsArray($json['repos']);
    }
}
