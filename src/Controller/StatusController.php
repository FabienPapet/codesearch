<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\ApiKeyPool;
use App\Service\AppVersion;
use App\Service\CorsConfig;
use App\Service\AuthConfig;
use App\Service\McpHttpConfig;
use App\Service\OidcConfig;
use App\Service\RateLimitConfig;
use App\Service\RepoManager;
use App\Service\SavedSearchManager;
use App\Service\WebhookConfig;
use App\Service\ZoektClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page de statut opérationnel : GET /status (HTML, UI française) et
 * GET /status.json (même données, JSON).
 *
 * 100 % état vivant, recalculé à chaque requête (aucune persistance) :
 * sonde Zoekt, dépôts configurés/indexés, requêtes sauvegardées, webhooks
 * et clés d'API configurés (oui/non), règles de rate limiting, version.
 */
final class StatusController extends AbstractController
{
    public function __construct(
        private readonly ZoektClient $zoekt,
        private readonly RepoManager $repoManager,
        private readonly SavedSearchManager $savedSearches,
        private readonly WebhookConfig $webhookConfig,
        private readonly ApiKeyPool $apiKeyPool,
        private readonly McpHttpConfig $mcpHttpConfig,
        private readonly RateLimitConfig $rateLimitConfig,
        private readonly CorsConfig $corsConfig,
        private readonly OidcConfig $oidcConfig,
        private readonly AuthConfig $authConfig,
        private readonly AppVersion $appVersion,
    ) {
    }

    #[Route('/status', name: 'status', methods: ['GET'])]
    public function statusPage(): Response
    {
        return $this->render('status/index.html.twig', $this->statusData());
    }

    #[Route('/status.json', name: 'status_json', methods: ['GET'])]
    public function statusJson(): JsonResponse
    {
        return new JsonResponse($this->statusData());
    }

    /**
     * Données de statut (même tableau servi en HTML et en JSON).
     *
     * @return array<string, mixed>
     */
    private function statusData(): array
    {
        $zoektOnline = $this->zoekt->health();

        // Dépôts indexés : seulement si Zoekt répond (sinon null, jamais 0
        // mensonger — même convention que les jauges /metrics).
        $indexedRepos = $zoektOnline ? count($this->zoekt->repos()) : null;

        $webhooksConfigured = false;
        foreach (['github', 'gitlab'] as $provider) {
            if ($this->webhookConfig->secretFor($provider) !== '') {
                $webhooksConfigured = true;
                break;
            }
        }

        $rules = array_keys($this->rateLimitConfig->rules());
        sort($rules);

        return [
            // NB : « application » et non « app » — « app » est réservé par Twig.
            'application' => [
                'version' => $this->appVersion->version(),
                'php' => \PHP_VERSION,
            ],
            'zoekt' => [
                'online' => $zoektOnline,
                'address' => $this->zoekt->baseUrl(),
            ],
            'repos' => [
                'configured' => count($this->repoManager->repos()),
                'indexed' => $indexedRepos,
            ],
            'saved_searches' => count($this->savedSearches->all()),
            'webhooks' => [
                'configured' => $webhooksConfigured,
            ],
            'api_keys' => [
                'configured' => $this->apiKeyPool->keys() !== [],
            ],
            'mcp_http' => [
                'configured' => $this->mcpHttpConfig->configured(),
            ],
            'rate_limits' => [
                'configured' => $rules !== [],
                'rules' => $rules,
            ],
            'cors' => [
                'configured' => $this->corsConfig->configured(),
            ],
            // SSO (issue #3) : providers configurés + routes gardées (oui/non).
            'oidc' => [
                'configured' => $this->oidcConfig->isConfigured(),
                'require_login' => $this->authConfig->requireLogin(),
            ],
        ];
    }
}
