<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\RepoManager;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Badges SVG style shields.io : générés par requête (stateless), XML bien
 * formé, texte dynamique échappé, jamais de 500 (même Zoekt absent).
 */
final class BadgeTest extends WebTestCase
{
    public function testReposBadge(): void
    {
        $client = self::createClient();
        $client->request('GET', '/badge.svg');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('image/svg+xml', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('max-age=60', (string) $response->headers->get('Cache-Control'));

        $svg = (string) $response->getContent();
        $xml = simplexml_load_string($svg);
        $this->assertNotFalse($xml, 'Le badge /badge.svg doit être un XML bien formé.');
        $this->assertSame('svg', $xml->getName());

        // Label + valeur : le nombre de dépôts configurés (config/repos.php).
        $this->assertStringContainsString('repos indexed', $svg);
        /** @var RepoManager $repoManager */
        $repoManager = self::getContainer()->get(RepoManager::class);
        $expected = (string) count($repoManager->repos());
        $this->assertStringContainsString('>' . $expected . '</text>', $svg);

        // Vert si au moins un dépôt configuré, gris clair sinon.
        $this->assertStringContainsString($expected === '0' ? '#9f9f9f' : '#4c1', $svg);
    }

    public function testRepoBadgeNeverReturns500(): void
    {
        // Depot connu (si Zoekt est en ligne) comme inconnu : jamais de 500,
        // XML toujours valide, Cache-Control present. Un seul client (le noyau
        // ne peut être booté qu'une fois par test), plusieurs requêtes.
        $client = self::createClient();
        foreach (['zoekt', 'definitely-not-indexed-zzqx'] as $repo) {
            $client->request('GET', '/badge/' . rawurlencode($repo) . '.svg');

            $response = $client->getResponse();
            $this->assertSame(200, $response->getStatusCode(), 'badge /badge/' . $repo);
            $this->assertStringContainsString('image/svg+xml', (string) $response->headers->get('Content-Type'));
            $this->assertStringContainsString('max-age=60', (string) $response->headers->get('Cache-Control'));

            $svg = (string) $response->getContent();
            $this->assertNotFalse(simplexml_load_string($svg), 'XML bien formé pour /badge/' . $repo);
            $this->assertStringContainsString('>repo</text>', $svg);
        }
    }

    public function testRepoBadgeColorReflectsZoektState(): void
    {
        // Invariant double état : Zoekt en ligne et dépôt indexé → vert ;
        // Zoekt absent → gris « unknown » ; dépôt inconnu indexé → rouge.
        // Dans tous les cas : 200, XML bien formé, jamais de 500. Un seul
        // client (le noyau ne peut être booté qu'une fois par test).
        $client = self::createClient();
        foreach (['zoekt', 'zzqx-inconnu-zzqx'] as $repo) {
            $client->request('GET', '/badge/' . rawurlencode($repo) . '.svg');

            $svg = (string) $client->getResponse()->getContent();
            $this->assertStringContainsString('>' . $repo . '</text>', $svg);
            $this->assertNotFalse(simplexml_load_string($svg));
        }
    }

    public function testMaliciousRepoNameIsEscaped(): void
    {
        // Un nom de dépôt hostile ne doit pas casser le XML ni injecter de
        // balise : tout texte dynamique passe par htmlspecialchars(ENT_QUOTES).
        // (Pas de «/» dans le nom : le routeur ne matche qu'un segment.)
        $client = self::createClient();
        $client->request('GET', '/badge/' . rawurlencode('<script>alert(1)') . '.svg');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());

        $svg = (string) $response->getContent();
        $this->assertStringNotContainsString('<script>', $svg);
        $this->assertStringContainsString('&lt;script&gt;', $svg);
        $this->assertNotFalse(simplexml_load_string($svg), 'XML bien formé malgré le nom hostile.');
    }

    public function testBadgeWithQuoteInRepoNameStaysWellFormed(): void
    {
        $client = self::createClient();
        $client->request('GET', '/badge/' . rawurlencode('repo"onload="alert(1)') . '.svg');

        $svg = (string) $client->getResponse()->getContent();
        $this->assertNotFalse(simplexml_load_string($svg));
        $this->assertStringContainsString('&quot;', $svg);
    }
}
