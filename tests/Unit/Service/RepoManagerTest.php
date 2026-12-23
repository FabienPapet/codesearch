<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\RepoManager;
use PHPUnit\Framework\TestCase;

/**
 * Tests unitaires de RepoManager : helpers statiques (slugForUrl,
 * providerForUrl, authUrl) et persistance locale (addLocalRepo /
 * removeLocalRepo) via un fichier temporaire injecté (3e argument
 * constructeur), sans kernel Symfony.
 */
final class RepoManagerTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            RepoManager::rrmdir($this->tmpDir);
            $this->tmpDir = null;
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------- slugForUrl

    public function testSlugForUrlHttps(): void
    {
        $this->assertSame('github.com_symfony_symfony', RepoManager::slugForUrl('https://github.com/symfony/symfony'));
    }

    public function testSlugForUrlHttp(): void
    {
        $this->assertSame('gitlab.com_gitlab-org_gitlab', RepoManager::slugForUrl('http://gitlab.com/gitlab-org/gitlab'));
    }

    public function testSlugForUrlSshGitAt(): void
    {
        // Format scp-like : git@hote:owner/repo.git
        $this->assertSame('github.com_owner_repo', RepoManager::slugForUrl('git@github.com:owner/repo.git'));
        // Format ssh:// complet
        $this->assertSame('github.com_owner_repo', RepoManager::slugForUrl('ssh://git@github.com/owner/repo.git'));
    }

    public function testSlugForUrlStripsGitSuffix(): void
    {
        $this->assertSame('github.com_owner_repo', RepoManager::slugForUrl('https://github.com/owner/repo.git'));
        // Le suffixe .git en milieu d'URL ne doit pas être retiré (ancre $)
        $this->assertSame('github.com_owner_repo.git_owner', RepoManager::slugForUrl('https://github.com/owner/repo.git/owner'));
    }

    public function testSlugForUrlCollapsesMultipleSlashes(): void
    {
        $this->assertSame('github.com_owner_repo', RepoManager::slugForUrl('https://github.com//owner///repo'));
        $this->assertSame('github.com_owner_repo', RepoManager::slugForUrl('git://github.com///owner//repo///'));
    }

    public function testSlugForUrlLowercasesAndTrimsSeparators(): void
    {
        $this->assertSame('github.com_owner_repo', RepoManager::slugForUrl('HTTPS://GitHub.com/Owner/Repo'));
        // Slashes en trop en début/fin : trim des _ de bord
        $this->assertSame('github.com_owner_repo', RepoManager::slugForUrl('https:///github.com/owner/repo/'));
    }

    // ---------------------------------------------------------------- providerForUrl

    public function testProviderForUrl(): void
    {
        $this->assertSame('github', RepoManager::providerForUrl('https://github.com/symfony/symfony'));
        $this->assertSame('github', RepoManager::providerForUrl('git@github.com:owner/repo.git'));
        $this->assertSame('gitlab', RepoManager::providerForUrl('https://gitlab.com/gitlab-org/gitlab'));
        $this->assertSame('gitlab', RepoManager::providerForUrl('ssh://git@gitlab.com/owner/repo.git'));
        $this->assertSame('generic', RepoManager::providerForUrl('https://git.example.com/team/project'));
        $this->assertSame('generic', RepoManager::providerForUrl('file:///Users/x/demo'));
        $this->assertSame('generic', RepoManager::providerForUrl(''));
    }

    // ---------------------------------------------------------------- authUrl

    public function testAuthUrlGithubUsesAccessToken(): void
    {
        $this->assertSame(
            'https://x-access-token:secret@github.com/owner/repo',
            RepoManager::authUrl('https://github.com/owner/repo', 'secret')
        );
    }

    public function testAuthUrlGitlabUsesOauth2(): void
    {
        $this->assertSame(
            'https://oauth2:secret@gitlab.com/owner/repo',
            RepoManager::authUrl('https://gitlab.com/owner/repo', 'secret')
        );
    }

    public function testAuthUrlEmptyTokenLeavesUrlUnchanged(): void
    {
        $this->assertSame(
            'https://github.com/owner/repo',
            RepoManager::authUrl('https://github.com/owner/repo', '')
        );
    }

    public function testAuthUrlNonHttpsLeavesUrlUnchanged(): void
    {
        $this->assertSame(
            'ssh://git@github.com/owner/repo.git',
            RepoManager::authUrl('ssh://git@github.com/owner/repo.git', 'secret')
        );
        $this->assertSame(
            'git@github.com:owner/repo.git',
            RepoManager::authUrl('git@github.com:owner/repo.git', 'secret')
        );
        $this->assertSame(
            'file:///Users/x/demo',
            RepoManager::authUrl('file:///Users/x/demo', 'secret')
        );
    }

    // ---------------------------------------------------------------- addLocalRepo / removeLocalRepo

    public function testAddLocalRepoWritesLocalFile(): void
    {
        $manager = $this->makeManager();
        $this->assertSame([], $manager->repos(), 'Aucun dépôt local au départ.');

        $manager->addLocalRepo(['url' => 'https://github.com/symfony/symfony']);

        $file = $this->localFilePath();
        $this->assertFileExists($file);

        $raw = require $file;
        $this->assertIsArray($raw);
        $this->assertCount(1, $raw);
        $this->assertSame('https://github.com/symfony/symfony', $raw['github.com_symfony_symfony']['url']);
        $this->assertSame('github.com_symfony_symfony', $raw['github.com_symfony_symfony']['name']);

        // Le cache interne est invalidé : repos() reflète l'ajout.
        // (provider est un dérivé recalculé au chargement, pas persisté.)
        $repos = $manager->repos();
        $this->assertArrayHasKey('github.com_symfony_symfony', $repos);
        $this->assertSame('github', $repos['github.com_symfony_symfony']['provider']);
    }

    public function testAddLocalRepoUsesExplicitNameAsSlug(): void
    {
        $manager = $this->makeManager();
        $manager->addLocalRepo(['url' => 'https://github.com/owner/repo', 'name' => 'MonAlias']);

        $raw = require $this->localFilePath();
        $this->assertArrayHasKey('monalias', $raw, 'Le name fourni devient le slug (minuscules).');
    }

    public function testAddLocalRepoIsIdempotentOnSameSlug(): void
    {
        $manager = $this->makeManager();
        $manager->addLocalRepo(['url' => 'https://github.com/owner/repo']);
        $manager->addLocalRepo(['url' => 'https://github.com/owner/repo']); // même URL → même slug

        $raw = require $this->localFilePath();
        $this->assertCount(1, $raw, 'Un seul entrée : le second ajout écrase la première (même slug).');
        $this->assertSame('https://github.com/owner/repo', $raw['github.com_owner_repo']['url']);
    }

    public function testRemoveLocalRepo(): void
    {
        $manager = $this->makeManager();
        $manager->addLocalRepo(['url' => 'https://github.com/owner/repo']);
        $this->assertFileExists($this->localFilePath());

        $this->assertTrue($manager->removeLocalRepo('github.com_owner_repo'));
        $this->assertSame([], $manager->repos());
        $this->assertSame([], require $this->localFilePath());
    }

    public function testRemoveLocalRepoUnknownSlugReturnsFalse(): void
    {
        $manager = $this->makeManager();
        $manager->addLocalRepo(['url' => 'https://github.com/owner/repo']);

        $this->assertFalse($manager->removeLocalRepo('inconnu'));
        // Le fichier local est intact.
        $this->assertArrayHasKey('github.com_owner_repo', require $this->localFilePath());
    }

    public function testRemoveLocalRepoWithoutFileReturnsFalse(): void
    {
        $manager = $this->makeManager();
        $this->assertFalse($manager->removeLocalRepo('github.com_owner_repo'));
        $this->assertFileDoesNotExist($this->localFilePath());
    }

    // ---------------------------------------------------------------- interne

    /** Construit un RepoManager isolé : projectDir/dataDir temporaires, fichier local injecté. */
    private function makeManager(): RepoManager
    {
        $this->tmpDir = sys_get_temp_dir() . '/repos-manager-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/config', 0o755, true);
        mkdir($this->tmpDir . '/data', 0o755, true);

        return new RepoManager(
            $this->tmpDir . '/data',
            $this->tmpDir,
            $this->localFilePath(),
        );
    }

    private function localFilePath(): string
    {
        return $this->tmpDir . '/config/repos.local-test.php';
    }
}
