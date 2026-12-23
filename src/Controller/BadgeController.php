<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\RepoManager;
use App\Service\ZoektClient;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Badges SVG style shields.io, générés à chaque requête (stateless) :
 *
 *   - GET /badge.svg         : « repos indexed » + nombre de dépôts configurés
 *                              (vert si > 0, gris clair si 0)
 *   - GET /badge/{repo}.svg : « repo » + slug ; la couleur porte l'état :
 *                              vert si le dépôt est indexé par Zoekt, rouge
 *                              s'il est absent de l'index, gris si Zoekt est
 *                              injoignable (état inconnu).
 *
 * Un badge ne renvoie JAMAIS de 500 : dégradation propre (gris) quand le
 * moteur est absent. Tout texte dynamique est échappé (ENT_QUOTES) : un nom
 * de dépôt hostile ne peut pas casser le XML.
 */
final class BadgeController
{
    /** Palette shields.io (label gris, valeurs colorées). */
    private const LABEL_COLOR = '555555';
    private const GREEN = '4c1';
    private const RED = 'e05d44';
    private const GREY = '9f9f9f';

    /** Hauteur du badge et police (px), comme shields.io. */
    private const HEIGHT = 20;
    private const FONT_SIZE = 11;
    /** Largeur moyenne d'un caractère (px) pour dimensionner les sections. */
    private const CHAR_WIDTH = 7;
    private const PADDING = 20;

    public function __construct(
        private readonly RepoManager $repoManager,
        private readonly ZoektClient $zoekt,
    ) {
    }

    #[Route('/badge.svg', name: 'badge_repos', methods: ['GET'])]
    public function reposBadge(): Response
    {
        $count = count($this->repoManager->repos());

        return $this->svg('repos indexed', (string) $count, $count > 0 ? self::GREEN : self::GREY);
    }

    #[Route('/badge/{repo}.svg', name: 'badge_repo', requirements: ['repo' => '[^/]+'], methods: ['GET'])]
    public function repoBadge(string $repo): Response
    {
        // La valeur est toujours le slug du dépôt (identifié par le badge) ;
        // seule la COULEUR porte l'état : vert = indexé, rouge = absent de
        // l'index, gris = Zoekt injoignable (état inconnu). Jamais de 500.
        $color = self::GREY;

        if ($this->zoekt->health()) {
            $slug = strtolower($repo);
            $indexed = false;
            foreach ($this->zoekt->repos() as $entry) {
                $name = strtolower((string) ($entry['name'] ?? ''));
                if ($name !== '' && $name === $slug) {
                    $indexed = true;
                    break;
                }
            }
            $color = $indexed ? self::GREEN : self::RED;
        }

        return $this->svg('repo', $repo, $color);
    }

    /**
     * Badge deux sections (label + valeur), SVG minimal et bien formé :
     * rectangles arrondis, police système, texte échappé pour la sécurité XML.
     */
    private function svg(string $label, string $value, string $color): Response
    {
        $label = htmlspecialchars($label, \ENT_QUOTES);
        $value = htmlspecialchars($value, \ENT_QUOTES);

        $labelWidth = self::PADDING + self::CHAR_WIDTH * mb_strwidth($label);
        $valueWidth = self::PADDING + self::CHAR_WIDTH * mb_strwidth($value);
        $total = $labelWidth + $valueWidth;
        $radius = 3;
        $textY = (int) round(self::HEIGHT * 0.7);
        $font = '-apple-system,BlinkMacSystemFont,Segoe UI,Ubuntu,DejaVu Sans,sans-serif';

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $total . '" height="' . self::HEIGHT . '" role="img" aria-label="' . $label . ': ' . $value . '">'
            . '<title>' . $label . ': ' . $value . '</title>'
            // Section label (gris), coins arrondis à gauche uniquement.
            . '<path fill="#' . self::LABEL_COLOR . '" d="M' . $radius . ' 0H' . $labelWidth . 'V' . self::HEIGHT . 'H' . $radius . 'A' . $radius . ' ' . $radius . ' 0 0 1 0 ' . (self::HEIGHT - $radius) . 'V' . $radius . 'A' . $radius . ' ' . $radius . ' 0 0 1 ' . $radius . ' 0Z"/>'
            // Section valeur (colorée), coins arrondis à droite uniquement.
            . '<path fill="#' . $color . '" d="M' . $labelWidth . ' 0H' . ($total - $radius) . 'A' . $radius . ' ' . $radius . ' 0 0 1 ' . $total . ' ' . $radius . 'V' . (self::HEIGHT - $radius) . 'A' . $radius . ' ' . $radius . ' 0 0 1 ' . ($total - $radius) . ' ' . self::HEIGHT . 'H' . $labelWidth . 'Z"/>'
            . '<g fill="#fff" font-family="' . $font . '" font-size="' . self::FONT_SIZE . '">'
            . '<text x="' . (int) ($labelWidth / 2) . '" y="' . $textY . '" text-anchor="middle">' . $label . '</text>'
            . '<text x="' . (int) ($labelWidth + $valueWidth / 2) . '" y="' . $textY . '" text-anchor="middle">' . $value . '</text>'
            . '</g>'
            . '</svg>';

        return new Response($svg, 200, [
            'Content-Type' => 'image/svg+xml; charset=utf-8',
            'Cache-Control' => 'public, max-age=60',
        ]);
    }
}
