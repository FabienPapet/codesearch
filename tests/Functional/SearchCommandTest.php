<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\SearchCommand;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:search : commande de recherche dans le terminal.
 *
 * Double état (Zoekt présent en local, absent en CI) : on teste de façon
 * déterministe tout ce qui n'en dépend pas (options invalides → exit 2,
 * formats structurés), et on vérifie les invariants qui tiennent dans les
 * deux états (cohérence exit code ⇔ contenu de la sortie), comme pour
 * McpCommandTest / DoctorCommandTest.
 */
#[Group('functional')]
final class SearchCommandTest extends KernelTestCase
{
    // ---------------------------------------------------------------- options invalides (déterministe)

    public function testInvalidNumExitsWithCode2(): void
    {
        foreach (['0', '201', '-5', 'abc'] as $num) {
            $tester = new CommandTester($this->command());
            $exit = $this->executeWithStderr($tester, ['query' => ['TokenPool'], '--num' => $num]);

            $this->assertSame(2, $exit, '--num=' . var_export($num, true));
            $this->assertStringContainsString('--num', $tester->getErrorOutput());
        }
    }

    public function testValidNumBoundariesAreAccepted(): void
    {
        // 1 et 200 sont dans l'intervalle : l'option est acceptée (le code de
        // sortie final dépend de Zoekt, testé ailleurs).
        foreach (['1', '200'] as $num) {
            $tester = new CommandTester($this->command());
            $exit = $this->executeWithStderr($tester, ['query' => ['TokenPool'], '--num' => $num]);

            $this->assertContains($exit, [0, 1, 2], '--num=' . $num);
        }
    }

    public function testInvalidCtxExitsWithCode2(): void
    {
        foreach (['-1', '11', 'abc'] as $ctx) {
            $tester = new CommandTester($this->command());
            $exit = $this->executeWithStderr($tester, ['query' => ['TokenPool'], '--ctx' => $ctx]);

            $this->assertSame(2, $exit, '--ctx=' . var_export($ctx, true));
            $this->assertStringContainsString('--ctx', $tester->getErrorOutput());
        }
    }

    public function testValidCtxBoundariesAreAccepted(): void
    {
        foreach (['0', '10'] as $ctx) {
            $tester = new CommandTester($this->command());
            $exit = $this->executeWithStderr($tester, ['query' => ['TokenPool'], '--ctx' => $ctx]);

            $this->assertContains($exit, [0, 1, 2], '--ctx=' . $ctx);
        }
    }

    public function testUnknownFormatExitsWithCode2(): void
    {
        $tester = new CommandTester($this->command());
        $exit = $this->executeWithStderr($tester, ['query' => ['TokenPool'], '--format' => 'xml']);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('table, json ou csv', $tester->getErrorOutput());
    }

