<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Évaluation pure des règles d'accès SSO (issue #3) — sans kernel, sans
 * I/O, unit-testable (même philosophie que SearchFormatter).
 *
 * Règle (issue #3, point 4) : l'utilisateur est autorisé si
 *   - allow_groups ∩ groupes de l'utilisateur ≠ ∅   (claim « groups » par
 *     défaut, configurable via auth.php), OU
 *   - allow_emails ∩ emails de l'utilisateur ≠ ∅    (repli),
 * sinon refus (403). Les deux listes vides = aucune contrainte d'appartenance
 * (toute connexion valide passe) — le contrôle d'accès reste alors porté par
 * le fait d'être authentifié ; c'est le choix documenté de l'issue (opt-in).
 *
 * Default deny au sens large : sans provider configuré, pas de connexion —
 * isAllowed n'est alors jamais appelé (voir AuthorizationListener).
 */
final class AuthorizationService
{
    /**
     * @param list<string> $allowGroups  Groupes autorisés (vide = pas de contrainte de groupe)
     * @param list<string> $allowEmails  Emails autorisés (vide = pas de repli email)
     * @param string       $groupClaim   Claim portant les groupes (défaut « groups »)
     *
     * @param array<string, mixed> $claims Claims vérifiées de l'utilisateur (sub, email, groups…)
     */
    public function isAllowed(array $allowGroups, array $allowEmails, string $groupClaim, array $claims): bool
    {
        $userGroups = $this->groupsOf($claims, $groupClaim);
        $userEmails = $this->emailsOf($claims);

        // listes vides des deux côtés : pas de contrainte d'appartenance
        if ($allowGroups === [] && $allowEmails === []) {
            return true;
        }

        foreach ($allowGroups as $group) {
            if (in_array($group, $userGroups, true)) {
                return true;
            }
        }

        foreach ($allowEmails as $email) {
            if (in_array($email, $userEmails, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Groupes de l'utilisateur : le claim configuré, en tableau de chaînes.
     * Un claim absent ou d'un type inattendu vaut liste vide (jamais d'erreur).
     *
     * @param array<string, mixed> $claims
     *
     * @return list<string>
     */
    public function groupsOf(array $claims, string $groupClaim = 'groups'): array
    {
        $value = $claims[$groupClaim] ?? null;
        if (!is_array($value)) {
            return [];
        }

        $groups = [];
        foreach ($value as $group) {
            if (is_string($group) && trim($group) !== '') {
                $groups[] = trim($group);
            }
        }

        return array_values(array_unique($groups));
    }

    /**
     * Emails de l'utilisateur : le claim « email », chaîne unique ou liste.
     *
     * @param array<string, mixed> $claims
     *
     * @return list<string>
     */
    public function emailsOf(array $claims): array
    {
        $value = $claims['email'] ?? null;

        if (is_string($value)) {
            $value = [$value];
        }
        if (!is_array($value)) {
            return [];
        }

        $emails = [];
        foreach ($value as $email) {
            if (is_string($email) && trim($email) !== '') {
                $emails[] = trim($email);
            }
        }

        return array_values(array_unique($emails));
    }

    /**
     * Identifiant masqué pour les logs (jamais la valeur entière) : même
     * convention que ApiKeyPool::mask — seuls 4 caractères finissent visibles.
     */
    public static function mask(string $value): string
    {
        $length = strlen($value);

        return $length > 4 ? '…' . substr($value, -4) : '…';
    }
}