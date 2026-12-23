<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Comportement réel de FileController :
 * - GET /file sans repo/path -> 404 (page d'erreur rendue par le contrôleur) ;
 * - GET /file/raw sans repo/path -> 400 (texte brut) ;
 * - GET /file?repo=inexistant&path=x -> 404 (Zoekt répond 418 sur /print pour
 *   un fichier inconnu, le contrôleur retombe sur le clone disque puis 404).
 */
final class FileControllerTest extends WebTestCase
{
    public function testFileWithoutParamsReturns404(): void
    {
        $client = self::createClient();
        $client->request('GET', '/file');

        $response = $client->getResponse();
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString(
            'Paramètres repo et path requis.',
            (string) $response->getContent()
        );
    }

    public function testFileWithEmptyRepoOnlyReturns404(): void
    {
        $client = self::createClient();
        $client->request('GET', '/file', ['repo' => '']);

        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testFileRawWithoutParamsReturns400(): void
    {
        $client = self::createClient();
        $client->request('GET', '/file/raw');

        $response = $client->getResponse();
        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('Paramètres repo et path requis.', (string) $response->getContent());
    }

    public function testFileUnknownRepoReturns404(): void
    {
        $client = self::createClient();
        $client->request('GET', '/file', ['repo' => 'depot-inexistant-xyz', 'path' => 'a.txt']);

        // Zoekt (s'il tourne) répond 418 sur /print pour un fichier inconnu,
        // le contrôleur retombe sur le clone disque (absent) puis 404.
        // Zoekt down : exception attrapée par ZoektClient -> même 404.
        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testFileRawUnknownRepoReturns404(): void
    {
        $client = self::createClient();
        $client->request('GET', '/file/raw', ['repo' => 'depot-inexistant-xyz', 'path' => 'a.txt']);

        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }
}
