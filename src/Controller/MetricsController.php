<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\RepoManager;
use App\Service\ZoektClient;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Endpoint Prometheus : GET /metrics → texte « version=0.0.4 ».
 *
 * Stateless : toutes les valeurs sont des jauges recalculées à la volée
 * (config des dépôts, sonde Zoekt, âge du build-info.json). Aucun compteur
 * persistant côté application.
 */
final class MetricsController
{
    public function __construct(
        private readonly RepoManager $repoManager,
        private readonly ZoektClient $zoekt,
    ) {
    }

    #[Route('/metrics', name: 'metrics', methods: ['GET'])]
    public function metrics(): Response
    {
        $lines = [];

        $this->gauge($lines, 'codesearch_repos_indexed', 'Nombre de dépôts configurés à indexer (config/repos.php + local).', count($this->repoManager->repos()));
        $this->gauge($lines, 'codesearch_zoekt_up', 'Sidecar zoekt-webserver joignable (1) ou non (0).', $this->zoekt->health() ? 1 : 0);
        $this->gauge($lines, 'codesearch_zoekt_ready', 'Zoekt prêt à servir (1) ou non (0).', $this->zoekt->ready() ? 1 : 0);

        // Statistiques d'index Zoekt si le moteur répond (requête repo-only).
        $stats = $this->zoektIndexStats();
        if ($stats !== null) {
            if (isset($stats['documents'])) {
                $this->gauge($lines, 'codesearch_index_documents', 'Documents indexés par Zoekt (si rapporté par le moteur).', $stats['documents']);
            }
            if (isset($stats['bytes'])) {
                $this->gauge($lines, 'codesearch_index_bytes', 'Octets indexés par Zoekt (si rapporté par le moteur).', $stats['bytes']);
            }
        }

        // Âge du dernier build (build-info.json écrit par app:build/app:sync).
        $buildInfo = $this->repoManager->buildInfo();
        $builtAt = $buildInfo['built_at'] ?? null;
        if (is_string($builtAt) && $builtAt !== '') {
            $timestamp = strtotime($builtAt);
            if ($timestamp !== false) {
                $this->gauge($lines, 'codesearch_build_age_seconds', "Seconde(s) écoulées depuis le dernier build index.", max(0, time() - $timestamp));
            }
        }

        $body = implode("\n", $lines) . "\n";

        return new Response($body, 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        ]);
    }

    /**
     * Statistiques d'index extraites d'une requête repo-only (« repo:.* »),
     * de façon défensive : les champs dépendent de la version de Zoekt.
     *
     * @return array{documents?: int, bytes?: int}|null null si Zoekt injoignable
     */
    private function zoektIndexStats(): ?array
    {
        $result = $this->zoekt->search('repo:.*', 1, 0);
        if (!$result['ok']) {
            return null;
        }

        $haystack = $result['data'];
        $documents = self::findInt($haystack, ['num_unique_docs', 'num_unique_documents', 'numdocs', 'documents']);
        $bytes = self::findInt($haystack, ['num_unique_bytes', 'index_bytes', 'bytes_indexed', 'bytes']);

        if ($documents === null && $bytes === null) {
            return null;
        }

        $stats = [];
        if ($documents !== null) {
            $stats['documents'] = $documents;
        }
        if ($bytes !== null) {
            $stats['bytes'] = $bytes;
        }

        return $stats;
    }

    /**
     * Cherche (récursivement) la première clé candidate dont la valeur est un
     * entier >= 0.
     *
     * @param array<array-key, mixed> $data
     * @param list<string> $keys
     */
    private static function findInt(array $data, array $keys): ?int
    {
        foreach ($keys as $key) {
            $found = self::findIntForKey($data, $key);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function findIntForKey(array $data, string $key): ?int
    {
        $key = strtolower($key);
        foreach ($data as $k => $v) {
            if (is_string($k) && strtolower($k) === $key && is_int($v) && $v >= 0) {
                return $v;
            }
            if (is_array($v)) {
                $found = self::findIntForKey($v, $key);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Ligne Prometheus « # HELP / # TYPE / valeur » pour une jauge entière.
     *
     * @param list<string> $lines
     */
    private function gauge(array &$lines, string $name, string $help, int $value): void
    {
        $lines[] = '# HELP ' . $name . ' ' . $help;
        $lines[] = '# TYPE ' . $name . ' gauge';
        $lines[] = $name . ' ' . $value;
    }
}
