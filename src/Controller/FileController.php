<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\RepoManager;
use App\Service\ZoektClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FileController extends AbstractController
{
    #[Route('/file', name: 'file_view', methods: ['GET'])]
    public function view(Request $request, ZoektClient $zoekt, RepoManager $repoManager): Response
    {
        $repo = strtolower(trim((string) $request->query->get('repo', '')));
        $path = ltrim(trim((string) $request->query->get('path', '')), '/');
        $line = max(0, (int) $request->query->get('line', 0));

        if ($repo === '' || $path === '') {
            return $this->render('file/view.html.twig', [
                'error' => 'Paramètres repo et path requis.',
                'repo' => $repo,
                'path' => $path,
                'line' => 0,
                'lines' => [],
                'q' => (string) $request->query->get('q', ''),
            ], new Response('', 404));
        }

        // Source privilégiée : l'index Zoekt (/print). Repli : le clone sur disque.
        $content = $zoekt->printFile($repo, $path);
        $source = 'zoekt';

        if ($content === null) {
            $disk = $repoManager->cloneDir($repo) . '/' . $path;
            if (is_file($disk) && is_readable($disk)) {
                $content = (string) file_get_contents($disk);
                $source = 'clone';
            }
        }

        if ($content === null) {
            return $this->render('file/view.html.twig', [
                'error' => sprintf('Fichier introuvable dans l\'index : %s (%s)', $repo, $path),
                'repo' => $repo,
                'path' => $path,
                'line' => 0,
                'lines' => [],
                'q' => (string) $request->query->get('q', ''),
            ], new Response('', 404));
        }

        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];

        return $this->render('file/view.html.twig', [
            'error' => null,
            'repo' => $repo,
            'path' => $path,
            'line' => $line,
            'lines' => $lines,
            'source' => $source,
            'q' => (string) $request->query->get('q', ''),
        ]);
    }

    #[Route('/file/raw', name: 'file_raw', methods: ['GET'])]
    public function raw(Request $request, ZoektClient $zoekt, RepoManager $repoManager): Response
    {
        $repo = strtolower(trim((string) $request->query->get('repo', '')));
        $path = ltrim(trim((string) $request->query->get('path', '')), '/');

        if ($repo === '' || $path === '') {
            return new Response('Paramètres repo et path requis.', 400);
        }

        $content = $zoekt->printFile($repo, $path);
        if ($content === null) {
            $disk = $repoManager->cloneDir($repo) . '/' . $path;
            $content = is_file($disk) ? (string) file_get_contents($disk) : null;
        }

        if ($content === null) {
            return new Response('Fichier introuvable.', 404);
        }

        return new Response($content, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }
}
