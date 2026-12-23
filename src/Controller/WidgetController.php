<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\ZoektClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Widget embed : recherche CodeSearch intégrable dans une iframe.
 *
 *   - GET /widget           : page autonome (formulaire + snippet <iframe>)
 *   - GET /widget/search?q= : résultats HTML simplifiés, pensés iframe
 *
 * En-tête X-Frame-Options: SAMEORIGIN sur ces routes uniquement (pas de
 * firewall global : le reste de l'app garde son comportement existant).
 */
final class WidgetController extends AbstractController
{
    public function __construct(
        private readonly ZoektClient $zoekt,
    ) {
    }

    #[Route('/widget', name: 'widget', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->render('widget/index.html.twig', [
            'q' => trim((string) $request->query->get('q', '')),
        ], $this->framed());
    }

    #[Route('/widget/search', name: 'widget_search', methods: ['GET'])]
    public function search(Request $request): Response
    {
        $q = trim((string) $request->query->get('q', ''));
        $result = ['ok' => false, 'error' => null, 'data' => []];

        if ($q !== '') {
            $result = $this->zoekt->search($q, 50, 0);
        }

        // Dégradation propre : Zoekt absent → message, jamais un 500.
        return $this->render('widget/search.html.twig', [
            'q' => $q,
            'result' => $result,
            'filematches' => $result['ok'] ? ($result['data']['result']['filematches'] ?? []) : [],
        ], $this->framed());
    }

    /** Réponse avec X-Frame-Options: SAMEORIGIN (widget uniquement). */
    private function framed(): Response
    {
        $response = new Response();
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

        return $response;
    }
}
