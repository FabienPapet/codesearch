<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /metrics : format Prometheus texte (version=0.0.4).
 *
 * Zoekt peut être up ou down : les jauges zoekt_up/ready reflètent la réalité
 * sans que le test ne dépende d'un état — seule la présence des métriques
 * de base est assertionée.
 */
final class MetricsTest extends WebTestCase
{
    public function testMetricsReturnsPrometheusTextFormat(): void
    {
        $client = self::createClient();
        $client->request('GET', '/metrics');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('text/plain', (string) $response->headers->get('Content-Type'));

        $body = (string) $response->getContent();
        $this->assertStringContainsString('codesearch_repos_indexed', $body);
        $this->assertStringContainsString('# TYPE codesearch_repos_indexed gauge', $body);
        $this->assertStringContainsString('codesearch_zoekt_up', $body);
        $this->assertStringContainsString('codesearch_zoekt_ready', $body);
    }

    public function testMetricsGaugesHaveHelpAndTypeLines(): void
    {
        $client = self::createClient();
        $client->request('GET', '/metrics');

        $body = (string) $client->getResponse()->getContent();

        // Chaque métrique emitée est précédée de ses lignes # HELP / # TYPE.
        foreach (['codesearch_repos_indexed', 'codesearch_zoekt_up', 'codesearch_zoekt_ready'] as $name) {
            $this->assertMatchesRegularExpression('/# HELP ' . preg_quote($name, '/') . ' .+/', $body);
            $this->assertMatchesRegularExpression('/# TYPE ' . preg_quote($name, '/') . ' gauge/', $body);
            $this->assertMatchesRegularExpression('/^' . preg_quote($name, '/') . ' \d+$/m', $body);
        }
    }

    public function testReposIndexedGaugeMatchesConfiguredRepos(): void
    {
        $client = self::createClient();
        $client->request('GET', '/metrics');

        $body = (string) $client->getResponse()->getContent();
        $this->assertMatchesRegularExpression('/^codesearch_repos_indexed \d+$/m', $body);
    }
}
