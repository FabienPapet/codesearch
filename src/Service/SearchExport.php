<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exports statiques des résultats de recherche.
 *
 * Le format JSON brut de /api/search reste inchangé : ces exports utilisent
 * le format normalisé déjà utilisé par app:search (repo, fichier, ligne,
 * contenu), calculé à la requête sans état serveur.
 */
final class SearchExport
{
    /**
     * @param list<array{repo: string, file: string, line: int, text: string}> $rows
     */
    public function csv(array $rows): Response
    {
        return new Response(SearchFormatter::csv($rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => $this->disposition('codesearch-results.csv'),
            'X-CodeSearch-Match-Count' => (string) count($rows),
        ]);
    }

    /**
     * @param list<array{repo: string, file: string, line: int, text: string}> $rows
     */
    public function json(array $rows, string $query): JsonResponse
    {
        $response = new JsonResponse();
        $response->setEncodingOptions(\JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);
        $response->setData([
            'ok' => true,
            'query' => $query,
            'match_count' => count($rows),
            'results' => $rows,
        ]);
        $response->headers->set('Content-Disposition', $this->disposition('codesearch-results.json'));
        $response->headers->set('X-CodeSearch-Match-Count', (string) count($rows));

        return $response;
    }

    private function disposition(string $filename): string
    {
        return 'attachment; filename="' . $filename . '"';
    }
}
