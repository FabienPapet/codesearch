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
    name: 'app:sync',
    description: 'Synchronise les dépôts (git fetch + reset dur) puis re-indexe seulement ce qui a changé.',
)]
final class SyncCommand extends Command
{
    public function __construct(
        private readonly Indexer $indexer,
        private readonly RepoManager $repoManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('repo', null, InputOption::VALUE_REQUIRED, "Ne synchroniser qu'un dépôt (slug)");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $repoOption = $input->getOption('repo');
        $only = is_string($repoOption) && $repoOption !== '' ? strtolower($repoOption) : null;

        $repos = $this->repoManager->repos();
        if ($repos === []) {
            $io->warning('Aucun dépôt configuré. Éditez config/repos.php.');

            return Command::SUCCESS;
        }

        $io->section('Synchro de ' . count($repos) . ' dépôt(s)');

        $start = microtime(true);
        $info = $this->indexer->syncAll($only);
        $elapsed = microtime(true) - $start;

        $rows = [];
        $errors = 0;
        foreach ($info['repos'] as $slug => $result) {
            $commit = is_string($result['commit'] ?? null) ? $result['commit'] : '';
            $rows[] = [
                $slug,
                $result['ok'] ? '<fg=green>ok</>' : '<fg=red>erreur</>',
                $result['changed'] ? 'mis à jour' : 'inchangé',
                $commit !== '' ? substr($commit, 0, 10) : '—',
                number_format((float) ($result['duration_ms'] ?? 0) / 1000, 1) . 's',
                $result['error'] ?? '',
            ];
            $errors += $result['ok'] ? 0 : 1;
        }

        $io->table(['dépôt', 'statut', 'git', 'commit', 'durée', 'erreur'], $rows);
        $io->success(sprintf('Synchro terminée en %s — %d/%d dépôt(s) à jour.',
            number_format($elapsed, 1) . 's',
            count($info['repos']) - $errors,
            count($info['repos'])
        ));

        return $errors > 0 && $errors === count($info['repos']) ? Command::FAILURE : Command::SUCCESS;
    }
}
