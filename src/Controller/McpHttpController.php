<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\McpHttpConfig;
use App\Service\McpServer;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Transport MCP HTTP (« Streamable HTTP », sous-ensemble stateless).
 *
 * POST /mcp accepte une requête JSON-RPC 2.0 (un objet) et répond en
 * `application/json` (une réponse par requête — pas de flux SSE, pas de
 * session `Mcp-Session-Id`, par design : l'app reste sans état, ADR D-019).
 *
 * Auth opt-in / default deny (même philosophie que l'API d'écriture, D-016) :
 *  - aucune clé configurée (config/mcp-http.php vide + pas d'env) → 403 ;
 *  - en-tête X-API-Key absent → 401 ; clé invalide → 401 (jamais loguée).
 *
 * Particularités du transport HTTP vs stdio :
 *  - le batch JSON-RPC est refusé (spec MCP 2025-06-18 l'a supprimé) →
 *    erreur JSON-RPC -32600 dans une réponse 200 (convention JSON-RPC) ;
 *  - GET /mcp (ouverture de flux SSE) → 405 + Allow (flux non supportés) ;
 *  - DELETE /mcp (fermeture de session) → 405 (pas de session).
 */
final class McpHttpController
{
    #[Route('/mcp', name: 'mcp_http', methods: ['POST'])]
    public function handle(Request $request, McpServer $server, McpHttpConfig $keys, LoggerInterface $logger): Response
    {
        $denied = $this->authenticate($request, $keys, $logger);
        if ($denied !== null) {
            return $denied;
        }

        $raw = (string) $request->getContent();
        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            // Corps invalide : erreur JSON-RPC standard (pas une 400 HTTP —
            // le protocole JSON-RPC porte ses erreurs dans la réponse 200).
            return $this->protocolError(McpServer::ERR_PARSE, 'Parse error');
        }

        // allowBatch = false : spec MCP 2025-06-18, plus de batch sur ce
        // transport — un tableau JSON non vide est une « requête invalide »
        // (-32600). Garde explicite : handle() verrait un tableau comme sur
        // le stdio (back-compat), d'où ce refus en amont.
        if ($this->isJsonList($decoded)) {
            return $this->protocolError(McpServer::ERR_INVALID, 'Batch requests are not supported on this transport');
        }

        // Notification (pas d'« id ») : aucune réponse attendue → 202 sans corps.
        if (!array_key_exists('id', $decoded)) {
            $server->handle($raw, allowBatch: false);

            return new Response('', 202);
        }

        $response = $server->handle($raw, allowBatch: false);
        if ($response === null) {
            return new Response('', 202);
        }

        // McpServer::handle renvoie une chaîne JSON (conception stdio : une
        // ligne par réponse) ; sur ce transport on la repasse en données
        // structurées pour JsonResponse (sinon elle serait échappée en string).
        $decoded = json_decode($response, true);

        return new JsonResponse(is_array($decoded) ? $decoded : $response, 200);
    }

    #[Route('/mcp', name: 'mcp_http_stream', methods: ['GET'])]
    public function stream(): Response
    {
        // Pas de flux SSE : le transport est stateless (une réponse par
        // requête), donc pas de canal serveur → client persistent.
        return $this->methodNotAllowed();
    }

    #[Route('/mcp', name: 'mcp_http_session', methods: ['DELETE'])]
    public function session(): Response
    {
        // Pas de session MCP (Mcp-Session-Id) : rien à fermer.
        return $this->methodNotAllowed();
    }

    // ---------------------------------------------------------------- interne

    /**
     * Authentification X-API-Key : null si OK, sinon la réponse 403/401.
     * Default deny : aucune clé configurée → 403. La clé n'est jamais loguée.
     */
    private function authenticate(Request $request, McpHttpConfig $keys, LoggerInterface $logger): ?JsonResponse
    {
        if (!$keys->configured()) {
            return $this->json([
                'ok' => false,
                'error' => "Transport MCP HTTP désactivé : aucune clé configurée (config/mcp-http.php ou variable MCP_HTTP_KEYS)",
            ], 403);
        }

        $provided = (string) $request->headers->get('X-API-Key', '');
        if ($provided === '') {
            return $this->json(['ok' => false, 'error' => 'en-tête X-API-Key requis'], 401);
        }

        if (!$keys->isValid($provided)) {
            $logger->warning('MCP HTTP : clé invalide', ['key' => McpHttpConfig::mask($provided)]);

            return $this->json(['ok' => false, 'error' => 'clé API invalide'], 401);
        }

        return null;
    }

    private function methodNotAllowed(): Response
    {
        return new Response(
            '',
            405,
            ['Allow' => 'POST, DELETE', 'Content-Type' => 'text/plain'],
        );
    }

    /**
     * Le corps décodé est-il une liste JSON (batch JSON-RPC) ?
     *
     * @param array<array-key, mixed> $value
     */
    private function isJsonList(array $value): bool
    {
        return $value !== [] && array_is_list($value);
    }

    /**
     * Erreur JSON-RPC enveloppée dans une réponse HTTP 200 (la erreur fait
     * partie du protocole, pas du transport).
     */
    private function protocolError(int $code, string $message): JsonResponse
    {
        // McpServer::handle ne sait pas produire cette erreur directement ;
        // on construit la même enveloppe ici (codes partagés via constantes).
        $payload = ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $message]];

        return new JsonResponse($payload, 200);
    }

    /** @param array<array-key, mixed> $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status);
    }
}