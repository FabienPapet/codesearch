<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\SavedSearchManager;
use PHPUnit\Framework\TestCase;

/**
 * Tests unitaires de SavedSearchManager : lecture du fichier de config,
 * find() par nom, fichier absent → liste vide, fusion avec le fichier local.
 */
final class SavedSearchManagerTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $this->rrmdir($this->tmpDir);
            $this->tmpDir = null;
        }
        parent::tearDown();
    }

    public function testAllParsesConfigFile(): void
    {
        $manager = new SavedSearchManager($this->projectWithConfig([
            ['name' => 'todo-fixme', 'query' => 'TODO|FIXME', 'description' => 'Dette technique'],
            ['name' => 'lang-go', 'query' => 'lang:Go', 'description' => ''],
        ]));

        $all = $manager->all();
        $this->assertCount(2, $all);
        $this->assertSame('todo-fixme', $all[0]['name']);
        $this->assertSame('TODO|FIXME', $all[0]['query']);
        $this->assertSame('Dette technique', $all[0]['description']);
        $this->assertSame('lang-go', $all[1]['name']);
        $this->assertSame('', $all[1]['description']);
    }

    public function testFindByNameIsCaseInsensitive(): void
    {
        $manager = new SavedSearchManager($this->projectWithConfig([
            ['name' => 'go-funcs', 'query' => 'lang:Go', 'description' => 'x'],
        ]));

        $this->assertSame('go-funcs', $manager->find('go-funcs')['name'] ?? null);
        $this->assertSame('go-funcs', $manager->find('GO-FUNCS')['name'] ?? null);
        $this->assertNull($manager->find('inconnu'));
    }

    public function testMissingFileYieldsEmptyList(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/cs-saved-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/config', 0o755, true);

        $manager = new SavedSearchManager($this->tmpDir);
        $this->assertSame([], $manager->all());
        $this->assertNull($manager->find('anything'));
    }

    public function testLocalFileIsMergedAfterSource(): void
    {
        $manager = new SavedSearchManager($this->projectWithConfig(
            [['name' => 'from-source', 'query' => 'q1', 'description' => '']],
            [['name' => 'from-local', 'query' => 'q2', 'description' => '']]
        ));

        $all = $manager->all();
        $this->assertCount(2, $all);
        $this->assertSame('from-source', $all[0]['name']);
        $this->assertSame('from-local', $all[1]['name']);
        $this->assertSame('from-local', $manager->find('from-local')['name'] ?? null);
    }

    public function testInvalidEntriesAreSkipped(): void
    {
        $manager = new SavedSearchManager($this->projectWithConfig([
            ['name' => '', 'query' => 'q', 'description' => ''],       // sans name
            ['name' => 'pas-de-query', 'description' => ''],            // sans query
            'chaîne-orfèvre',                                            // pas un tableau
            ['name' => 'valide', 'query' => 'q', 'description' => ''],
        ]));

        $all = $manager->all();
        $this->assertCount(1, $all);
        $this->assertSame('valide', $all[0]['name']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Crée un projet temporaire avec config/saved-searches.php (et
     * optionnellement config/saved-searches.local.php) et retourne son chemin.
     *
     * @param list<array<string, string>|string> $source
     * @param list<array<string, string>|string>|null $local
     */
    private function projectWithConfig(array $source, ?array $local = null): string
    {
        $this->tmpDir = sys_get_temp_dir() . '/cs-saved-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/config', 0o755, true);
        file_put_contents($this->tmpDir . '/config/saved-searches.php', $this->asPhpFile($source));
        if ($local !== null) {
            file_put_contents($this->tmpDir . '/config/saved-searches.local.php', $this->asPhpFile($local));
        }

        return $this->tmpDir;
    }

    /** @param list<array<string, string>|string> $entries */
    private function asPhpFile(array $entries): string
    {
        return "<?php\n\nreturn " . var_export($entries, true) . ";\n";
    }

    private function rrmdir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
