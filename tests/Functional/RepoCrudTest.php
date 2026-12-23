<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * CRUD des dépôts via l'interface web : POST /repos/add écrit le fichier
 * local isolé var/repos.local-test.php (bloc when@test), POST /repos/remove
 * retire l'entrée. Le fichier est nettoyé après chaque test.
 *
 * NB : la suppression fonctionne après correction de RepoManager::writeLocalFile
 * (voir tests/README-notes.md) — avant, le fichier était écrit sous forme de
 * liste (clés numériques) alors que removeLocalRepo cherche une clé "slug".
 */
final class RepoCrudTest extends WebTestCase
{
    private const SLUG = 'github.com_symfony_symfony';
    private const URL = 'https://github.com/symfony/symfony';

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->cleanLocalFile();
    }

    public function testAddRepoWritesLocalFile(): void
    {
        $this->cleanLocalFile();
        $client = self::createClient();

        $client->request('POST', '/repos/add', ['url' => self::URL]);

        $response = $client->getResponse();
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('/repos', (string) $response->headers->get('Location'));
        $this->assertStringContainsString('notice=ajoute', (string) $response->headers->get('Location'));
        $this->assertFileExists($this->localFilePath());

        $raw = require $this->localFilePath();
        $this->assertIsArray($raw);
        $this->assertArrayHasKey(self::SLUG, $raw);
        $this->assertSame(self::URL, $raw[self::SLUG]['url']);
        $this->assertSame(self::SLUG, $raw[self::SLUG]['name']);
        // NB : le provider n'est pas persisté dans le fichier (recalculé à la
        // lecture par RepoManager::repos()), il est couvert par les tests unitaires.
    }

    public function testAddedRepoIsListedOnReposPage(): void
    {
        $this->cleanLocalFile();
        $client = self::createClient();

        $client->request('POST', '/repos/add', ['url' => self::URL]);
        $client->request('GET', '/repos');

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(self::SLUG, (string) $response->getContent());
    }

    public function testRemoveRepoDeletesEntry(): void
    {
        $this->cleanLocalFile();
        $client = self::createClient();

        $client->request('POST', '/repos/add', ['url' => self::URL]);
        $client->request('POST', '/repos/remove', ['slug' => self::SLUG]);

        $response = $client->getResponse();
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('notice=supprime', (string) $response->headers->get('Location'));

        // Le fichier local existe toujours mais ne contient plus l'entrée.
        $this->assertFileExists($this->localFilePath());
        $raw = require $this->localFilePath();
        $this->assertSame([], $raw);
    }

    public function testRemoveUnknownRepoRedirectsWithErrorNotice(): void
    {
        $this->cleanLocalFile();
        $client = self::createClient();

        $client->request('POST', '/repos/remove', ['slug' => 'ce-depot-n-existe-pas']);

        $response = $client->getResponse();
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('error%3Asuppression-impossible', (string) $response->headers->get('Location'));
        $this->assertFileDoesNotExist($this->localFilePath());
    }

    public function testAddInvalidUrlRedirectsWithErrorNotice(): void
    {
        $this->cleanLocalFile();
        $client = self::createClient();

        $client->request('POST', '/repos/add', ['url' => 'pas-une-url']);

        $response = $client->getResponse();
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('error%3Aurl-invalide', (string) $response->headers->get('Location'));
        $this->assertFileDoesNotExist($this->localFilePath());
    }

    private function localFilePath(): string
    {
        return \dirname(__DIR__, 2) . '/var/repos.local-test.php';
    }

    private function cleanLocalFile(): void
    {
        $file = $this->localFilePath();
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
