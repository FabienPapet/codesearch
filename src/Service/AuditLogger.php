<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;

/**
 * Piste d'audit SSO — stateless (issue #3, point 5).
 *
 * Les lignes structurées partent sur le logger de l'application (PSR-3) :
 * login réussi/échoué, déconnexion, et chaque action d'écriture
 * (add_repo/remove_repo) taguée avec l'identité authentifiée quand elle
 * existe. Un canal monolog dédié (« audit ») est prévu en v0.2 ; en v0.10.0
 * les lignes partent sur le logger par défaut (Monolog n'est pas une
 * dépendance directe — même discipline que le reste de l'app).
 *
 * Aucune base de données : les logs SONT la piste, expédiée comme n'importe
 * quel autre log (esprit D-005/D-016).
 *
 * Les identités ne sont JAMAIS loguées en entier : uniquement masquées
 * (AuthorizationService::mask, mêmes 4 caractères finaux que ApiKeyPool).
 */
final class AuditLogger
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Connexion SSO réussie (identité masquée, provider nommément). */
    public function loginSuccess(string $provider, string $identity): void
    {
        $this->logger->info('login_success', [
            'provider' => $provider,
            'user' => self::mask($identity),
        ]);
    }

    /** Connexion SSO refusée (erreur du provider ou règle d'accès). */
    public function loginFailure(string $provider, string $reason): void
    {
        $this->logger->warning('login_failure', [
            'provider' => $provider,
            'reason' => $reason,
        ]);
    }

    /** Déconnexion (locale et/ou RP-initiated vers l'IdP). */
    public function logout(string $identity): void
    {
        $this->logger->info('logout', [
            'user' => self::mask($identity),
        ]);
    }

    /** Action d'écriture (add_repo / remove_repo), identité taguée si présente. */
    public function writeAction(string $action, string $target, ?string $identity): void
    {
        $this->logger->info('write_action', [
            'action' => $action,
            'target' => $target,
            'user' => $identity !== null ? self::mask($identity) : null,
        ]);
    }

    /** Écriture API réussie (méthode + chemin + identité masquée). */
    public function apiWrite(string $method, string $path, string $identity): void
    {
        $this->logger->info('api_write', [
            'method' => $method,
            'path' => $path,
            'user' => $identity,
        ]);
    }

    /** Échec d'authentification API (mécanisme présenté, jamais la clé/token). */
    public function apiAuthFailure(string $mechanism): void
    {
        $this->logger->warning('api_auth_failure', [
            'mechanism' => $mechanism,
        ]);
    }

    private static function mask(string $value): string
    {
        return AuthorizationService::mask($value);
    }
}