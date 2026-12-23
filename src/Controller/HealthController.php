<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\ZoektClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HealthController
{
    #[Route('/healthz', name: 'healthz', methods: ['GET'])]
    public function health(ZoektClient $zoekt): \Symfony\Component\HttpFoundation\JsonResponse
    {
        $zoektOnline = $zoekt->health();

        return new JsonResponse([
            'status' => 'ok',
            'zoekt' => $zoektOnline,
            'time' => date('c'),
        ], $zoektOnline ? 200 : 200); // l'app est vivante même si Zoekt est down (page d'erreur élégante)
    }
}
