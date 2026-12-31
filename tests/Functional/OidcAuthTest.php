<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Fake\FakeIdpHttpClient;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * Authentification SSO OIDC (issue #3) — tests fonctionnels avec un FAUX
 * IdP, sans réseau ni vrai provider en CI :
 *
 *  - le service « http_client » est décoré par FakeIdpHttpClient (déclaré
 *    en when@test dans services.yaml) : réponses par URL (discovery, JWKS,
 *    token, userinfo, end session) via MockResponse, tout le reste délégué
 *    au MockHttpClient d'origine ;
 *  - les ID tokens sont signés Ed25519 via sodium (fonctionne localement et
 *    en CI — openssl_pkey_new RSA est cassé localement, Ed25519 non) ;
 *  - la config SSO (providers) vient de var/test-config (isolation
 *    when@test) et des variables OIDC_* de .env.test ;
 *  - le cache de découverte/JWKS est isolé (ArrayAdapter).
 *
 * Couverture : default deny (config off), page /login, démarrage du flux
 * (302 vers le provider + état de session), callback complet (échange de
 * code + signature + userinfo → session établie), accès protégé (groupes /
 * emails), refus d'un token invalide, régression X-API-Key.
 */
final class OidcAuthTest extends WebTestCase
{
    private const ISSUER = 'https://idp.test.local';
    private const CLIENT_ID = 'codesearch-test';
    private const SUB = 'user-sub-123';

    /** @var array<string, string|false> valeurs d'env à restaurer */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['OIDC_ISSUER', 'OIDC_CLIENT_ID', 'OIDC_CLIENT_SECRET', 'ZOEKT_INDEX_BIN', 'CODESEARCH_API_KEYS', 'CODESEARCH_API_KEY'] as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
        }
        putenv('OIDC_ISSUER=' . self::ISSUER);
        putenv('OIDC_CLIENT_ID=' . self::CLIENT_ID);
        putenv('OIDC_CLIENT_SECRET=test-secret');
        putenv('ZOEKT_INDEX_BIN=/bin/true');
        $this->cleanTestConfig();
        FakeIdpHttpClient::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            $value === false ? putenv($key) : putenv($key . '=' . $value);
        }
        $this->cleanTestConfig();
        FakeIdpHttpClient::reset();
        parent::tearDown();
    }

    // ------------------------------------------------------------ default deny

    public function testLoginWithoutProviderConfiguredExplains(): void
    {
        // aucun provider (config fichier vide en test) → page explicative
        $client = self::createClient();
        $client->request('GET', '/login');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString("SSO n'est pas configuré", (string) $client->getResponse()->getContent());
    }

    public function testPublicSearchStaysPublicWithoutProvider(): void
    {
        // back-compat : recherche publique intacte sans SSO configuré
        $client = self::createClient();
        $client->request('GET', '/');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
    }

    public function testWriteApiDefaultDenyWithoutKeysOrProvider(): void
    {
        // ni clé ni provider → 403 (default deny conservé)
        $client = self::createClient();
        $client->request('POST', '/api/repos', [], [], ['CONTENT_TYPE' => 'application/json'], '{"url":"https://github.com/x/y"}');

        $this->assertSame(403, $client->getResponse()->getStatusCode());
    }

    // ------------------------------------------------------------ flux complet

    public function testLoginStartRedirectsToProviderAndStoresSessionState(): void
    {
        $this->writeOidcConfig();
        $client = $this->createIdpClient();

        $client->request('GET', '/oidc/start');
        $response = $client->getResponse();

        $this->assertSame(302, $response->getStatusCode());
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(self::ISSUER . '/authorize?', $location);

        $query = [];
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        /** @var array<string, string> $query */
        $this->assertSame('code', $query['response_type'] ?? null);
        $this->assertSame(self::CLIENT_ID, $query['client_id'] ?? null);
        $this->assertArrayHasKey('state', $query);
        $this->assertArrayHasKey('nonce', $query);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);
        $this->assertStringContainsString('openid', (string) ($query['scope'] ?? ''));

        // l'état de la tentative est en session (préfixe oidc_login)
        $session = $client->getRequest()->getSession();
        $attempts = array_filter(array_keys($session->all()), static fn ($key) => str_contains((string) $key, 'oidc_login') && str_contains((string) $key, 'attempt.'));
        $this->assertCount(1, $attempts);
    }

    public function testFullCallbackEstablishesSession(): void
    {
        $this->writeOidcConfig();
        $client = $this->createIdpClient();

        // 1. démarrage du flux → state + nonce en session
        $client->request('GET', '/oidc/start');
        $location = (string) $client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        /** @var array<string, string> $query */
        $state = (string) ($query['state'] ?? '');
        $nonce = (string) ($query['nonce'] ?? '');

        // 2. le faux IdP signe un ID token portant CE nonce (mutable)
        $fakeIdp = $client->getContainer()->get(FakeIdpHttpClient::class);
        \assert($fakeIdp instanceof FakeIdpHttpClient);
        $fakeIdp->setNonce($nonce);

        // 3. callback avec un code + un ID token signé par le faux IdP
        $client->request('GET', '/oidc/callback', ['state' => $state, 'code' => 'auth-code-123']);

        $this->assertSame(302, $client->getResponse()->getStatusCode(), 'callback doit rediriger après succès');

        // 4. la session porte l'utilisateur OIDC (sub vérifié)
        /** @var \Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface $tokenStorage */
        $tokenStorage = $client->getContainer()->get('security.token_storage');
        $token = $tokenStorage->getToken();
        $this->assertNotNull($token);
        $this->assertInstanceOf(\Symfony\Component\Security\Core\User\OidcUser::class, $token->getUser());
        /** @var \Symfony\Component\Security\Core\User\OidcUser $user */
        $user = $token->getUser();
        $this->assertSame(self::SUB, $user->getUserIdentifier());
        $this->assertSame('alice@test.local', $user->getEmail());
    }

    public function testCallbackWithBadStateFails(): void
    {
        $this->writeOidcConfig();
        $client = $this->createIdpClient();

        // state inconnu (jamais démarré) → échec d'authentification, pas de session
        $client->request('GET', '/oidc/callback', ['state' => 'mauvais-state', 'code' => 'x']);

        // le failure handler redirige vers /login (302) mais aucune session
        // n'est établie : l'utilisateur reste anonyme.
        /** @var \Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface $tokenStorage */
        $tokenStorage = $client->getContainer()->get('security.token_storage');
        $this->assertNull($tokenStorage->getToken());
    }

    public function testGroupAllowlistDeniesNonMember(): void
    {
        $this->writeOidcConfig(['allow_groups' => ['dev']]);
        $client = $this->loginViaFakeIdP(self::createIdpClient());

        // l'utilisateur (groups: ['guest']) n'appartient pas à 'dev' → 403
        $client->request('GET', '/repos');
        $this->assertSame(403, $client->getResponse()->getStatusCode());
    }

    public function testGroupAllowlistAllowsMember(): void
    {
        $this->writeOidcConfig(['allow_groups' => ['guest']]);
        $client = $this->loginViaFakeIdP(self::createIdpClient());

        $client->request('GET', '/repos');
        $this->assertSame(200, $client->getResponse()->getStatusCode());
    }

    public function testEmailFallbackAllows(): void
    {
        $this->writeOidcConfig(['allow_emails' => ['alice@test.local']]);
        $client = $this->loginViaFakeIdP(self::createIdpClient());

        $client->request('GET', '/repos');
        $this->assertSame(200, $client->getResponse()->getStatusCode());
    }

    // ------------------------------------------------------------ Bearer API

    /**
     * Token d'accès Bearer émis par le FAUX IdP (endpoint /token, JWT signé
     * Ed25519 — même clé que son JWKS) avec les claims donnés.
     *
     * @param array<string, mixed> $claims
     */
    private function accessTokenFromFakeIdP(array $claims): string
    {
        // les claims du test sont injectés dans le faux IdP AVANT la création
        // (configure() est statique) ; POST direct sur /token (MockHttpClient) :
        // aucun flux OIDC ni kernel nécessaire — juste le JWT signé. iat/exp
        // sont ajoutés par défaut (le verifier exige une expiry).
        $claims += [
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'iat' => time(),
            'exp' => time() + 3600,
        ];
        FakeIdpHttpClient::configure(claims: $claims);

        $fakeIdp = new FakeIdpHttpClient(new MockHttpClient());

        $response = $fakeIdp->request('POST', self::ISSUER . '/token');

        $payload = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return (string) $payload['access_token'];
    }

    public function testWriteApiAcceptsValidBearerToken(): void
    {
        $this->writeOidcConfig();
        $token = $this->accessTokenFromFakeIdP([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => self::SUB,
            'scope' => 'openid profile',
        ]);
        $client = self::createClient();

        $client->request('POST', '/api/repos', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ], '{"url":"pas-une-url"}');

        // token accepté → traitement (400 URL invalide), jamais 401/403
        $this->assertSame(400, $client->getResponse()->getStatusCode(), 'corps: ' . $client->getResponse()->getContent());
    }

    public function testWriteApiRejectsInvalidBearerToken(): void
    {
        $this->writeOidcConfig();
        $client = self::createClient();

        $client->request('POST', '/api/repos', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer token-invalide',
        ], '{"url":"https://github.com/x/y"}');

        $this->assertSame(401, $client->getResponse()->getStatusCode());
    }

    public function testWriteApiRejectsBearerWithWriteScope(): void
    {
        $this->writeOidcConfig();
        $token = $this->accessTokenFromFakeIdP([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => self::SUB,
            'scope' => 'openid repos:write',
        ]);
        $client = self::createClient();

        // scope d'écriture → refusé (lecture seule imposée par l'issue #3) ;
        // URL invalide : si le token était accepté, on verrait 400 (traitement)
        // au lieu de 401 (refus d'authentification).
        $client->request('POST', '/api/repos', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ], '{"url":"pas-une-url"}');

        $this->assertSame(401, $client->getResponse()->getStatusCode());
    }

    public function testWriteApiXApiKeyStillWorks(): void
    {
        // régression : la clé d'API existante continue de fonctionner
        putenv('CODESEARCH_API_KEYS=ck_test_abc123');
        $this->writeOidcConfig();
        $client = self::createClient();

        $client->request('POST', '/api/repos', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_API_KEY' => 'ck_test_abc123',
        ], '{"url":"pas-une-url"}');

        $this->assertSame(400, $client->getResponse()->getStatusCode(), 'clé valide → traitement (400 URL invalide), jamais 401');
    }

    // ------------------------------------------------------------ helpers

    /**
     * Client avec le faux IdP branché : http_client décoré par
     * FakeIdpHttpClient (quand OIDC_ISSUER est défini) + cache de
     * découverte isolé (ArrayAdapter). Le faux IdP est configuré avec le
     * provider de test.
     */
    private function createIdpClient(): KernelBrowser
    {
        FakeIdpHttpClient::configure(
            issuer: self::ISSUER,
            clientId: self::CLIENT_ID,
            sub: self::SUB,
            email: 'alice@test.local',
            groups: ['guest'],
        );

        return self::createClient();
    }

    /**
     * Connexion complète via le faux IdP : démarrage + callback. Renvoie le
     * client avec la session établie.
     */
    private function loginViaFakeIdP(KernelBrowser $client): KernelBrowser
    {
        $client->request('GET', '/oidc/start');
        $location = (string) $client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        /** @var array<string, string> $query */
        $state = (string) ($query['state'] ?? '');
        $nonce = (string) ($query['nonce'] ?? '');

        $fakeIdp = $client->getContainer()->get(FakeIdpHttpClient::class);
        \assert($fakeIdp instanceof FakeIdpHttpClient);
        $fakeIdp->setNonce($nonce);

        $client->request('GET', '/oidc/callback', ['state' => $state, 'code' => 'auth-code-123']);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        /** @var \Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface $tokenStorage */
        $tokenStorage = $client->getContainer()->get('security.token_storage');
        $token = $tokenStorage->getToken();
        $this->assertNotNull($token);
        $this->assertInstanceOf(\Symfony\Component\Security\Core\User\OidcUser::class, $token->getUser());

        return $client;
    }

    /**
     * Écrit la config SSO de test (provider) + auth.php optionnel dans
     * var/test-config (isolation when@test).
     *
     * @param array<string, mixed> $auth
     */
    private function writeOidcConfig(array $auth = []): void
    {
        $dir = \dirname(__DIR__, 2) . '/var/test-config/config';
        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }

        file_put_contents($dir . '/oidc.php', '<' . '?php return ' . var_export([
            'test' => [
                'issuer' => self::ISSUER,
                'client_id' => self::CLIENT_ID,
                'display_name' => 'Faux IdP',
            ],
        ], true) . ';');

        file_put_contents($dir . '/auth.php', '<' . '?php return ' . var_export($auth, true) . ';');
    }

    private function cleanTestConfig(): void
    {
        $dir = \dirname(__DIR__, 2) . '/var/test-config/config';
        foreach (['oidc.php', 'auth.php'] as $file) {
            if (is_file($dir . '/' . $file)) {
                @unlink($dir . '/' . $file);
            }
        }
    }
}