<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Règles d'accès de l'authentification SSO (issue #3).
 *
 * Deux sources de configuration, fusionnées (même pattern que ApiKeyPool) :
 *
 *  1. config/auth.php          (template versionné, vide par défaut)
 *  2. config/auth.local.php    (gitignoré, règles réelles)
 *
 * Structure d'un fichier :
 *
 *     return [
 *         'require_login'        => true,                       // bool, défaut false
 *         'allow_groups'         => ['dev', 'ops'],             // listes (claim "groups"
 *         'allow_emails'         => ['alice@example.com'],      //  ou claims d'email),
 *         'group_claim'          => 'groups',                   // optionnel, défaut 'groups'
 *         'redirect_after_login' => '/',                        // optionnel, défaut '/'
 *         'logout_to'            => 'https://id/...',          // optionnel (fin de session IdP)
 *     ];
 *
 * Les listes sont fusionnées entre les deux fichiers (union), jamais
 * écrasées : la variante locale AJOUTE des règles, elle ne remplace pas
 * le template versionné.
 *
 * Default deny : sans provider OIDC configuré (OidcConfig vide), il n'y a
 * pas de connexion possible — require_login sans provider est donc une
 * configuration cassée que /login signale explicitement.
 *
 * Stateless : lecture à chaque appel (fichiers minuscules, aucune mise en
 * cache).
 */
final class AuthConfig
{
    public function __construct(
        private readonly string $projectDir,
    ) {
    }

    /**
     * Exige une connexion pour toute la partie navigation (recherche,
     * dépôts, requêtes sauvegardées, widget). Défaut false → comportement
     * historique (recherche publique), opt-in comme D-017.
     */
    public function requireLogin(): bool
    {
        $value = $this->merged()['require_login'] ?? null;

        return is_bool($value) ? $value : false;
    }

    /**
     * Claim portant les groupes de l'utilisateur (défaut : « groups »).
     */
    public function groupClaim(): string
    {
        $value = $this->merged()['group_claim'] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : 'groups';
    }

    /**
     * Groupes autorisés (union des deux fichiers). Vide = aucune contrainte
     * de groupe : l'accès repose alors sur les emails, ou est libre si les
     * deux listes sont vides (cf. AuthorizationService::isAllowed).
     *
     * @return list<string>
     */
    public function allowGroups(): array
    {
        return $this->stringList('allow_groups');
    }

    /**
     * Emails autorisés en repli (union des deux fichiers).
     *
     * @return list<string>
     */
    public function allowEmails(): array
    {
        return $this->stringList('allow_emails');
    }

    /**
     * Page de destination après connexion réussie ('/' par défaut).
     */
    public function redirectAfterLogin(): string
    {
        $value = $this->merged()['redirect_after_login'] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : '/';
    }

    /**
     * URL de fin de session IdP (RP-initiated logout), '' si désactivée.
     */
    public function logoutTo(): string
    {
        $value = $this->merged()['logout_to'] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : '';
    }

    /**
     * Fusion des deux fichiers de config : les listes (allow_groups,
     * allow_emails) sont UNIONNÉES, les scalaires suivent la première
     * source non vide (config versionnée puis variante locale).
     *
     * @return array<string, mixed>
     */
    private function merged(): array
    {
        $merged = [];
        $lists = ['allow_groups', 'allow_emails'];

        foreach ($this->configFiles() as $file) {
            if (!is_readable($file)) {
                continue;
            }
            $config = require $file;
            if (!is_array($config)) {
                continue;
            }

            foreach ($config as $key => $value) {
                $key = (string) $key;
                if ($key === '') {
                    continue;
                }
                if (in_array($key, $lists, true)) {
                    $merged[$key] = array_merge(
                        is_array($merged[$key] ?? null) ? $merged[$key] : [],
                        is_array($value) ? $value : [$value],
                    );
                    continue;
                }
                if (!isset($merged[$key]) || $merged[$key] === '' || $merged[$key] === false) {
                    $merged[$key] = $value;
                }
                // else: keep the first source's value (versionnée fait foi)
            }
        }

        return $merged;
    }

    /** @return list<string> */
    private function stringList(string $key): array
    {
        $values = $this->merged()[$key] ?? null;
        if (!is_array($values)) {
            return [];
        }

        $list = [];
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                $list[] = trim($value);
            }
        }

        return array_values(array_unique($list));
    }

    /** @return list<string> */
    private function configFiles(): array
    {
        return [
            $this->projectDir . '/config/auth.php',
            $this->projectDir . '/config/auth.local.php',
        ];
    }
}