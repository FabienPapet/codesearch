<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\AuditLogger;
use App\Service\AuthConfig;
use App\Service\OidcConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pages d'authentification SSO (issue #3) :
 *
 *  - GET  /login  : choix du provider (ou page explicative si aucun
 *    provider n'est configuré — default deny) ;
 *  - GET  /logout : déconnexion locale (session détruite) + déconnexion
 *    RP-initiated vers l'IdP quand enable_end_session est actif ;
 *  - POST /logout : formulaire CSRF (la barre de navigation).
 *
 * Le démarrage réel du flux OIDC et le callback sont portés par le firewall
 * « main » (routes _oidc_login_start_main / _oidc_login_callback_main,
 * déclarées par le route loader de security-bundle) — ce contrôleur n'orchestre
 * que la présentation et la sortie.
 */
final class SecurityController extends AbstractController
{
    public function __construct(
        private readonly OidcConfig $oidcConfig,
        private readonly AuthConfig $authConfig,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('/login', name: 'login', methods: ['GET'])]
    public function login(Request $request): Response
    {
        $providers = $this->oidcConfig->providers();

        if ($providers === []) {
            // Default deny : aucun provider configuré → page explicative.
            return $this->render('security/login.html.twig', [
                'providers' => [],
                'configured' => false,
            ]);
        }

        // Un seul provider (ou plusieurs : le firewall « main » n'en porte qu'un) :
        // redirection directe vers le démarrage du flux.
        return new RedirectResponse($this->generateUrl('_oidc_login_start_main'));
    }

    /**
     * Déconnexion : le firewall « main » détruit la session et déclenche le
     * LogoutEvent — OidcEndSessionListener (enable_end_session) redirige
     * alors vers l'end_session_endpoint de l'IdP (RP-initiated logout).
     *
     * Route publique (le firewall ne garde pas /logout) : un visiteur
     * anonyme doit pouvoir demander sa déconnexion. Le CSRF du formulaire
     * est vérifié par le firewall (POST sur chemin protégé du contexte).
     */
    #[Route('/logout', name: 'logout', methods: ['GET', 'POST'])]
    public function logout(Request $request): Response
    {
        $user = $this->getUser();
        $identity = $user?->getUserIdentifier() ?? '';
        if ($identity !== '') {
            $this->audit->logout($identity);
        }

        return new RedirectResponse($this->generateUrl('search_home'));
    }
}