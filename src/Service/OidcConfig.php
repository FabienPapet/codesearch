<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Providers OIDC configurés (authentification SSO, issue #3).
 *
 * Deux sources de configuration, fusionnées (même pattern que ApiKeyPool) :
 *
 *  1. config/oidc.php          (template versionné, vide par défaut)
 *  2. config/oidc.local.php    (gitignoré, providers réels)
 *
 * Structure d'un fichier :
 *
 *     return [
 *         'keycloak' => [
 *             'issuer'       => 'https://id.example.com/realms/main',
 *             'client_id'    => 'codesearch',
 *             'display_name' => 'Keycloak (pro)',   // optionnel
 *         ],
 *     ];
 *
 * Le client_secret est lu EXCLUSIVEMENT depuis l'environnement :
 * OIDC_<PROVIDER>_SECRET (OIDC_KEYCLOAK_SECRET, ...) — jamais dans un
 * fichier versionnable (même discipline que les secrets de webhooks).
 *
 * Default deny : si providers() est vide (aucun provider configuré), la
 * page /login explique que le SSO n'est pas configuré et les routes
 * gardées refusent l'accès (même philosophie que webhooks/API keys).
 *
 * Stateless : lecture à chaque appel (fichiers minuscules, aucune mise en
 * cache — la config fichier reste la source de vérité à chaud).
 */
final class OidcConfig
{
    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    /**
     * Tous les providers configurés, normalisés :
     * ['key' => ['issuer', 'client_id', 'display_name']] (clés dedoublonnées,
     * entrées sans issuer ni client_id ignorées, secret jamais inclus).
     *
     * @return array<string, array{issuer: string, client_id: string, display_name: string}>
     */
    public function providers(): array
    {
        $providers = [];

        foreach ($this->configFiles() as $file) {
            $config = $this->readConfig($file);
            foreach ($config as $key => $entry) {
                if (trim((string) $key) === '') {
                    continue;
                }
                $key = strtolower(trim((string) $key));
                if (isset($providers[$key])) {
                    continue; // la source versionnée fait foi
                }
                $normalized = $this->normalizeEntry(is_array($entry) ? $entry : []);
                if ($normalized !== null) {
                    $providers[$key] = $normalized;
                }
            }
        }

        return $providers;
    }

    /**
     * Le premier provider configuré (ou null) — utilisé pour la config du
     * firewall « main », qui n'héberge qu'un seul oidc_login.
     *
     * @return array{key: string, issuer: string, client_id: string, display_name: string}|null
     */
    public function firstProvider(): ?array
    {
        foreach ($this->providers() as $key => $provider) {
            return ['key' => $key] + $provider;
        }

        return null;
    }

    public function isConfigured(): bool
    {
        return $this->providers() !== [];
    }

    /**
     * Client secret d'un provider, lu uniquement dans l'environnement
     * (OIDC_<PROVIDER>_SECRET), '' si absent (→ default deny côté firewall).
     */
    public function clientSecret(string $key): string
    {
        $env = getenv('OIDC_' . strtoupper(trim($key)) . '_SECRET');

        return is_string($env) ? trim($env) : '';
    }

    /**
     * Masque un identifiant pour les logs : seuls 4 caractères finissent
     * visibles (même convention que ApiKeyPool::mask / app:doctor).
     */
    public static function mask(string $value): string
    {
        $length = strlen($value);

        return $length > 4 ? '…' . substr($value, -4) : '…';
    }

    /** @return list<string> */
    private function configFiles(): array
    {
        return [
            $this->projectDir . '/config/oidc.php',
            $this->projectDir . '/config/oidc.local.php',
        ];
    }

    /**
     * Lecture tolérante : le fichier doit retourner un tableau de tableaux.
     *
     * @return array<string, mixed>
     */
    private function readConfig(string $file): array
    {
        if (!is_readable($file)) {
            return [];
        }

        $config = require $file;

        return is_array($config) ? $config : [];
    }

    /**
     * Normalise une entrée provider : issuer + client_id requis (chaînes non
     * vides, trimées), display_name optionnel (défaut : la clé elle-même).
     *
     * @param array<array-key, mixed> $entry
     *
     * @return array{issuer: string, client_id: string, display_name: string}|null
     */
    private function normalizeEntry(array $entry): ?array
    {
        $issuer = $entry['issuer'] ?? null;
        $clientId = $entry['client_id'] ?? null;

        if (!is_string($issuer) || trim($issuer) === '' || !is_string($clientId) || trim($clientId) === '') {
            return null;
        }

        $displayName = $entry['display_name'] ?? null;

        return [
            'issuer' => trim($issuer),
            'client_id' => trim($clientId),
            'display_name' => is_string($displayName) && trim($displayName) !== '' ? trim($displayName) : '',
        ];
    }
}