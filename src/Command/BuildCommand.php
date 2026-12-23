<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Indexer;
use App\Service\RepoManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:build',
    description: "Construit l'index Zoekt à partir de config/repos.php (clone shallow + zoekt-git-index incrémental).",
)]
final class BuildCommand extends Command
{
    public function __construct(
        private readonly Indexer $indexer,
        private readonly RepoManager $repoManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('repo', null, InputOption::VALUE_REQUIRED, "N'indexer qu'un dépôt (slug)")
            ->addOption('fresh', null, InputOption::VALUE_NONE, 'Effacer data/ avant de reconstruire (build à zéro, sans cache)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $repoOption = $input->getOption('repo');
        $only = is_string($repoOption) && $repoOption !== '' ? strtolower($repoOption) : null;

        if ($input->getOption('fresh')) {
            $io->warning('Mode --fresh : effacement de ' . $this->repoManager->dataDir());
            RepoManager::rrmdir($this->repoManager->dataDir());
        }

        $repos = $this->repoManager->repos();
        if ($repos === []) {
            $io->warning("Aucun dépôt configuré. Éditez config/repos.php (ou ajoutez-en via l'interface /repos).");

            return Command::SUCCESS;
        }

        $io->section("Construction de l'index (" . count($repos) . ' dépôt(s) configuré(s)' . ($only ? ', filtre ' . $only : '') . ')');

        $start = microtime(true);
        $info = $this->indexer->buildAll($only);
        $elapsed = microtime(true) - $start;

        $rows = [];
        $errors = 0;
        foreach ($info['repos'] as $slug => $result) {
            $commit = is_string($result['commit'] ?? null) ? $result['commit'] : '';
            $rows[] = [
                $slug,
                $result['ok'] ? '<fg=green>ok</>' : '<fg=red>erreur</>',
                $commit !== '' ? substr($commit, 0, 10) : '—',
                number_format((float) ($result['duration_ms'] ?? 0) / 1000, 1) . 's',
                $result['error'] ?? '',
            ];
            $errors += $result['ok'] ? 0 : 1;
        }

        $io->table(['dépôt', 'statut', 'commit', 'durée', 'erreur'], $rows);
        $io->success(sprintf('Build terminé en %s — %d/%d dépôt(s) indexé(s). Build id : %s',
            number_format($elapsed, 1) . 's',
            count($info['repos']) - $errors,
            count($info['repos']),
            $info['build_id']
        ));

        return $errors > 0 && $errors === count($info['repos']) ? Command::FAILURE : Command::SUCCESS;
    }
}
