<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\OpenApiSpec;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Documentation de l'API :
 *
 *   - GET /api/openapi.json : la spec OpenAPI 3.1 (config/openapi.php)
 *   - GET /api/doc          : page HTML minimale rendant la spec avec
 *                             Redoc (CDN, sans build npm — stateless)
 */
final class OpenApiController extends AbstractController
{
    public function __construct(
        private readonly OpenApiSpec $spec,
    ) {
    }

    #[Route('/api/openapi.json', name: 'api_openapi', methods: ['GET'])]
    public function spec(): JsonResponse
    {
        return new JsonResponse($this->spec->document());
    }

    #[Route('/api/doc', name: 'api_doc', methods: ['GET'])]
    public function doc(): Response
    {
        return $this->render('apidoc/index.html.twig');
    }
}
