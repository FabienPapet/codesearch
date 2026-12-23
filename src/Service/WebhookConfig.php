<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Secrets d'authentification des webhooks entrants (GitHub / GitLab).
 *
 * Deux sources de configuration, fusionnées (même pattern que TokenPool) :
 *
 *  1. config/webhooks.php          (template versionné, vide par défaut)
 *  2. config/webhooks.local.php    (gitignoré, secrets réels)
 *
 * Structure d'un fichier :
 *
 *     return [
 *         'github' => ['secret' => 'hmac-shared-secret'],
 *         'gitlab' => ['token'  => 'gitlab-webhook-token'],
 *     ];
 *
 * Les secrets peuvent aussi venir des variables d'environnement
 * WEBHOOK_<PROVIDER>_SECRET / WEBHOOK_<PROVIDER>_TOKEN (WEBHOOK_GITHUB_SECRET,
 * WEBHOOK_GITLAB_TOKEN, ...) — pratique en conteneur / CI.
 *
 * Default deny : si secretFor() renvoie '' (rien de configuré), le endpoint
 * webhook doit répondre 403 — on ne traite jamais un push non authentifié.
 *
 * Stateless : lecture à chaque appel (fichiers minuscules, aucune mise en
 * cache — la config fichier reste la source de vérité à chaud).
 */
final class WebhookConfig
{
    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    /**
     * Secret (GitHub) ou token (GitLab) configuré pour un provider, '' si
     * aucun n'est défini (→ le endpoint doit répondre 403).
     */
    public function secretFor(string $provider): string
    {
        $provider = strtolower(trim($provider));
        if ($provider === '') {
            return '';
        }

        $candidates = [];

        // 1. Fichiers de configuration (source versionnée puis variante locale).
        foreach ($this->configFiles() as $file) {
            $value = $this->readCredential($file, $provider);
            if ($value !== '') {
                $candidates[] = $value;
            }
        }

        // 2. Variables d'environnement : WEBHOOK_<PROVIDER>_SECRET puis
        //    WEBHOOK_<PROVIDER>_TOKEN (le secret fait foi en premier).
        $upper = strtoupper($provider);
        foreach (['WEBHOOK_' . $upper . '_SECRET', 'WEBHOOK_' . $upper . '_TOKEN'] as $envKey) {
            $value = getenv($envKey);
            if (is_string($value) && trim($value) !== '') {
                $candidates[] = trim($value);
            }
        }

        return $candidates === [] ? '' : $candidates[0];
    }

    /**
     * Vérifie la signature HMAC d'un webhook GitHub (X-Hub-Signature-256,
     * format « sha256=<hex> ») sur le corps BRUT de la requête, en temps
     * constant (hash_equals).
     */
    public function verifyGithubSignature(string $rawBody, string $headerValue, string $secret): bool
    {
        if ($secret === '' || !str_starts_with($headerValue, 'sha256=')) {
            return false;
        }

        $received = substr($headerValue, \strlen('sha256='));
        $expected = hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, $received);
    }

    /**
     * Vérifie le token d'un webhook GitLab (X-Gitlab-Token) en temps constant.
     */
    public function verifyGitlabToken(string $provided, string $expected): bool
    {
        return $expected !== '' && hash_equals($expected, $provided);
    }

    /**
     * Masque un secret pour les logs : seuls 4 caractères finissent visibles
     * (même convention que app:doctor pour les tokens du pool).
     */
    public static function mask(string $secret): string
    {
        $length = strlen($secret);

        return $length > 4 ? '…' . substr($secret, -4) : '…';
    }

    /** @return list<string> */
    private function configFiles(): array
    {
        return [
            $this->projectDir . '/config/webhooks.php',
            $this->projectDir . '/config/webhooks.local.php',
        ];
    }

    /**
     * Lecture tolérante : le fichier doit retourner un tableau ; la clé du
     * provider contient soit 'secret' soit 'token' (chaîne non vide).
     *
     * @return string '' si absent/invalide
     */
    private function readCredential(string $file, string $provider): string
    {
        if (!is_readable($file)) {
            return '';
        }

        $config = require $file;
        if (!is_array($config)) {
            return '';
        }

        $entry = $config[$provider] ?? null;
        if (!is_array($entry)) {
            return '';
        }

        foreach (['secret', 'token'] as $key) {
            $value = $entry[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }
}