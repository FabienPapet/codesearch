<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Requêtes sauvegardées : page HTML, redirection 302, 404 et API JSON.
 *
 * Les requêtes testées proviennent de config/saved-searches.php (fichier
 * versionnable, livré avec une démo). On récupère d'abord la liste via
 * /api/saved pour rester robuste si le fichier est vidé par l'environnement.
 */
final class SavedSearchTest extends WebTestCase
{
    public function testSavedPageListsSearches(): void
    {
        $client = self::createClient();
        $client->request('GET', '/saved');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());

        $body = (string) $response->getContent();
        $this->assertStringContainsString('Requêtes sauvegardées', $body);

        // Chaque entrée de la config doit apparaître (ou état vide explicite).
        $searches = $this->fetchApiSearches($client);
        if ($searches !== []) {
            $this->assertStringContainsString($searches[0]['name'], $body);
            $this->assertStringContainsString($searches[0]['query'], $body);
        }
    }

    public function testSavedRunRedirectsToSearch(): void
    {
        $client = self::createClient();
        $searches = $this->fetchApiSearches($client);

        if ($searches === []) {
            $this->markTestSkipped('config/saved-searches.php vide dans cet environnement.');
        }

        $client->request('GET', '/saved/' . rawurlencode($searches[0]['name']));

        $response = $client->getResponse();
        $this->assertSame(302, $response->getStatusCode());

        $location = (string) $response->headers->get('Location');
        $this->assertStringContainsString('/search?q=', $location);
    }

    public function testSavedRunUnknownNameReturns404(): void
    {
        $client = self::createClient();
        $client->request('GET', '/saved/cette-requete-n-existe-pas');

        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testApiSavedReturnsJsonEnvelope(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/saved');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());

        $json = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($json);
        $this->assertTrue($json['ok']);
        $this->assertIsArray($json['searches']);

        foreach ($json['searches'] as $entry) {
            $this->assertIsArray($entry);
            $this->assertArrayHasKey('name', $entry);
            $this->assertArrayHasKey('query', $entry);
            $this->assertArrayHasKey('description', $entry);
        }
    }

    /** @return list<array{name: string, query: string, description: string}> */
    private function fetchApiSearches(KernelBrowser $client): array
    {
        $client->request('GET', '/api/saved');
        $json = json_decode((string) $client->getResponse()->getContent(), true);

        if (!is_array($json) || !is_array($json['searches'] ?? null)) {
            return [];
        }

        $out = [];
        foreach ($json['searches'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $out[] = [
                'name' => is_string($entry['name'] ?? null) ? $entry['name'] : '',
                'query' => is_string($entry['query'] ?? null) ? $entry['query'] : '',
                'description' => is_string($entry['description'] ?? null) ? $entry['description'] : '',
            ];
        }

        return $out;
    }
}
