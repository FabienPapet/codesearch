<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Descripteur OpenSearch 1.1 : GET /opensearch.xml.
 *
 * Permet aux navigateurs (Chrome/Firefox/Safari) d'ajouter CodeSearch comme
 * moteur de recherche. Le template d'URL utilise le host de la requête :
 * le descripteur reste valide quel que soit l'hôte d'hébergement
 * (stateless / portable, aucune config absolue).
 */
final class OpenSearchController
{
    #[Route('/opensearch.xml', name: 'opensearch', methods: ['GET'])]
    public function description(Request $request): Response
    {
        $host = $request->getHost() !== '' ? $request->getHost() : 'localhost';
        $scheme = $request->isSecure() ? 'https' : 'http';
        $template = $scheme . '://' . $host . '/search?q={searchTerms}';

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<OpenSearchDescription xmlns="http://a9.com/-/spec/opensearch/1.1/"/>'
        );
        $xml->addChild('ShortName', 'CodeSearch');
        $xml->addChild('Description', 'Self-hosted code search engine (Zoekt) — full-text and regex search over your indexed repositories.');
        $xml->addChild('InputEncoding', 'UTF-8');
        $xml->addChild('OutputEncoding', 'UTF-8');
        $xml->addChild('Language', 'en');
        $url = $xml->addChild('Url');
        $url->addAttribute('type', 'text/html');
        $url->addAttribute('method', 'get');
        $url->addAttribute('template', $template);

        return new Response((string) $xml->asXML(), 200, [
            'Content-Type' => 'application/opensearchdescription+xml; charset=UTF-8',
        ]);
    }
}
