<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\ApiKeyPool;
use App\Service\RepoWriter;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API d'écriture : ajout/suppression de dépôts indexés.
 *
 * Authentication par clé d'API (en-tête X-API-Key, comparaison en temps
 * constant via ApiKeyPool). Default deny : si aucune clé n'est configurée
 * (config/api-keys.php vide), les endpoints répondent 403 — jamais
 * d'écriture non authentifiée.
 *
 * Stateless : l'ajout atterrit dans config/repos.local.php (gitignoré,
 * fusionné à config/repos.php), la suppression retire l'entrée + le clone +
 * les shards d'index. La re-indexation est synchrone (pas de file d'attente,
 * par design — voir ADR D-016).
 */
final class ApiWriteController
{
    #[Route('/api/repos', name: 'api_repos_write', methods: ['POST'])]
    public function create(Request $request, ApiKeyPool $keys, RepoWriter $writer, LoggerInterface $logger): \Symfony\Component\HttpFoundation\JsonResponse
    {
        $denied = $this->authenticate($request, $keys, $logger);
        if ($denied instanceof \Symfony\Component\HttpFoundation\JsonResponse) {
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

        return $this->json($result, (($result['ok'] ?? false) === true) ? 200 : 502);
    }

    #[Route('/api/repos/{name}', name: 'api_repos_write_delete', methods: ['DELETE'])]
    public function delete(Request $request, string $name, ApiKeyPool $keys, RepoWriter $writer, LoggerInterface $logger): \Symfony\Component\HttpFoundation\JsonResponse
    {
        $denied = $this->authenticate($request, $keys, $logger);
        if ($denied instanceof \Symfony\Component\HttpFoundation\JsonResponse) {
            return $denied;
        }

        try {
            $result = $writer->remove($name);
        } catch (\RuntimeException $e) {
            return $this->json(['ok' => false, 'error' => $e->getMessage()], 404);
        }

        return $this->json($result);
    }

    // ---------------------------------------------------------------- interne

    /**
     * Authentification X-API-Key : null si OK, sinon la réponse 403/401.
     * Default deny : aucune clé configurée → 403 (message explicite pour
     * l'opérateur). La clé elle-même n'est jamais loguée (mask()).
     */
    private function authenticate(Request $request, ApiKeyPool $keys, LoggerInterface $logger): ?JsonResponse
    {
        if ($keys->keys() === []) {
            return $this->json([
                'ok' => false,
                'error' => "API d'écriture désactivée : aucune clé configurée (config/api-keys.php ou variable CODESEARCH_API_KEYS)",
            ], 403);
        }

        $provided = (string) $request->headers->get('X-API-Key', '');
        if ($provided === '') {
            return $this->json(['ok' => false, 'error' => 'en-tête X-API-Key requis'], 401);
        }

        if (!$keys->isValid($provided)) {
            $logger->warning('API écriture : clé invalide', ['key' => ApiKeyPool::mask($provided)]);

            return $this->json(['ok' => false, 'error' => 'clé API invalide'], 401);
        }

        return null;
    }

    /** @param array<array-key, mixed> $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status);
    }
}