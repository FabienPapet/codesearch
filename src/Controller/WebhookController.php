<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Indexer;
use App\Service\RepoManager;
use App\Service\WebhookConfig;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Récepteurs de webhooks entrants (GitHub / GitLab) → re-indexation auto.
 *
 * Stateless : aucun état serveur — un push valide déclenche la même logique
 * que `app:sync --repo=SLUG` (fetch + reset dur + indexation incrémentale)
 * pour le dépôt configuré correspondant. Pas de file d'attente : la réponse
 * HTTP attend la fin de la re-indexation (trade-off documenté, ADR D-016).
 *
 * Default deny : si aucun secret/token n'est configuré pour un provider, le
 * endpoint répond 403 — on ne traite jamais un push non authentifié.
 */
final class WebhookController
{
    #[Route('/webhook/github', name: 'webhook_github', methods: ['POST'])]
    public function github(
        Request $request,
        WebhookConfig $webhooks,
        RepoManager $repoManager,
        Indexer $indexer,
        LoggerInterface $logger,
    ): \Symfony\Component\HttpFoundation\JsonResponse {
        $secret = $webhooks->secretFor('github');
        if ($secret === '') {
            return $this->json(['ok' => false, 'error' => 'webhook github non configuré (config/webhooks.php)'], 403);
        }

        $raw = (string) $request->getContent();
        $signature = (string) $request->headers->get('X-Hub-Signature-256', '');
        if ($signature === '' || !$webhooks->verifyGithubSignature($raw, $signature, $secret)) {
            $logger->warning('webhook/github : signature absente ou invalide');

            return $this->json(['ok' => false, 'error' => 'signature invalide (X-Hub-Signature-256)'], 401);
        }

        // Les événements autres que push (ping, star, ...) sont acquittés sans
        // action : 200 + ignored (GitHub n'a pas besoin d'un erreur pour eux).
        $event = strtolower((string) $request->headers->get('X-GitHub-Event', ''));
        if ($event !== 'push') {
            $logger->info('webhook/github : événement ignoré', ['event' => $event]);

            return $this->json(['ok' => true, 'ignored' => true]);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return $this->json(['ok' => false, 'error' => 'corps JSON invalide'], 400);
        }

        $url = self::extractUrl($payload, ['repository' => ['clone_url', 'ssh_url']]);
        if ($url === '') {
            return $this->json(['ok' => false, 'error' => 'URL du dépôt absente du payload (repository.clone_url)'], 400);
        }

        return $this->dispatchPush($url, 'github', $repoManager, $indexer, $logger);
    }

    #[Route('/webhook/gitlab', name: 'webhook_gitlab', methods: ['POST'])]
    public function gitlab(
        Request $request,
        WebhookConfig $webhooks,
        RepoManager $repoManager,
        Indexer $indexer,
        LoggerInterface $logger,
    ): \Symfony\Component\HttpFoundation\JsonResponse {
        $token = $webhooks->secretFor('gitlab');
        if ($token === '') {
            return $this->json(['ok' => false, 'error' => 'webhook gitlab non configuré (config/webhooks.php)'], 403);
        }

        $raw = (string) $request->getContent();
        $provided = (string) $request->headers->get('X-Gitlab-Token', '');
        if (!$webhooks->verifyGitlabToken($provided, $token)) {
            $logger->warning('webhook/gitlab : token absent ou invalide');

            return $this->json(['ok' => false, 'error' => 'token invalide (X-Gitlab-Token)'], 401);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return $this->json(['ok' => false, 'error' => 'corps JSON invalide'], 400);
        }

        // GitLab envoie divers hooks (push, tag_push, merge_request, ...).
        // On ne traite que les push ; le reste est acquitté sans action.
        $objectKind = strtolower((string) ($payload['object_kind'] ?? ''));
        if ($objectKind === '') {
            // Payload sans object_kind : repli sur l'en-tête d'événement.
            $eventHeader = strtolower((string) $request->headers->get('X-Gitlab-Event', ''));
            if ($eventHeader !== '' && $eventHeader !== 'push hook') {
                $logger->info('webhook/gitlab : hook ignoré', ['event' => $eventHeader]);

                return $this->json(['ok' => true, 'ignored' => true]);
            }
        } elseif ($objectKind !== 'push') {
            $logger->info('webhook/gitlab : hook ignoré', ['object_kind' => $objectKind]);

            return $this->json(['ok' => true, 'ignored' => true]);
        }

        $url = self::extractUrl($payload, ['project' => ['git_http_url'], 'repository' => ['homepage']]);
        if ($url === '') {
            return $this->json(['ok' => false, 'error' => 'URL du dépôt absente du payload (project.git_http_url)'], 400);
        }

        return $this->dispatchPush($url, 'gitlab', $repoManager, $indexer, $logger);
    }

    // ---------------------------------------------------------------- interne

    /**
     * Push authentifié sur un dépôt connu → synchro (fetch + reset dur +
     * indexation incrémentale, même logique qu'app:sync --repo). Un dépôt
     * inconnu des configs est acquitté 200 « ignored » sans rien révélé.
     */
    private function dispatchPush(string $url, string $provider, RepoManager $repoManager, Indexer $indexer, LoggerInterface $logger): \Symfony\Component\HttpFoundation\JsonResponse
    {
        $repo = $repoManager->findByUrl($url);
        if ($repo === null) {
            // Ne pas laisser devinette quelles URLs sont indexées : même
            // réponse 200 « ignored » pour tout dépôt non configuré.
            $logger->info('webhook : push ignoré (dépôt non configuré)', ['provider' => $provider]);

            return $this->json(['ok' => true, 'ignored' => true]);
        }

        $slug = (string) ($repo['slug'] ?? '');

        try {
            $result = $indexer->syncOne($repo);
        } catch (\Throwable $e) {
            $logger->error('webhook : re-indexation impossible', ['repo' => $slug, 'error' => $e->getMessage()]);

            return $this->json(['ok' => false, 'error' => 're-indexation impossible : ' . $e->getMessage()], 502);
        }

        if (!$result['ok']) {
            $logger->error('webhook : re-indexation en échec', ['repo' => $slug, 'error' => (string) $result['error']]);

            return $this->json(['ok' => false, 'error' => (string) $result['error']], 502);
        }

        $logger->info('webhook : dépôt re-indexé', ['repo' => $slug, 'provider' => $provider]);

        return $this->json(['ok' => true, 'repo' => $slug, 'reindexed' => true]);
    }

    /**
     * Extrait la première chaîne non vide depuis des chemins imbriqués
     * (ex. ['repository' => ['clone_url', 'ssh_url']] → payload.repository.clone_url).
     *
     * @param array<array-key, mixed> $payload
     * @param array<string, list<string>> $candidates
     */
    private static function extractUrl(array $payload, array $candidates): string
    {
        foreach ($candidates as $key => $fields) {
            $node = $payload[$key] ?? null;
            if (!is_array($node)) {
                continue;
            }
            foreach ($fields as $field) {
                $value = $node[$field] ?? null;
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
            }
        }

        return '';
    }

    /** @param array<array-key, mixed> $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status);
    }
}