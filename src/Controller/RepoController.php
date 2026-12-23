<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Indexer;
use App\Service\RepoManager;
use App\Service\ZoektClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class RepoController extends AbstractController
{
    #[Route('/repos', name: 'repos_index', methods: ['GET'])]
    public function index(ZoektClient $zoekt, RepoManager $repoManager, Request $request): Response
    {
        $indexed = [];
        foreach ($zoekt->repos() as $repo) {
            $name = is_array($repo) ? (strtolower((string) ($repo['name'] ?? '')) ?: null) : null;
            if ($name !== null) {
                $indexed[$name] = $repo;
            }
        }

        $rows = [];
        foreach ($repoManager->repos() as $slug => $entry) {
            $rows[] = [
                'slug' => $slug,
                'entry' => $entry,
                'indexed' => $indexed[$slug] ?? null,
                'commit' => $repoManager->buildInfo()['repos'][$slug]['commit'] ?? '',
                'cloneExists' => $repoManager->cloneExists($slug),
            ];
        }

        return $this->render('repos/index.html.twig', [
            'rows' => $rows,
            'indexed' => $indexed,
            'buildInfo' => $repoManager->buildInfo(),
            'notice' => (string) $request->query->get('notice', ''),
            'zoektOnline' => $zoekt->health(),
        ]);
    }

    #[Route('/repos/add', name: 'repos_add', methods: ['POST'])]
    public function add(Request $request, RepoManager $repoManager): RedirectResponse
    {
        $url = trim((string) $request->request->get('url', ''));
        $branch = trim((string) $request->request->get('branch', ''));
        $tokenEnv = trim((string) $request->request->get('token_env', ''));

        if ($url === '' || !preg_match('#^(https?://|git@|file://|ssh://)#', $url)) {
            return $this->redirectWithNotice('/repos', 'error:url-invalide');
        }

        $entry = ['url' => $url];
        if ($branch !== '') {
            $entry['branch'] = $branch;
        }
        if ($tokenEnv !== '') {
            $entry['token_env'] = $tokenEnv;
        }

        try {
            $repoManager->addLocalRepo($entry);
        } catch (\Throwable $e) {
            return $this->redirectWithNotice('/repos', 'error:ecriture-config');
        }

        return $this->redirectWithNotice('/repos', 'ajoute');
    }

    #[Route('/repos/remove', name: 'repos_remove', methods: ['POST'])]
    public function remove(Request $request, RepoManager $repoManager): RedirectResponse
    {
        $slug = strtolower(trim((string) $request->request->get('slug', '')));
        if ($slug === '' || !$repoManager->removeLocalRepo($slug)) {
            return $this->redirectWithNotice('/repos', 'error:suppression-impossible');
        }

        $repoManager->removeClone($slug);

        return $this->redirectWithNotice('/repos', 'supprime');
    }

    #[Route('/repos/sync', name: 'repos_sync', methods: ['POST'])]
    public function sync(Request $request, Indexer $indexer, RepoManager $repoManager): RedirectResponse
    {
        $slug = strtolower(trim((string) $request->request->get('slug', '')));

        try {
            set_time_limit(0);
            if ($slug !== '') {
                $repos = $repoManager->repos();
                if (!isset($repos[$slug])) {
                    throw new \RuntimeException('Dépôt inconnu : ' . $slug);
                }
                $indexer->syncOne($repos[$slug]);
            } else {
                $indexer->syncAll(null);
            }
        } catch (\Throwable) {
            return $this->redirectWithNotice('/repos', 'error:sync');
        }

        return $this->redirectWithNotice('/repos', 'sync-ok');
    }

    private function redirectWithNotice(string $path, string $notice): RedirectResponse
    {
        return $this->redirect($path . '?notice=' . urlencode($notice));
    }
}