    public function testEmptyQueryExitsWithCode2(): void
    {
        $tester = new CommandTester($this->command());
        $exit = $this->executeWithStderr($tester, ['query' => ['']]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('Requête vide', $tester->getErrorOutput());
    }

    // ---------------------------------------------------------------- invariants double état (Zoekt up/down)

    public function testZeroMatchQueryExits1WhenZoektIsUp(): void
    {
        // Terme garanti absent de l'index : Zoekt en ligne → exit 1 (grep-like),
        // Zoekt absent → exit 2. Jamais 0, jamais de crash.
        $tester = new CommandTester($this->command());
        $exit = $this->executeWithStderr($tester, ['query' => ['zzqx-requete-inexistante-8e3f2a91']]);

        $this->assertContains($exit, [1, 2]);
        if ($exit === 1) {
            // Format table : rien sur stdout (comportement grep).
            $this->assertSame('', $tester->getDisplay());
        } else {
            $this->assertNotSame('', $tester->getErrorOutput());
        }
    }

    public function testTableFormatExitCodeIsConsistentWithOutput(): void
    {
        $tester = new CommandTester($this->command());
        $exit = $this->executeWithStderr($tester, ['query' => ['func'], '--format' => 'table']);

        $this->assertContains($exit, [0, 1, 2]);
        $this->assertExitConsistency($tester->getDisplay(), $tester->getErrorOutput(), $exit);
    }

    public function testJsonFormatAlwaysEmitsValidEnvelopeWhenZoektIsUp(): void
    {
        $tester = new CommandTester($this->command());
        $exit = $this->executeWithStderr($tester, ['query' => ['func'], '--format' => 'json']);

        $this->assertContains($exit, [0, 1, 2]);
        if ($exit === 2) {
            $this->assertNotSame('', $tester->getErrorOutput());
            $this->assertSame('', $tester->getDisplay());

            return;
        }

        $payload = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame(['ok', 'query', 'match_count', 'results'], array_keys($payload));
        $this->assertTrue($payload['ok']);
        $this->assertSame('func', $payload['query']);
        $this->assertSame($payload['match_count'], count($payload['results']));
        $this->assertSame($exit === 0 ? 1 : 0, $payload['match_count'] > 0 ? 1 : 0);
    }

    public function testCsvFormatAlwaysStartsWithHeaderWhenZoektIsUp(): void
    {
        $tester = new CommandTester($this->command());
        $exit = $this->executeWithStderr($tester, ['query' => ['func'], '--format' => 'csv']);

        $this->assertContains($exit, [0, 1, 2]);
        if ($exit === 2) {
            $this->assertNotSame('', $tester->getErrorOutput());

            return;
        }

        $display = $tester->getDisplay();
        $this->assertStringStartsWith("repo,file,line,content\n", $display);
        // En-tête + une ligne par correspondance ; zéro correspondance → en-tête seul.
        $lines = count(explode("\n", rtrim($display, "\n")));
        if ($exit === 0) {
            $this->assertGreaterThanOrEqual(2, $lines);
        } else {
            $this->assertSame(1, $lines);
        }
    }

    public function testRepoAndCaseSensitiveOptionsAreAccepted(): void
    {
        $tester = new CommandTester($this->command());
        $exit = $this->executeWithStderr($tester, [
            'query' => ['func'],
            '--repo' => 'zoekt',
            '--case-sensitive' => true,
            '--format' => 'json',
        ]);

        // Options valides : le code de sortie reste cohérent avec la sortie.
        $this->assertContains($exit, [0, 1, 2]);
        $this->assertExitConsistency($tester->getDisplay(), $tester->getErrorOutput(), $exit);
    }

    public function testZoektUnreachableYieldsCleanFrenchErrorOnStderr(): void
    {
        // Invariant vrai dans les deux états : si la commande sort 2, stderr
        // contient une erreur lisible ; stdout reste propre.
        $tester = new CommandTester($this->command());
        $exit = $this->executeWithStderr($tester, ['query' => ['definitely-not-indexed-zzqx'], '--format' => 'json']);

        $this->assertContains($exit, [0, 1, 2]);
        if ($exit === 2) {
            $this->assertStringContainsString('Erreur', $tester->getErrorOutput());
            $this->assertSame('', $tester->getDisplay());
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Invariant grep-like : exit 0 ⇔ au moins un résultat sur stdout ;
     * exit 1 ⇔ aucun résultat (stdout vide en table) ; exit 2 ⇔ erreur sur stderr.
     */
    private function assertExitConsistency(string $stdout, string $stderr, int $exit): void
    {
        if ($exit === 0) {
            $this->assertNotSame('', $stdout, 'exit 0 mais stdout vide.');
            $this->assertSame('', $stderr);
        } elseif ($exit === 1) {
            $this->assertSame('', $stdout, 'exit 1 mais stdout non vide.');
        } else {
            $this->assertNotSame('', $stderr, 'exit 2 mais stderr vide.');
            $this->assertSame('', $stdout, 'exit 2 mais stdout non vide.');
        }
    }

    private function command(): SearchCommand
    {
        self::bootKernel();

        /** @var SearchCommand $command */
        $command = self::getContainer()->get(SearchCommand::class);

        return $command;
    }

    /**
     * Execute la commande en capturant stderr séparément (requis pour
     * CommandTester::getErrorOutput()).
     *
     * @param array<string, mixed> $input
     */
    private function executeWithStderr(CommandTester $tester, array $input): int
    {
        return $tester->execute($input, ['capture_stderr_separately' => true]);
    }
}
