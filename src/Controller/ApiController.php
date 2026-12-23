<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\ZoektClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * API JSON : recherche (pass-through Zoekt), liste des dépôts indexés,
 * exploration GitHub/GitLab pour le formulaire « ajouter un dépôt ».
 */
final class ApiController extends AbstractController
{
    #[Route('/api/search', name: 'api_search', methods: ['GET'])]
    public function search(Request $request, ZoektClient $zoekt): JsonResponse
    {
        $q = (string) $request->query->get('q', '');
        $num = min(200, max(1, (int) $request->query->get('num', 50)));
        $ctx = min(10, max(0, (int) $request->query->get('ctx', 0)));

        if ($q === '') {
            return new JsonResponse(['ok' => false, 'error' => 'Paramètre q requis.', 'data' => null], 400);
        }

        $result = $zoekt->search($q, $num, $ctx);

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
    public function browse(Request $request, HttpClientInterface $http): JsonResponse
    {
        $provider = strtolower((string) $request->query->get('provider', 'github'));
        $q = trim((string) $request->query->get('q', ''));

        try {
            $items = match ($provider) {
                'github' => $this->browseGitHub($http, $q),
                'gitlab' => $this->browseGitLab($http, $q),
                default => throw new \InvalidArgumentException('Provider inconnu : ' . $provider),
            };
        } catch (\Throwable $e) {
            return new JsonResponse(['ok' => false, 'error' => $e->getMessage(), 'items' => []], 502);
        }

        return new JsonResponse(['ok' => true, 'provider' => $provider, 'items' => $items]);
    }

    /** @return list<array{name: string, full_name: string, url: string, description: ?string, stars: ?int}> */
    private function browseGitHub(HttpClientInterface $http, string $q): array
    {
        $headers = ['Accept' => 'application/vnd.github+json'];
        $token = (string) (getenv('GITHUB_TOKEN') ?: '');
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $response = $http->request('GET', 'https://api.github.com/search/repositories', [
            'query' => ['q' => $q !== '' ? $q : 'stars:>=1000', 'per_page' => 20],
            'headers' => $headers,
            'timeout' => 15,
        ]);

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
    private function browseGitLab(HttpClientInterface $http, string $q): array
    {
        $base = rtrim((string) (getenv('GITLAB_URL') ?: 'https://gitlab.com'), '/');
        $headers = [];
        $token = (string) (getenv('GITLAB_TOKEN') ?: '');
        if ($token !== '') {
            $headers['PRIVATE-TOKEN'] = $token;
        }

        $response = $http->request('GET', $base . '/api/v4/projects', [
            'query' => ['search' => $q, 'simple' => 'true', 'per_page' => 20, 'order_by' => 'similarity'],
            'headers' => $headers,
            'timeout' => 15,
        ]);

        $data = $response->toArray();
        $items = [];
        foreach (is_array($data) ? $data : [] as $project) {
            $items[] = [
                'name' => $project['name'] ?? '',
                'full_name' => $project['path_with_namespace'] ?? '',
                'url' => $project['http_url_to_repo'] ?? '',
                'description' => $project['description'] ?? null,
                'stars' => $project['star_count'] ?? null,
            ];
        }

        return $items;
    }
}
