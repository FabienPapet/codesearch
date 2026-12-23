<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\SavedSearchManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Requêtes de recherche sauvegardées (config versionnable) :
 *
 *   - GET /saved         : page HTML listant les requêtes
 *   - GET /saved/{name}  : redirection 302 vers /search?q=<query>
 *   - GET /api/saved     : enveloppe JSON {ok, searches}
 */
final class SavedSearchController extends AbstractController
{
    public function __construct(
        private readonly SavedSearchManager $manager,
    ) {
    }

    #[Route('/saved', name: 'saved_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('saved/index.html.twig', [
            'searches' => $this->manager->all(),
        ]);
    }

    #[Route('/saved/{name}', name: 'saved_run', requirements: ['name' => '[^/]+'], methods: ['GET'])]
    public function run(string $name): Response
    {
        $entry = $this->manager->find($name);
        if ($entry === null) {
            return $this->render('saved/index.html.twig', [
                'searches' => $this->manager->all(),
                'notFound' => $name,
            ], new Response('', 404));
        }

        return $this->redirect($this->generateUrl('search', ['q' => $entry['query']]));
    }

    #[Route('/api/saved', name: 'api_saved', methods: ['GET'])]
    public function api(): JsonResponse
    {
        return new JsonResponse(['ok' => true, 'searches' => $this->manager->all()]);
    }
}
