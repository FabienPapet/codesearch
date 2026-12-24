<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\ApiKeyPool;
use App\Service\RateLimitConfig;
use App\Service\RateLimiter;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Limitation de débit HTTP (opt-in, déclarative — voir RateLimitConfig).
 *
 * Classification des requêtes : en-tête X-API-Key valide → règle « api_key »,
 * sinon règle « anonymous ». Seules ces deux règles sont reconnues ; si
 * aucune n'est configurée (défaut), aucune limitation n'est appliquée.
 *
 * Dépassé : 429 + en-tête Retry-After + corps JSON {ok:false, error,
 * retry_after}. Les réponses passant par une règle portent aussi
 * X-RateLimit-Limit / -Remaining / -Reset.
 *
 * Compteurs en mémoire éphémère (remis à zéro au redémarrage) — la
 * justification « stateless » est documentée dans D-018.
 */
final class RateLimitSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly RateLimitConfig $config,
        private readonly ApiKeyPool $apiKeys,
    ) {
    }

    /** @return array<string, list<array{method: string, priority: int}>> */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => [['onRequest', 32]],
            KernelEvents::RESPONSE => [['onResponse', 0]],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$this->config->configured()) {
            return; // opt-in : aucun fichier de règles → aucune limitation
        }

        $ruleName = $this->ruleNameFor($request);
        $rule = $this->config->rule($ruleName);
        if ($rule === null || !RateLimitConfig::appliesTo($rule, $request->getPathInfo())) {
            return;
        }

        $result = $this->limiter->hit($ruleName, $this->identifierFor($request, $ruleName));

        // En-têtes informatifs sur toutes les réponses passant par la règle.
        $request->attributes->set('codesearch.ratelimit', $result);

        if (!$result['allowed']) {
            $event->setResponse(new JsonResponse([
                'ok' => false,
                'error' => 'Trop de requêtes — réessayez dans ' . $result['retry_after'] . ' seconde(s).',
                'retry_after' => $result['retry_after'],
            ], 429, [
                'Retry-After' => (string) $result['retry_after'],
            ]));
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        $result = $event->getRequest()->attributes->get('codesearch.ratelimit');
        if (!is_array($result)) {
            return;
        }

        $limit = is_int($result['limit'] ?? null) ? $result['limit'] : 0;
        $remaining = is_int($result['remaining'] ?? null) ? $result['remaining'] : 0;
        $reset = is_int($result['reset'] ?? null) ? $result['reset'] : 0;

        $headers = $event->getResponse()->headers;
        $headers->set('X-RateLimit-Limit', (string) $limit);
        $headers->set('X-RateLimit-Remaining', (string) $remaining);
        $headers->set('X-RateLimit-Reset', (string) $reset);
    }

    /**
     * Règle appliquée à la requête : « api_key » si l'en-tête X-API-Key
     * est valide, sinon « anonymous ».
     */
    private function ruleNameFor(Request $request): string
    {
        $apiKey = $request->headers->get('X-API-Key');

        return is_string($apiKey) && $apiKey !== '' && $this->apiKeys->isValid($apiKey)
            ? 'api_key'
            : 'anonymous';
    }

    /**
     * Identifiant du client pour la clé de comptage : l'IP pour les
     * requêtes anonymes, la clé masquée (jamais la clé en clair) pour
     * les requêtes authentifiées par X-API-Key.
     */
    private function identifierFor(Request $request, string $ruleName): string
    {
        if ($ruleName === 'api_key') {
            $apiKey = (string) $request->headers->get('X-API-Key');

            return ApiKeyPool::mask($apiKey);
        }

        return $request->getClientIp() ?? 'unknown';
    }
}
