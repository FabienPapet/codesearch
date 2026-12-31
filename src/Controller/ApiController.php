<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\SearchExport;
use App\Service\SearchFormatter;
use App\Service\TokenPool;
use App\Service\ZoektClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * API JSON : recherche (pass-through Zoekt), liste des dépôts indexés,
 * exploration GitHub/GitLab pour le formulaire « ajouter un dépôt ».
 */
final class ApiController extends AbstractController
{
    #[Route('/api/search', name: 'api_search', methods: ['GET'])]
    public function search(Request $request, ZoektClient $zoekt, SearchExport $export): Response
    {
        $q = (string) $request->query->get('q', '');
        $format = strtolower(trim((string) $request->query->get('format', '')));
        $num = min(200, max(1, (int) $request->query->get('num', 50)));
        $ctx = min(10, max(0, (int) $request->query->get('ctx', 0)));

        if ($q === '') {
            return new JsonResponse(['ok' => false, 'error' => 'Paramètre q requis.', 'data' => null], 400);
        }
        if ($format !== '' && !in_array($format, ['json', 'csv'], true)) {
            return new JsonResponse(['ok' => false, 'error' => 'Format inconnu : utilisez json ou csv.', 'data' => null], 400);
        }

        $result = $zoekt->search($q, $num, $ctx);
        if ($format !== '' && $result['ok']) {
            $rows = SearchFormatter::extractResults($result['data']);

            return $format === 'json'
                ? $export->json($rows, $q)
                : $export->csv($rows);
        }

        return new JsonResponse([
            'ok' => $result['ok'],
            'error' => $result['error'],
            'q' => $q,
            'data' => $result['data'] ?: null,
        ], $result['ok'] ? 200 : 502);
    }

    #[Route('/api/repos', name: 'api_repos', methods: ['GET'])]
    public function repos(ZoektClient $zoekt): JsonResponse
    {
        return new JsonResponse(['ok' => true, 'repos' => $zoekt->repos()]);
    }

    #[Route('/api/browse', name: 'api_browse', methods: ['GET'])]
    public function browse(Request $request, HttpClientInterface $http, TokenPool $tokens): JsonResponse
    {
        $provider = strtolower((string) $request->query->get('provider', 'github'));
        $q = trim((string) $request->query->get('q', ''));

        try {
            $items = match ($provider) {
                'github' => $this->browseGitHub($http, $tokens, $q),
                'gitlab' => $this->browseGitLab($http, $tokens, $q),
                default => throw new \InvalidArgumentException('Provider inconnu : ' . $provider),
            };
        } catch (\Throwable $e) {
            return new JsonResponse(['ok' => false, 'error' => $e->getMessage(), 'items' => []], 502);
        }

        return new JsonResponse(['ok' => true, 'provider' => $provider, 'items' => $items]);
    }

    /** @return list<array{name: string, full_name: string, url: string, description: ?string, stars: ?int}> */
    private function browseGitHub(HttpClientInterface $http, TokenPool $tokens, string $q): array
    {
        $response = $this->requestWithRetry(
            $http,
            $tokens,
            'github',
            'https://api.github.com/search/repositories',
            [
                'query' => ['q' => $q !== '' ? $q : 'stars:>=1000', 'per_page' => 20],
                'headers' => ['Accept' => 'application/vnd.github+json'],
                'timeout' => 15,
            ],
            'Authorization',
            'Bearer ',
        );

        $data = $response->toArray();
        $items = [];
        foreach ($data['items'] ?? [] as $repo) {
            $items[] = [
                'name' => $repo['name'] ?? '',
                'full_name' => $repo['full_name'] ?? '',
                'url' => $repo['clone_url'] ?? ($repo['html_url'] ?? ''),
                'description' => $repo['description'] ?? null,
                'stars' => $repo['stargazers_count'] ?? null,
            ];
        }

        return $items;
    }

    /** @return list<array{name: string, full_name: string, url: string, description: ?string, stars: ?int}> */
    private function browseGitLab(HttpClientInterface $http, TokenPool $tokens, string $q): array
    {
        $base = rtrim((string) (getenv('GITLAB_URL') ?: 'https://gitlab.com'), '/');

        $response = $this->requestWithRetry(
            $http,
            $tokens,
            'gitlab',
            $base . '/api/v4/projects',
            [
                'query' => ['search' => $q, 'simple' => 'true', 'per_page' => 20, 'order_by' => 'similarity'],
                'timeout' => 15,
            ],
            'PRIVATE-TOKEN',
            '',
        );

        $data = $response->toArray();
        $items = [];
        foreach ($data as $project) {
            /** @var array<string, mixed> $project */
            $project = is_array($project) ? $project : [];
            $items[] = [
                'name' => (string) ($project['name'] ?? ''),
                'full_name' => (string) ($project['path_with_namespace'] ?? ''),
                'url' => (string) ($project['http_url_to_repo'] ?? ''),
                'description' => isset($project['description']) ? (string) $project['description'] : null,
                'stars' => isset($project['star_count']) ? (int) $project['star_count'] : null,
            ];
        }

        return $items;
    }

    /**
     * GET authentifie avec un token du pool. En cas de 403/429 (rate-limit)
     * et si plusieurs tokens sont configures : markFailed() + une seule
     * nouvelle tentative avec le token suivant.
     *
     * @param array{query?: array<string, scalar>, timeout?: int, headers?: array<string, string>} $options
     */
    private function requestWithRetry(
        HttpClientInterface $http,
        TokenPool $tokens,
        string $provider,
        string $url,
        array $options,
        string $authHeader,
        string $authPrefix,
    ): ResponseInterface {
        $baseHeaders = $options['headers'] ?? [];
        $token = $tokens->get($provider);
        if ($token !== '') {
            $options['headers'] = $baseHeaders + [$authHeader => $authPrefix . $token];
        }

        $response = $http->request('GET', $url, $options);

        if (in_array($response->getStatusCode(), [403, 429], true) && $tokens->count($provider) > 1) {
            $tokens->markFailed($provider);
            $token = $tokens->get($provider);
            if ($token !== '') {
                $options['headers'] = $baseHeaders + [$authHeader => $authPrefix . $token];
                $response = $http->request('GET', $url, $options);
            }
        }

        return $response;
    }
}
