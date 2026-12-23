<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\DoctorCommand;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:doctor : diagnostic local (--skip-network) — b/a/e uniquement.
 *
 * Le mode complet (tokens d'API, git ls-remote) touche le réseau : on ne
 * teste ici que le mode hors-ligne. Le code de sortie dépend de
 * l'environnement (binaires Zoekt installés ? sidecar joignable ?) : on
 * vérifie l'invariant « exit 0 ⇔ aucune ligne ✗ dans la sortie », vrai
 * partout (poste de démo comme CI).
 */
final class DoctorCommandTest extends KernelTestCase
{
    public function testSkipNetworkRunsLocalDiagnostics(): void
    {
        $tester = new CommandTester($this->command());

        $exit = $tester->execute(['--skip-network' => true]);

        $output = $tester->getDisplay();
        $this->assertStringContainsString('Binaires Zoekt', $output);
        $this->assertStringContainsString('zoekt-webserver', $output);
        $this->assertStringContainsString('zoekt-git-index', $output);
        $this->assertStringContainsString('Sidecar Zoekt', $output);
        $this->assertStringContainsString('healthz', $output);
        $this->assertStringContainsString('Writabilité de data/', $output);
        $this->assertStringContainsString('--skip-network', $output);

        $this->assertSameExitConsistency($output, $exit);
    }

    public function testTimeoutOptionIsAccepted(): void
    {
        $tester = new CommandTester($this->command());

        $exit = $tester->execute(['--skip-network' => true, '--timeout' => 5]);

        $this->assertStringContainsString('Binaires Zoekt', $tester->getDisplay());
        $this->assertSameExitConsistency($tester->getDisplay(), $exit);
    }

    /**
     * Invariant : app:doctor sort 0 si et seulement si aucune vérification
     * n'a échoué (pas de marqueur ✗ dans la sortie).
     */
    private function assertSameExitConsistency(string $output, int $exit): void
    {
        $hasFailure = str_contains($output, '✗');
        $this->assertSame($hasFailure ? 1 : 0, $exit, 'Sortie : ' . $output);
    }

    private function command(): DoctorCommand
    {
        self::bootKernel();

        /** @var DoctorCommand $command */
        $command = self::getContainer()->get(DoctorCommand::class);

        return $command;
    }
}
