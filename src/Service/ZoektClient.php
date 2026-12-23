<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client HTTP du sidecar zoekt-webserver.
 *
 * Le JSON produit par zoekt-webserver utilise les noms de champs Go
 * (majuscules : "Result", "FileMatches", "LineNum"...). On normalise
 * tout en minuscules de facon recursive pour le confort du reste de l'app.
 */
final class ZoektClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly HttpClientInterface $http,
    ) {
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Recherche plein texte / regex dans l'index zoekt.
     *
     * @return array{ok: bool, error: ?string, data: array<array-key, mixed>}
     */
    public function search(string $q, int $num = 50, int $ctx = 0): array
    {
        return $this->request('/search', [
            'q' => $q,
            'format' => 'json',
            'num' => max(1, $num),
            'ctx' => max(0, min(10, $ctx)),
        ]);
    }

    /**
     * Liste des depot indexes (requete "repo-only" -> RepoList).
     *
     * @return list<array>
     */
    public function repos(): array
    {
        $res = $this->request('/search', ['q' => 'repo:.*', 'format' => 'json']);
        $repos = self::jget($res['data'], 'repos');
        $inner = is_array($repos) ? self::jget($repos, 'repos') : null;

        $out = [];
        foreach (is_array($inner) ? $inner : [] as $repo) {
            if (is_array($repo)) {
                $out[] = $repo;
            }
        }
        return $out;
    }

    /** Contenu brut d'un fichier, directement depuis l'index (/print). */
    public function printFile(string $repo, string $filename): ?string
    {
        try {
            $response = $this->http->request('GET', $this->baseUrl . '/print', [
                'query' => ['r' => $repo, 'f' => $filename, 'format' => 'raw'],
                'timeout' => 15,
            ]);
            if ($response->getStatusCode() >= 400) {
                return null;
            }
            return $response->getContent(false);
        } catch (\Throwable) {
            return null;
        }
    }

    public function health(): bool
    {
        return $this->probe('/healthz');
    }

    public function ready(): bool
    {
        return $this->probe('/readyz');
    }

    private function probe(string $path): bool
    {
        try {
            $response = $this->http->request('GET', $this->baseUrl . $path, ['timeout' => 3, 'max_duration' => '3s']);
            return $response->getStatusCode() < 500;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{ok: bool, error: ?string, data: array<array-key, mixed>}
     */
    private function request(string $path, array $query): array
    {
        try {
            $response = $this->http->request('GET', $this->baseUrl . $path, [
                'query' => $query,
                'timeout' => 20,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Moteur de recherche Zoekt injoignable (' . $this->baseUrl . ') : ' . $e->getMessage(), 'data' => []];
        }

        if ($status >= 400) {
            $msg = trim(strip_tags($body));
            return ['ok' => false, 'error' => $msg !== '' ? $msg : 'HTTP ' . $status, 'data' => []];
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            return ['ok' => false, 'error' => 'Reponse JSON invalide de Zoekt.', 'data' => []];
        }

        return ['ok' => true, 'error' => null, 'data' => self::lowerKeys($data)];
    }

    // ---------------------------------------------------------------- helpers JSON

    /**
     * Normalise les cles (majuscules de Go) en minuscules, recursivement.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    public static function lowerKeys(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $key = is_string($k) ? strtolower($k) : $k;
            $out[$key] = is_array($v) ? self::lowerKeys($v) : $v;
        }
        return $out;
    }

    /**
     * Lecture de cle tolerante la casse.
     *
     * @param array<array-key, mixed> $data
     */
    public static function jget(array $data, string $key, mixed $default = null): mixed
    {
        $key = strtolower($key);
        foreach ($data as $k => $v) {
            if (is_string($k) && strtolower($k) === $key) {
                return $v;
            }
        }
        return $default;
    }
}
