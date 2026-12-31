<?php

declare(strict_types=1);

namespace App\Tests\Fake;

use App\Tests\OidcTestKeys;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Signature\Algorithm\Ed25519;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Faux IdP OIDC pour les tests fonctionnels (issue #3) — aucune réseau :
 * le service « http_client » est décoré par ce intercepteur (déclaré en
 * when@test dans services.yaml) qui répond aux URLs du provider de test
 * (discovery, JWKS, token, userinfo, end_session) avec des MockResponse,
 * puis délègue tout le reste au client sous-jacent.
 *
 * La configuration est STATIQUE et mutable (configure()) : le test écrit
 * var/test-config/oidc.php (providers) + auth.php, démarre le flux, lit le
 * nonce de la requête d'autorisation, l'injecte ici (le token endpoint
 * signe alors un ID token portant ce nonce), puis déclenche le callback —
 * sans recréer le client (la session serait perdue).
 *
 * Les requêtes sont enregistrées (requests()) pour vérification.
 */
final class FakeIdpHttpClient implements HttpClientInterface
{
    private const KID = 'test-key';

    /** @var list<array{method: string, url: string, body: array<string, mixed>}> */
    public array $requests = [];

    private MockHttpClient $mockClient;

    private static string $issuer = 'https://idp.test.local';
    private static string $clientId = 'codesearch-test';
    private static string $sub = 'user-sub-123';
    private static string $email = 'alice@test.local';

    /** @var list<string> */
    private static array $groups = ['guest'];

    private static string $nonce = '';

    /** @var array<string, mixed>|null */
    private static ?array $claims = null;
    private static string $accessToken = 'fake-access-token';
    private static bool $configured = false;

    public function __construct(
        private readonly HttpClientInterface $inner,
    ) {
        $this->mockClient = new MockHttpClient();
    }

    /**
     * Configure le faux IdP (appelé par les tests avant le flux). Les
     * valeurs par défaut couvrent le scénario nominal ; configure() permet
     * d'ajuster sub/email/groups/scope avant chaque test.
     *
     * @param array<string, mixed>|null $claims claims du token d'accès Bearer
     *        (null : le token porte sub + scope « lecture seule » par défaut)
     */
    public static function configure(
        string $issuer = 'https://idp.test.local',
        string $clientId = 'codesearch-test',
        string $sub = 'user-sub-123',
        string $email = 'alice@test.local',
        array $groups = ['guest'],
        string $nonce = '',
        string $accessToken = 'fake-access-token',
        ?array $claims = null,
    ): void {
        self::$issuer = $issuer;
        self::$clientId = $clientId;
        self::$sub = $sub;
        self::$email = $email;
        self::$groups = $groups;
        self::$nonce = $nonce;
        self::$accessToken = $accessToken;
        self::$claims = $claims;
        self::$configured = true;
    }

    public static function reset(): void
    {
        // NB : le nonce et la config NE sont PAS réinitialisés ici : le
        // ServicesResetter Symfony appelle reset() sur tous les services
        // ResetInterface entre chaque requête en test — réinitialiser le
        // nonce ici tuerait le flux entre /oidc/start et /oidc/callback.
        // Les tests appellent reset() manuellement dans setUp/tearDown.
        self::$configured = false;
        self::$accessToken = 'fake-access-token';
    }

    public function setNonce(string $nonce): void
    {
        self::$nonce = $nonce;
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $body = is_array($options['body'] ?? null) ? $options['body'] : [];
        $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body];

        $path = parse_url($url, \PHP_URL_PATH) ?: $url;

        // 1. discovery
        if (str_ends_with($path, '/.well-known/openid-configuration')) {
            return $this->mock(json_encode([
                'issuer' => self::$issuer,
                'authorization_endpoint' => self::$issuer . '/authorize',
                'token_endpoint' => self::$issuer . '/token',
                'userinfo_endpoint' => self::$issuer . '/userinfo',
                'jwks_uri' => self::$issuer . '/jwks',
                'end_session_endpoint' => self::$issuer . '/logout',
                'response_types_supported' => ['code'],
                'subject_types_supported' => ['public'],
                'id_token_signing_alg_values_supported' => ['RS256', 'Ed25519'],
                'scopes_supported' => ['openid', 'profile', 'email', 'groups'],
                'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
            ], \JSON_THROW_ON_ERROR));
        }

        // 2. JWKS (clés de signature du faux IdP)
        if (str_ends_with($path, '/jwks')) {
            return $this->mock(self::jwksJson());
        }

        // 3. token endpoint (échange du code)
        if (str_ends_with($path, '/token')) {
            return $this->mock(json_encode([
                'access_token' => self::buildAccessToken(),
                'token_type' => 'Bearer',
                'expires_in' => 3600,
                'id_token' => self::buildIdToken(),
            ], \JSON_THROW_ON_ERROR));
        }

        // 4. userinfo
        if (str_ends_with($path, '/userinfo')) {
            return $this->mock(json_encode([
                'sub' => self::$sub,
                'email' => self::$email,
                'groups' => self::$groups,
            ], \JSON_THROW_ON_ERROR));
        }

        // 5. end session (RP-initiated logout) — juste un 200 vide
        if (str_ends_with($path, '/logout')) {
            return $this->mock('');
        }

        // tout le reste : délégation au client sous-jacent (MockHttpClient)
        return $this->inner->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        // MockResponse émis par fromRequest() : on délègue au MockHttpClient
        // interne qui sait les consommer (ResponseStreamInterface correct).
        // Pour les autres réponses, on délègue au client sous-jacent.
        if ($responses instanceof ResponseInterface && !$responses instanceof \Traversable) {
            $responses = [$responses];
        }

        return $this->mockClient->stream($responses, $timeout);
    }

    public function withOptions(array $options): static
    {
        $clone = new self($this->inner->withOptions($options));
        $clone->requests = $this->requests;

        return $clone;
    }

    /** ID token signé Ed25519 (sodium — openssl RSA est cassé localement). */
    private static function buildIdToken(): string
    {
        $claims = [
            'iss' => self::$issuer,
            'aud' => self::$clientId,
            'sub' => self::$sub,
            'email' => self::$email,
            'groups' => self::$groups,
            'iat' => time(),
            'exp' => time() + 3600,
        ];
        if (self::$nonce !== '') {
            $claims['nonce'] = self::$nonce;
        }

        return self::signJwt($claims);
    }

    /**
     * Token d'accès Bearer : JWT signé Ed25519 (même clé que le JWKS) avec
     * les claims configurés (configure(claims: ...)) — par défaut sub +
     * scope lecture seule. OidcTokenVerifier vérifie la signature contre
     * le JWKS du faux IdP quand l'alg est supporté.
     */
    private static function buildAccessToken(): string
    {
        $claims = self::$claims ?? [
            'iss' => self::$issuer,
            'aud' => self::$clientId,
            'sub' => self::$sub,
            'scope' => 'openid profile',
            'iat' => time(),
            'exp' => time() + 3600,
        ];

        return self::signJwt($claims);
    }

    /** @param array<string, mixed> $claims */
    private static function signJwt(array $claims): string
    {
        $payload = json_encode($claims, \JSON_THROW_ON_ERROR);
        $key = OidcTestKeys::signingKey();

        $jws = (new JWSBuilder(new AlgorithmManager([new Ed25519()])))
            ->withPayload($payload)
            ->addSignature($key, ['alg' => 'Ed25519', 'kid' => self::KID])
            ->build();

        return (new CompactSerializer())->serialize($jws);
    }

    private static function jwksJson(): string
    {
        $key = OidcTestKeys::signingKey()->toPublic()->all();
        $key['kid'] = self::KID;

        return json_encode(['keys' => [$key]], \JSON_THROW_ON_ERROR);
    }

    private function mock(string $body): ResponseInterface
    {
        // MockResponse doit être émis par MockHttpClient (id requis pour
        // le traitement asynchrone). On utilise fromRequest() qui fait
        // exactement ce travail.
        return MockResponse::fromRequest('GET', 'https://mock.local/', [], new MockResponse($body, ['http_code' => 200]));
    }
}