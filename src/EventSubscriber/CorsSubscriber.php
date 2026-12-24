<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\CorsConfig;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * CORS (opt-in, déclaratif — voir CorsConfig).
 *
 * Aucune configuration → aucun en-tête Access-Control-* (comportement
 * historique préservé). Configuration présente :
 *
 *  - preflight OPTIONS (avec en-tête Origin autorisé) → 204 immédiat avec
 *    Access-Control-Allow-Origin/-Methods/-Headers/-Max-Age ;
 *  - requêtes réelles avec Origin autorisé → en-têtes ajoutés en réponse.
 *
 * L'origine autorisée est toujours renvoyée explicitement (jamais « * » en
 * réponse), ce qui reste compatible avec allow_credentials.
 */
final class CorsSubscriber implements EventSubscriberInterface
{
    private const MAX_AGE = 86400;

    public function __construct(
        private readonly CorsConfig $config,
    ) {
    }

    /** @return array<string, list<array{method: string, priority: int}>> */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => [['onRequest', 64]],
            KernelEvents::RESPONSE => [['onResponse', 0]],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $origin = $request->headers->get('Origin');

        if (!is_string($origin) || !$this->config->allowsOrigin($origin)) {
            return;
        }

        // Preflight : répondre immédiatement, sans passer par le routeur.
        if ($request->getMethod() === Request::METHOD_OPTIONS) {
            $event->setResponse($this->preflight($request, $origin));

            return;
        }

        // Requête réelle : en-têtes ajoutés en réponse (onResponse).
        $request->attributes->set('codesearch.cors', true);
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($event->getRequest()->attributes->get('codesearch.cors') !== true) {
            return;
        }

        $origin = $event->getRequest()->headers->get('Origin');
        if (!is_string($origin)) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $headers->set('Access-Control-Allow-Origin', $origin);
        $headers->set('Vary', 'Origin');

        if ($this->config->allowCredentials()) {
            $headers->set('Access-Control-Allow-Credentials', 'true');
        }
    }

    /**
     * Réponse de preflight CORS (204 No Content).
     */
    private function preflight(Request $request, string $origin): Response
    {
        $methods = $request->headers->get('Access-Control-Request-Method');
        $requestHeaders = $request->headers->get('Access-Control-Request-Headers');

        $allowedHeaders = $this->config->allowedHeaders();
        $allowHeaders = $allowedHeaders !== []
            ? implode(', ', $allowedHeaders)
            : (is_string($requestHeaders) && $requestHeaders !== '' ? $requestHeaders : '*');

        $headers = [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Methods' => is_string($methods) && $methods !== '' ? $methods : 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => $allowHeaders,
            'Access-Control-Max-Age' => (string) self::MAX_AGE,
            'Vary' => 'Origin',
        ];

        if ($this->config->allowCredentials()) {
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }

        return new Response(null, Response::HTTP_NO_CONTENT, $headers);
    }
}
