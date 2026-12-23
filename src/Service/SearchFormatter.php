<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Formatage des résultats de recherche (commande app:search).
 *
 * Fonctions pures (statiques, sans dépendance au kernel) : la construction
 * de la requête Zoekt et le rendu table/json/csv sont testés unitairement
 * sans réseau ni kernel.
 */
final class SearchFormatter
{
    public const FORMAT_TABLE = 'table';
    public const FORMAT_JSON = 'json';
    public const FORMAT_CSV = 'csv';

    /** Largeurs de colonnes du format table (largeur totale du terminal). */
    private const TABLE_REPO_WIDTH = 20;
    private const TABLE_FILE_WIDTH = 48;
    private const TABLE_SEPARATOR = '  ';
    private const TABLE_MIN_WIDTH = 40;

    /**
     * Construit la requête Zoekt envoyée au moteur : mots joints par des
     * espaces (l'utilisateur peut passer une expression Zoekt complète —
     * regex:, repo:, file:, sym:, case:, négation — qui est transmise
     * telle quelle), éventuellement préfixée par repo:SLUG et suffixée
     * par case:yes.
     *
     * @param list<string> $words mots du filtre positionnel
     */
    public static function buildQuery(array $words, ?string $repo, bool $caseSensitive): string
    {
        $parts = [];

        $repo = trim((string) $repo);
        if ($repo !== '') {
            $parts[] = 'repo:' . $repo;
        }

        // Mots vides ou uniquement espaces : ignorés (pas d'espaces doubles).
        $clean = [];
        foreach ($words as $word) {
            $word = trim($word);
            if ($word !== '') {
                $clean[] = $word;
            }
        }
        $query = implode(' ', $clean);
        if ($query !== '') {
            // Une expression booléenne contenant « or » est mise entre
            // parenthèses pour préserver sa priorité avec repo:SLUG.
            if ($parts !== [] && preg_match('/\bor\b/i', $query) === 1) {
                $query = '(' . $query . ')';
            }
            $parts[] = $query;
        }

        if ($caseSensitive) {
            $parts[] = 'case:yes';
        }

        return implode(' ', $parts);
    }

    /**
     * Extrait les lignes {repo, file, line, text} de la réponse Zoekt
     * (clés déjà normalisées en minuscules par ZoektClient).
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<array{repo: string, file: string, line: int, text: string}>
     */
    public static function extractResults(array $data): array
    {
        $result = ZoektClient::jget($data, 'result');
        $fileMatches = ZoektClient::jget(is_array($result) ? $result : [], 'filematches');

        $rows = [];
        foreach (is_array($fileMatches) ? $fileMatches : [] as $fileMatch) {
            if (!is_array($fileMatch)) {
                continue;
            }
            $repo = (string) (ZoektClient::jget($fileMatch, 'repo') ?? '');
            $file = (string) (ZoektClient::jget($fileMatch, 'filename') ?? '');
            $matches = ZoektClient::jget($fileMatch, 'matches');

            foreach (is_array($matches) ? $matches : [] as $match) {
                if (!is_array($match)) {
                    continue;
                }
                $rows[] = [
                    'repo' => $repo,
                    'file' => $file,
                    'line' => (int) (ZoektClient::jget($match, 'linenum') ?? 0),
                    'text' => self::matchText($match),
                ];
            }
        }

        return $rows;
    }

    /**
     * Format JSON : une seule ligne, {"ok":true,"query":…,"match_count":N,"results":[…]}.
     *
     * @param list<array{repo: string, file: string, line: int, text: string}> $rows
     */
    public static function json(array $rows, string $query): string
    {
        return json_encode([
            'ok' => true,
            'query' => $query,
            'match_count' => count($rows),
            'results' => $rows,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * Format CSV : en-tête « repo,file,line,content », citation RFC 4180
     * (guillemets doublés, champs contenant , " ou des sauts de ligne
     * entre guillemets).
     *
     * @param list<array{repo: string, file: string, line: int, text: string}> $rows
     */
    public static function csv(array $rows): string
    {
        $lines = ['repo,file,line,content'];
        foreach ($rows as $row) {
            $lines[] = implode(',', [
                self::csvField($row['repo']),
                self::csvField($row['file']),
                (string) $row['line'],
                self::csvField($row['text']),
            ]);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Format table : colonnes alignées repo | fichier:ligne | contenu,
     * troncature avec ellipse, ajustée à la largeur du terminal.
     *
     * @param list<array{repo: string, file: string, line: int, text: string}> $rows
     */
    public static function table(array $rows, int $terminalWidth): string
    {
        if ($rows === []) {
            return '';
        }

        $width = max(self::TABLE_MIN_WIDTH, $terminalWidth);
        $separators = mb_strwidth(str_repeat(self::TABLE_SEPARATOR, 2));
        $budget = max(1, $width - $separators);

        // Largeurs de colonnes : repo et fichier:ligne bornées, le contenu
        // prend le reste (jamais de négatif : les colonnes bornées sont
        // réduites d'abord si le terminal est étroit).
        $repoWidth = 0;
        $fileWidth = 0;
        foreach ($rows as $row) {
            $repoWidth = max($repoWidth, mb_strwidth($row['repo']));
            $fileWidth = max($fileWidth, mb_strwidth($row['file'] . ':' . $row['line']));
        }
        $repoWidth = min($repoWidth, self::TABLE_REPO_WIDTH, max(1, intdiv($budget, 3)));
        $fileWidth = min($fileWidth, self::TABLE_FILE_WIDTH, max(1, $budget - $repoWidth));
        $contentWidth = max(0, $budget - $repoWidth - $fileWidth);

        $out = [];
        foreach ($rows as $row) {
            $repo = self::truncate($row['repo'], $repoWidth);
            $location = self::truncate($row['file'] . ':' . $row['line'], $fileWidth);
            $text = self::truncate($row['text'], $contentWidth);

            $out[] = rtrim(sprintf(
                '%-' . $repoWidth . 's  %-' . $fileWidth . 's  %s',
                $repo,
                $location,
                $text,
            ));
        }

        return implode("\n", $out);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Texte d'une occurrence : fragments {pre, match, post} recollés ;
     * repli sur la ligne brute si aucun fragment.
     *
     * @param array<array-key, mixed> $match
     */
    private static function matchText(array $match): string
    {
        $fragments = ZoektClient::jget($match, 'fragments');
        if (is_array($fragments) && $fragments !== []) {
            $text = '';
            foreach ($fragments as $fragment) {
                if (!is_array($fragment)) {
                    continue;
                }
                $text .= (ZoektClient::jget($fragment, 'pre') ?? '')
                    . (ZoektClient::jget($fragment, 'match') ?? '')
                    . (ZoektClient::jget($fragment, 'post') ?? '');
            }
            if ($text !== '') {
                return trim($text);
            }
        }

        $line = ZoektClient::jget($match, 'line');

        return is_string($line) ? trim($line) : '';
    }

    /** Champ CSV : citation RFC 4180 si le champ contient , " CR LF. */
    private static function csvField(string $value): string
    {
        if (strpbrk($value, "\",\r\n") === false) {
            return $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }

    /** Tronque à $max caractères (largeur d'affichage), ellipse « … » incluse. */
    private static function truncate(string $value, int $max): string
    {
        $width = mb_strwidth($value);
        if ($width <= $max) {
            return $value;
        }
        if ($max <= 1) {
            return mb_strimwidth($value, 0, $max, '');
        }

        return mb_strimwidth($value, 0, $max - 1, '') . '…';
    }
}
