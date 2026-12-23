<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Pool de tokens d'API, indexé par type de provider.
 *
 * Deux sources de configuration, fusionnées (tableaux de clés) :
 *
 *  1. Fichier config/tokens.php (source de vérité, versionnable sivale de
 *     secrets remplacée en déploiement) :
 *
 *        return [
 *            'github' => ['ghp_aaa', 'ghp_bbb'],
 *            'gitlab' => ['glpat_xxx'],
 *            // provider custom : 'gitea' => ['token...']
 *        ];
 *
 *  2. Variables d'environnement par provider :
 *       - PROVIDER_TOKENS : liste CSV
 *       - PROVIDER_TOKEN  : token simple
 *     (le nom de variable est dérivé du type de provider : GITEA_TOKENS, etc.)
 *
 * Les tokens sont dédoublonnés, mis en cache par instance. get() fait du
 * round-robin ; markFailed() incrémente le curseur après un 403/429 pour
 * basculer sur la clé suivante.
 */
final class TokenPool
{
    /** @var array<string, list<string>>|null */
    private ?array $fileConfig = null;

    /** @var array<string, list<string>> */
    private array $cache = [];

    /** @var array<string, int> */
    private array $cursors = [];

    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    /**
     * Tous les tokens configurés pour un type de provider (fichier puis env,
     * dédoublonnés). Le résultat est mis en cache.
     *
     * @return list<string>
     */
    public function tokensFor(string $provider): array
    {
        $provider = strtolower(trim($provider));
        if (array_key_exists($provider, $this->cache)) {
            return $this->cache[$provider];
        }

        $tokens = [];

        // 1. Fichier config/tokens.php : tableau indexé par type de provider.
        foreach ($this->fileConfig()[$provider] ?? [] as $token) {
            $token = trim((string) $token);
            if ($token !== '') {
                $tokens[] = $token;
            }
        }

        // 2. Environnement : PROVIDER_TOKENS (CSV) puis PROVIDER_TOKEN.
        $list = getenv(strtoupper($provider) . '_TOKENS');
        if (is_string($list) && $list !== '') {
            foreach (explode(',', $list) as $token) {
                $token = trim($token);
                if ($token !== '') {
                    $tokens[] = $token;
                }
            }
        }

        $single = getenv(strtoupper($provider) . '_TOKEN');
        if (is_string($single) && $single !== '') {
            $tokens[] = trim($single);
        }

        return $this->cache[$provider] = array_values(array_unique($tokens));
    }

    /**
     * Token courant (round-robin). '' si aucun token configuré.
     */
    public function get(string $provider): string
    {
        $tokens = $this->tokensFor($provider);
        if ($tokens === []) {
            return '';
        }

        $key = strtolower($provider);
        $cursor = $this->cursors[$key] ?? 0;
        $this->cursors[$key] = ($cursor + 1) % count($tokens);

        return $tokens[$cursor];
    }

    /**
     * Incrémente le curseur (bascule sur la clé suivante) après un échec
     * d'authentification / rate-limit. Ne fait rien si 0 ou 1 token.
     */
    public function markFailed(string $provider): void
    {
        $key = strtolower($provider);
        $total = count($this->cache[$key] ?? []);
        if ($total > 1) {
            $this->cursors[$key] = (($this->cursors[$key] ?? 0) + 1) % $total;
        }
    }

    /** Nombre de tokens configurés (affichage diagnostics). */
    public function count(string $provider): int
    {
        return count($this->tokensFor($provider));
    }

    /**
     * Types de provider distincts ayant au moins une clé configurée.
     *
     * @return list<string>
     */
    public function providers(): array
    {
        $providers = [];
        foreach ($this->fileConfig() as $provider => $tokens) {
            if ($tokens !== []) {
                $providers[] = strtolower((string) $provider);
            }
        }
        return array_values(array_unique($providers));
    }

    /** @return array<string, list<string>> */
    private function fileConfig(): array
    {
        if ($this->fileConfig !== null) {
            return $this->fileConfig;
        }

        $file = $this->projectDir . '/config/tokens.php';
        $config = is_readable($file) ? require $file : [];

        // Le fichier est maintenu par un humain : on valide sa structure
        // (array<string, list<scalar>>) plutôt que de faire confiance aveuglément.
        $normalized = [];
        if (is_array($config)) {
            foreach ($config as $provider => $tokens) {
                if (!is_array($tokens)) {
                    continue;
                }
                $list = [];
                foreach ($tokens as $token) {
                    if (is_string($token) && trim($token) !== '') {
                        $list[] = trim($token);
                    }
                }
                $normalized[strtolower((string) $provider)] = $list;
            }
        }

        return $this->fileConfig = $normalized;
    }
}
