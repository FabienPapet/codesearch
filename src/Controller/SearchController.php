<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\RepoManager;
use App\Service\ZoektClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SearchController extends AbstractController
{
    #[Route('/', name: 'search_home', methods: ['GET'])]
    #[Route('/search', name: 'search', methods: ['GET'])]
    public function index(Request $request, ZoektClient $zoekt, RepoManager $repoManager): Response
    {
        $q = trim((string) $request->query->get('q', ''));
        $num = min(200, max(1, (int) $request->query->get('num', 50)));
        $ctx = min(10, max(0, (int) $request->query->get('ctx', 0)));

        $result = ['ok' => true, 'error' => null, 'data' => []];
        $indexedRepos = [];

        if ($q !== '') {
            $result = $zoekt->search($q, $num, $ctx);
        } else {
            // Page d'accueil : on propose les dépôts indexés en filtres cliquables.
            $indexedRepos = $zoekt->repos();
        }

        return $this->render('search/index.html.twig', [
            'q' => $q,
            'num' => $num,
            'ctx' => $ctx,
            'result' => $result,
            'indexedRepos' => $indexedRepos,
            'configuredRepos' => array_values($repoManager->repos()),
            'buildInfo' => $repoManager->buildInfo(),
            'notice' => (string) $request->query->get('notice', ''),
        ]);
    }
}
