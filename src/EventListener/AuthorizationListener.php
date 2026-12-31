<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\AuditLogger;
use App\Service\AuthConfig;
use App\Service\AuthorizationService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Contrôle d'accès SSO (issue #3) :
 *
 *  1. require_login (auth.php) : toute page de navigation sans session
 *     valide redirige vers /login (302) — la recherche publique redevient
 *     opt-out quand require_login est vrai ;
 *  2. allow_groups / allow_emails : un utilisateur connecté qui n'y
 *     appartient pas se voit refuser l'accès (403).
 *
 * Sans liste configurée, toute connexion valide passe : le contrôle
 * d'accès est alors porté par le fait d'être authentifié (opt-in, esprit
 * D-017). Les routes API/webhook gardent leur propre authentification
 * (X-API-Key / secrets) et ne sont jamais concernées ; la page de statut
 * et les badges restent publics (monitoring).
 */
final class AuthorizationListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly AuthConfig $authConfig,
        private readonly AuthorizationService $authorization,
        private readonly AuditLogger $audit,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // après le firewall (session restaurée), avant le routeur.
        // Le firewall tourne à la priorité 8 (kernel.request) ; on passe
        // donc à 7 pour garantir que le token est déjà restauré.
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 7],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();

        // surfaces hors contrôle : API (sa propre auth), webhooks (secrets),
        // flux OIDC, statique, docs, badge, statut (monitoring public)
        if ($this->isExcluded($path)) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();

        // 1. require_login : navigation protégée → redirection /login
        if ($this->authConfig->requireLogin() && !$user instanceof UserInterface) {
            $event->setResponse(new RedirectResponse('/login'));

            return;
        }

        if (!$user instanceof UserInterface) {
            return; // pas connecté et pas de require_login : public
        }

        // 2. allowlists : membre autorisé sinon 403
        $claims = $this->claimsOf($user);
        if ($claims === []) {
            return; // utilisateur non-OIDC (in-memory…) : pas de règles applicables
        }

        $allowGroups = $this->authConfig->allowGroups();
        $allowEmails = $this->authConfig->allowEmails();
        if ($allowGroups === [] && $allowEmails === []) {
            return; // aucune contrainte configurée : toute connexion passe
        }

        if ($this->authorization->isAllowed($allowGroups, $allowEmails, $this->authConfig->groupClaim(), $claims)) {
            return;
        }

        $this->audit->loginFailure('session', 'access_denied');

        throw new HttpException(403, sprintf(
            'Accès refusé : votre compte (%s) n’appartient à aucune règle autorisée (%s).',
            AuthorizationService::mask($user->getUserIdentifier()),
            implode(', ', array_merge($allowGroups, $allowEmails)),
        ));
    }

    /**
     * Chemins jamais soumis au contrôle d'appartenance (leur authentification
     * leur est propre : X-API-Key, secrets webhook, flux OIDC…). /login n'y
     * figure que pour les GET : un POST /login (formulaire) doit rester
     * accessible.
     */
    private function isExcluded(string $path): bool
    {
        foreach (['/api/', '/webhook/', '/oidc/', '/status', '/metrics', '/badge', '/assets/', '/build/'] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        if ($path === '/logout') {
            return true;
        }

        return $path === '/login';
    }

    /**
     * Claims vérifiées de l'utilisateur OIDC : sub + email + claims
     * supplémentaires (groups…).
     *
     * @return array<string, mixed>
     */
    private function claimsOf(UserInterface $user): array
    {
        if (!$user instanceof \Symfony\Component\Security\Core\User\OidcUser) {
            return [];
        }

        $claims = ['sub' => $user->getSub() ?? $user->getUserIdentifier()];
        $email = $user->getEmail();
        if (is_string($email) && $email !== '') {
            $claims['email'] = $email;
        }

        $additional = $user->getAdditionalClaims();
        if (is_array($additional)) {
            foreach ($additional as $key => $value) {
                if (is_string($key)) {
                    $claims[$key] = $value;
                }
            }
        }

        return $claims;
    }
}