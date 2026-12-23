<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\SearchFormatter;
use App\Service\ZoektClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * app:search — recherche de code dans le terminal (Zoekt), pensée pour
 * les scripts : codes de sortie à la grep (0 = au moins un résultat,
 * 1 = aucun résultat, 2 = erreur : options invalides ou Zoekt injoignable).
 *
 * La requête Zoekt est transmise « telle quelle » : regex:, repo:, file:,
 * sym:, case:, négation… fonctionnent directement (voir la syntaxe de
 * requête dans docs/guide/query-syntax).
 */
#[AsCommand(
    name: 'app:search',
    description: 'Recherche de code dans le terminal (Zoekt) : formats table/json/csv, codes de sortie type grep.',
)]
final class SearchCommand extends Command
{
    private const NUM_MIN = 1;
    private const NUM_MAX = 200;
    private const CTX_MIN = 0;
    private const CTX_MAX = 10;
    private const DEFAULT_NUM = 50;
    private const DEFAULT_WIDTH = 120;

    public function __construct(
        private readonly ZoektClient $zoekt,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('query', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Termes à chercher (joint par des espaces) ou expression Zoekt entre guillemets.')
            ->addOption('repo', null, InputOption::VALUE_REQUIRED, 'Restreindre la recherche à un dépôt (slug).')
            ->addOption('num', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de résultats (1-200, défaut : ' . self::DEFAULT_NUM . ').')
            ->addOption('ctx', null, InputOption::VALUE_REQUIRED, 'Lignes de contexte autour de chaque correspondance (0-10, défaut : 0).')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Format de sortie : table (défaut), json ou csv.')
            ->addOption('case-sensitive', null, InputOption::VALUE_NONE, 'Sensible à la casse (ajoute case:yes à la requête).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $rawArgument = $input->getArgument('query');
        $words = [];
        foreach (is_array($rawArgument) ? $rawArgument : [$rawArgument] as $word) {
            $words[] = (string) $word;
        }

        $repoOption = $input->getOption('repo');
        $repo = is_string($repoOption) ? trim($repoOption) : null;

        $format = $input->getOption('format');
        $format = is_string($format) && $format !== '' ? strtolower($format) : SearchFormatter::FORMAT_TABLE;
        if (!in_array($format, [SearchFormatter::FORMAT_TABLE, SearchFormatter::FORMAT_JSON, SearchFormatter::FORMAT_CSV], true)) {
            $error->writeln(sprintf('Format de sortie inconnu : « %s » (attendu : table, json ou csv).', $format));

            return Command::INVALID;
        }

        $num = $this->parseBoundedOption($input->getOption('num'), self::NUM_MIN, self::NUM_MAX, self::DEFAULT_NUM, '--num', $error);
        if ($num === null) {
            return Command::INVALID;
        }

        $ctx = $this->parseBoundedOption($input->getOption('ctx'), self::CTX_MIN, self::CTX_MAX, 0, '--ctx', $error);
        if ($ctx === null) {
            return Command::INVALID;
        }

        $query = SearchFormatter::buildQuery($words, $repo, (bool) $input->getOption('case-sensitive'));
        if ($query === '') {
            $error->writeln('Requête vide : fournissez des termes de recherche ou --repo.');

            return Command::INVALID;
        }

        $result = $this->zoekt->search($query, $num, $ctx);
        if (!$result['ok']) {
            $error->writeln('Erreur : ' . ($result['error'] ?? 'recherche Zoekt impossible.'));

            return Command::INVALID;
        }

        $rows = SearchFormatter::extractResults($result['data']);

        // Formats structurés : toujours une sortie analysable (CSV = en-tête
        // seul si aucun résultat). Format table : rien si aucun résultat
        // (comportement type grep — pas même une ligne vide).
        $rendered = match ($format) {
            SearchFormatter::FORMAT_JSON => SearchFormatter::json($rows, $query),
            SearchFormatter::FORMAT_CSV => SearchFormatter::csv($rows),
            default => SearchFormatter::table($rows, self::terminalWidth()),
        };
        if ($rendered !== '') {
            $output->writeln($rendered);
        }

        // Codes de sortie type grep : 0 = au moins un résultat, 1 = aucun.
        return $rows === [] ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Option entière bornée : absente ou vide → défaut ; non numérique ou
     * hors intervalle → message français sur stderr + null (exit 2).
     */
    private function parseBoundedOption(mixed $option, int $min, int $max, int $default, string $label, OutputInterface $error): ?int
    {
        if (!is_string($option) || trim($option) === '') {
            return $default;
        }

        $option = trim($option);
        if (!ctype_digit($option)) {
            $error->writeln(sprintf('%s doit être un entier compris entre %d et %d (reçu : « %s »).', $label, $min, $max, $option));

            return null;
        }

        $value = (int) $option;
        if ($value < $min || $value > $max) {
            $error->writeln(sprintf('%s doit être compris entre %d et %d (reçu : %d).', $label, $min, $max, $value));

            return null;
        }

        return $value;
    }

    /** Largeur du terminal : COLUMNS si défini, sinon 120 (cf. docs/guide/cli-search). */
    private static function terminalWidth(): int
    {
        $columns = getenv('COLUMNS');

        return is_string($columns) && ctype_digit($columns) && (int) $columns > 0
            ? (int) $columns
            : self::DEFAULT_WIDTH;
    }
}
