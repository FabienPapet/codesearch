<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Widget embed : page autonome + endpoint de résultats iframe-friendly.
 *
 * Zoekt peut être absent en environnement de test : /widget/search doit alors
 * dégrader proprement (message, jamais un 500) — cf. SmokeTest.
 */
final class WidgetTest extends WebTestCase
{
    public function testWidgetPageReturns200WithSearchForm(): void
    {
        $client = self::createClient();
        $client->request('GET', '/widget');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));

        $body = (string) $response->getContent();
        $this->assertStringContainsString('<form', $body);
        $this->assertStringContainsString('name="q"', $body);
        // Snippet d'intégration iframe copiable (échappé dans un <textarea>).
        $this->assertStringContainsString('&lt;iframe src=', $body);
        $this->assertStringContainsString('/widget/search?q=', $body);
    }

    public function testWidgetPagePrefillsQuery(): void
    {
        $client = self::createClient();
        $client->request('GET', '/widget', ['q' => 'regex:func']);

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('value="regex:func"', (string) $client->getResponse()->getContent());
    }

    public function testWidgetSearchReturnsResultsOrGracefulDegradation(): void
    {
        $client = self::createClient();
        $client->request('GET', '/widget/search', ['q' => 'TODO']);

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));

        $body = (string) $response->getContent();
        // Soit des résultats, soit un message de dégradation propre — jamais un crash.
        $this->assertStringContainsString('TODO', $body);
    }

    public function testWidgetSearchWithoutQueryShowsHint(): void
    {
        $client = self::createClient();
        $client->request('GET', '/widget/search');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('?q=', (string) $client->getResponse()->getContent());
    }

    public function testOtherRoutesDoNotSendFrameOptionsHeader(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertNull($client->getResponse()->headers->get('X-Frame-Options'));
    }
}
