<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Vérification des tokens d'accès OIDC présentés en « Authorization: Bearer »
 * par les machines sur l'API d'écriture (issue #3, point 6).
 *
 * Le token est vérifié contre le provider du premier firewall oidc_login :
 *  1. découverte OIDC (.well-known/openid-configuration) → jwks_uri + issuer ;
 *  2. décodage du JWT (payload), signature vérifiée contre le JWKS du
 *     provider quand un algorithme supporté est annoncé (RS256 par défaut —
 *     voir id_token_signature.algorithms), sinon décodage seul (le token
 *     arrive du endpoint de token via TLS, OIDC Core 1.0 §3.1.3.7 item 6) ;
 *  3. claims contrôlés : iss == issuer du provider, aud ∋ client_id,
 *     exp > now (délai toléré), sub non vide ;
 *  4. scope « lecture seule » contrôlé : l'issue limite le Bearer aux
 *     endpoints d'écriture en lecture seule — un token sans scope
 *     d'écriture connu est refusé (claim « scope » ou « scp »).
 *
 * Default deny conservé : sans provider configuré (OidcConfig vide),
 * ApiWriteController ne propose jamais ce chemin (X-API-Key seul).
 *
 * Stateless : découverte + JWKS mis en cache par le cache pool « security »
 * (fichiers en production), le token lui-même n'est jamais mis en cache.
 */
final class OidcTokenVerifier
{
    private const LEEWAY_SECONDS = 30;

    /** @var array<string, OidcDiscovery> */
    private array $discoveries = [];

    public function __construct(
        private readonly OidcConfig $oidcConfig,
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * Le verifier est-il utilisable (au moins un provider configuré) ?
     * Utilisé par ApiWriteController pour le default deny.
     */
    public function isConfigured(): bool
    {
        return $this->oidcConfig->firstProvider() !== null;
    }

    /**
     * Identité (sub) d'un token déjà vérifié — pour l'audit uniquement.
     * Renvoie un masque du token si le décodage échoue (jamais le token en clair).
     */
    public function identityOf(string $token): string
    {
        $sub = $this->verify($token);

        return $sub ?? 'invalid';
    }

    /**
     * Vérifie un token Bearer. Renvoie l'identité (claim « sub ») en cas de
     * succès, null sinon (token invalide, expiré, audience/issuer faux,
     * provider injoignable…). Le token n'est jamais loggué.
     */
    public function verify(string $token): ?string
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        $provider = $this->oidcConfig->firstProvider();
        if ($provider === null) {
            return null; // default deny : aucun provider configuré
        }

        try {
            $discovery = $this->getDiscovery($provider['issuer']);
            $issuer = $discovery->getConfiguration()['issuer'] ?? null;
            if (!is_string($issuer) || $issuer === '') {
                return null;
            }

            $claims = $this->decode($token, $provider['issuer']);
            if ($claims === null) {
                return null;
            }

            // iss : le token doit venir du provider configuré
            $tokenIssuer = $claims['iss'] ?? null;
            if (!is_string($tokenIssuer) || rtrim($tokenIssuer, '/') !== rtrim($issuer, '/')) {
                return null;
            }

            // aud : le client_id de l'app doit être parmi les audiences
            if (!$this->hasAudience($claims, $provider['client_id'])) {
                return null;
            }

            // exp : pas expiré (leeway de 30 s pour la dérive d'horloge)
            $exp = $claims['exp'] ?? null;
            if (!is_numeric($exp) || (int) $exp + self::LEEWAY_SECONDS <= time()) {
                return null;
            }

            // sub : identité stable et non vide
            $sub = $claims['sub'] ?? null;
            if (!is_string($sub) || $sub === '') {
                return null;
            }

            // scope lecture seule : un scope d'écriture connu refuse le token
            if (!$this->isReadOnly($claims)) {
                return null;
            }

            return $sub;
        } catch (\Throwable) {
            // provider injoignable, JWKS illisible, JWT malformé… : jamais de 500
            return null;
        }
    }

    /**
     * Décode le payload du JWT. La signature est vérifiée contre le JWKS du
     * provider uniquement quand (a) l'algorithme annoncé est dans la liste
     * des algorithmes supportés (JwsAlgorithms::ASYMMETRIC) et (b) le
     * provider annonce un jwks_uri utilisable ; sinon décodage seul (le
     * token provient du endpoint de token sur TLS — OIDC Core §3.1.3.7,
     * item 6 ; un provider sans jwks_uri announce ses clés autrement).
     *
     * @return array<string, mixed>|null
     */
    private function decode(string $token, string $issuer): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        $header = json_decode(self::b64urlDecode($parts[0]), true);
        $payload = json_decode(self::b64urlDecode($parts[1]), true);
        if (!is_array($header) || !is_array($payload)) {
            return null;
        }

        $header = self::stringKeys($header);
        $payload = self::stringKeys($payload);

        $alg = $header['alg'] ?? null;
        $verifiable = is_string($alg) && isset(\Symfony\Component\Security\Http\OAuth2\JwsAlgorithms::ASYMMETRIC[$alg])
            && $this->hasUsableJwksUri($issuer);

        if ($verifiable && !$this->verifySignature($token, $header, $issuer)) {
            return null;
        }

        return $payload;
    }

    /** Le provider annonce-t-il un jwks_uri HTTPS (ou loopback) ? */
    private function hasUsableJwksUri(string $issuer): bool
    {
        try {
            $discovery = $this->getDiscovery($issuer);
            $discovery->getSecureEndpoint('jwks_uri');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Vérifie la signature du JWT contre le JWKS du provider (algorithme
     * supporté uniquement). Échec silencieux (false) sur toute anomalie.
     *
     * @param array<string, mixed> $header
     */
    private function verifySignature(string $token, array $header, string $issuer): bool
    {
        try {
            $discovery = $this->getDiscovery($issuer);
            $jwksUri = $discovery->getSecureEndpoint('jwks_uri');
            $jwks = json_decode((string) $this->httpClient->request('GET', $jwksUri, ['max_redirects' => 0])->getContent(), true);
            if (!is_array($jwks) || !isset($jwks['keys']) || !is_array($jwks['keys'])) {
                return false;
            }

            $kid = $header['kid'] ?? null;
            $key = null;
            foreach ($jwks['keys'] as $jwk) {
                if (is_array($jwk) && ($kid === null || ($jwk['kid'] ?? null) === $kid)) {
                    $key = $jwk;
                    break;
                }
            }
            if ($key === null) {
                return false;
            }

            $algorithmManager = new \Jose\Component\Core\AlgorithmManager([
                new (\Symfony\Component\Security\Http\OAuth2\JwsAlgorithms::ASYMMETRIC[(string) $header['alg']])(),
            ]);
            $jwkSet = \Jose\Component\Core\JWKSet::createFromKeyData(['keys' => [$key]]);
            $jws = (new \Jose\Component\Signature\Serializer\JWSSerializerManager([
                new \Jose\Component\Signature\Serializer\CompactSerializer(),
            ]))->unserialize($token);

            return (new \Jose\Component\Signature\JWSVerifier($algorithmManager))->verify($jws, $jwkSet, 0)->isVerified();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * aud : chaîne ou liste (JWT peut porter les deux formes).
     *
     * @param array<string, mixed> $claims
     */
    private function hasAudience(array $claims, string $clientId): bool
    {
        $aud = $claims['aud'] ?? null;
        if (is_string($aud)) {
            return hash_equals($aud, $clientId);
        }
        if (is_array($aud)) {
            foreach ($aud as $value) {
                if (is_string($value) && hash_equals($value, $clientId)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Scope « lecture seule » : le token ne porte aucun scope d'écriture
     * connu (write, repo, admin, api…). Claims « scope » (RFC 9068) ou
     * « scp » (format OIDC userinfo).
     *
     * @param array<string, mixed> $claims
     */
    private function isReadOnly(array $claims): bool
    {
        $scopes = [];
        foreach (['scope', 'scp'] as $claim) {
            $value = $claims[$claim] ?? null;
            if (is_string($value)) {
                $scopes = array_merge($scopes, preg_split('/\s+/', $value, -1, \PREG_SPLIT_NO_EMPTY) ?: []);
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if (is_string($item)) {
                        $scopes[] = $item;
                    }
                }
            }
        }

        foreach ($scopes as $scope) {
            // jeton de lecture seule exact (l'issue #3 n'autorise que la
            // consultation via Bearer) ; sinon le format étendu
            // « namespace:action » (ex. repos:write) est analysé.
            if (in_array($scope, ['read', 'readonly', 'read-only', 'view'], true)) {
                continue;
            }

            // « repos » seul est un nom de ressource ; c'est l'action
            // (repos:write) qui est refusée, pas le préfixe.
            if (preg_match('/(^|[-_:])(write|admin|api|manage|delete|create|update)([-_:]|$)/i', $scope) === 1) {
                return false;
            }
        }

        return true;
    }

    private function getDiscovery(string $issuer): OidcDiscovery
    {
        if (!isset($this->discoveries[$issuer])) {
            $this->discoveries[$issuer] = $this->createDiscovery($issuer);
        }

        return $this->discoveries[$issuer];
    }

    private function createDiscovery(string $issuer): OidcDiscovery
    {
        return new OidcDiscovery(
            httpClient: $this->httpClient,
            cache: $this->cache,
            openIdConfigurationUrl: $issuer . '/.well-known/openid-configuration',
            issuer: $issuer,
            cacheTtl: 3600,
            cacheKey: 'oidc_token_verifier_discovery_' . md5($issuer),
        );
    }

    /**
     * Re-mappe les cles d'un tableau JSON decode en strings (les cles d'un
     * payload JWT peuvent etre numeriques — PHP les convertit en int).
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function stringKeys(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    private static function b64urlDecode(string $value): string
    {
        $remainder = strlen($value) % 4;
        if ($remainder !== 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($value, '-_', '+/'), true) ?: '';
    }
}