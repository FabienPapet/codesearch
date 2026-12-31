<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\ApiKeyPool;
use App\Service\AuditLogger;
use App\Service\OidcTokenVerifier;
use App\Service\RepoWriter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API d'écriture : ajout/suppression de dépôts indexés.
 *
 * Deux méthodes d'authentification (issue #3) :
 *
 *  1. clé d'API (en-tête X-API-Key, comparaison en temps constant via
 *     ApiKeyPool) — historique ;
 *  2. token Bearer OIDC (en-tête Authorization: Bearer <token>, vérifié
 *     par OidcTokenVerifier contre le provider configuré) — option
 *     « read-only scopes » : un token portant un scope d'écriture connu
 *     est refusé (l'issue limite le Bearer à la consultation).
 *
 * Default deny : si aucune clé n'est configurée ET aucun provider OIDC
 * configuré, les endpoints répondent 403 — jamais d'écriture non
 * authentifiée.
 *
 * Stateless : l'ajout atterrit dans config/repos.local.php (gitignoré,
 * fusionné à config/repos.php), la suppression retire l'entrée + le clone +
 * les shards d'index. La re-indexation est synchrone (pas de file d'attente,
 * par design — voir ADR D-016).
 */
final class ApiWriteController
{
    public function __construct(
        private readonly OidcTokenVerifier $tokenVerifier,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('/api/repos', name: 'api_repos_write', methods: ['POST'])]
    public function create(Request $request, ApiKeyPool $keys, RepoWriter $writer): Response
    {
        $denied = $this->authenticate($request, $keys);
        if ($denied instanceof JsonResponse) {
            return $denied;
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['ok' => false, 'error' => 'corps JSON invalide'], 400);
        }

        $url = $payload['url'] ?? null;
        if (!is_string($url) || trim($url) === '') {
            return $this->json(['ok' => false, 'error' => 'paramètre url requis'], 400);
        }

        try {
            $result = $writer->add($url);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['ok' => false, 'error' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            // Dépôt ajouté à la config mais indexation impossible (Zoekt absent,
            // binaire manquant, clone injoignable...) : 502, message détaillé.
            return $this->json(['ok' => false, 'error' => $e->getMessage()], 502);
        }

        $this->audit->apiWrite('POST', '/api/repos', $this->identityOf($request, $keys));

        return $this->json($result, (($result['ok'] ?? false) === true) ? 200 : 502);
    }

    #[Route('/api/repos/{name}', name: 'api_repos_write_delete', methods: ['DELETE'])]
    public function delete(Request $request, string $name, ApiKeyPool $keys, RepoWriter $writer): Response
    {
        $denied = $this->authenticate($request, $keys);
        if ($denied instanceof JsonResponse) {
            return $denied;
        }

        try {
            $result = $writer->remove($name);
        } catch (\RuntimeException $e) {
            return $this->json(['ok' => false, 'error' => $e->getMessage()], 404);
        }

        $this->audit->apiWrite('DELETE', '/api/repos/' . $name, $this->identityOf($request, $keys));

        return $this->json($result);
    }

    // ---------------------------------------------------------------- interne

    /**
     * Authentification : X-API-Key (historique) OU Bearer OIDC (issue #3).
     *
     * Default deny : aucune clé configurée ET aucun provider OIDC → 403
     * (message explicite pour l'opérateur). Les identités ne sont jamais
     * logguées en clair (mask()).
     */
    private function authenticate(Request $request, ApiKeyPool $keys): ?JsonResponse
    {
        $hasKeys = $keys->keys() !== [];
        $hasProvider = $this->tokenVerifier->isConfigured();

        if (!$hasKeys && !$hasProvider) {
            return $this->json([
                'ok' => false,
                'error' => "API d'écriture désactivée : aucune clé configurée (config/api-keys.php ou variable CODESEARCH_API_KEYS)",
            ], 403);
        }

        // 1. clé d'API (chemin historique)
        $apiKey = (string) $request->headers->get('X-API-Key', '');
        if ($apiKey !== '') {
            if (!$keys->isValid($apiKey)) {
                $this->audit->apiAuthFailure('X-API-Key');

                return $this->json(['ok' => false, 'error' => 'clé API invalide'], 401);
            }

            return null;
        }

        // 2. token Bearer OIDC
        $authHeader = (string) $request->headers->get('Authorization', '');
        if (str_starts_with($authHeader, 'Bearer ')) {
            $sub = $this->tokenVerifier->verify(substr($authHeader, 7));
            if ($sub === null) {
                $this->audit->apiAuthFailure('Bearer');

                return $this->json(['ok' => false, 'error' => 'token Bearer invalide ou expiré'], 401);
            }

            return null;
        }

        // aucun mécanisme présenté
        if ($hasKeys) {
            return $this->json(['ok' => false, 'error' => 'en-tête X-API-Key requis'], 401);
        }

        return $this->json(['ok' => false, 'error' => 'en-tête Authorization: Bearer requis (OIDC)'], 401);
    }

    /**
     * Identité appelante pour l'audit (jamais la clé en clair, jamais le
     * token en clair).
     */
    private function identityOf(Request $request, ApiKeyPool $keys): string
    {
        $apiKey = (string) $request->headers->get('X-API-Key', '');
        if ($apiKey !== '') {
            return 'key:' . ApiKeyPool::mask($apiKey);
        }

        $authHeader = (string) $request->headers->get('Authorization', '');
        if (str_starts_with($authHeader, 'Bearer ')) {
            return 'oidc:' . $this->tokenVerifier->identityOf(substr($authHeader, 7));
        }

        return 'unknown';
    }

    /** @param array<array-key, mixed> $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status);
    }
}