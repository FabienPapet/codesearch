<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Limiteur de débit à fenêtre glissante, 100 % en mémoire.
 *
 * Compteurs éphémères par définition : remis à zéro à chaque redémarrage du
 * noyau, jamais persistés (contrainte « stateless » — voir D-018). Pour
 * limitation multi-instances, placer un limiteur partagé (proxy, Redis…)
 * devant l'application ; cette implémentation reste le repli par défaut.
 *
 * L'horloge est injectable (Closure) pour rendre la logique de fenêtre
 * testable sans dormir : les tests unitaires font avancer un compteur.
 */
final class RateLimiter
{
    /** @var array<string, list<int>> horodatages par clé (règle \0 identifiant) */
    private array $windows = [];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    public function __construct(
        private readonly RateLimitConfig $config,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Enregistre un hit pour (règle, identifiant) et retourne la décision.
     *
     * @return array{allowed: bool, limit: int, remaining: int, retry_after: int, reset: int}
     *         reset = instant (secondes epoch) où la fenêtre redevient vierge
     *         pour cette clé (approximatif : horizon glissante = dernier hit + window).
     */
    public function hit(string $rule, string $identifier): array
    {
        $ruleConfig = $this->config->rule($rule);
        if ($ruleConfig === null) {
            // Règle non configurée : aucune limitation (opt-in).
            return ['allowed' => true, 'limit' => 0, 'remaining' => 0, 'retry_after' => 0, 'reset' => 0];
        }

        $now = ($this->clock)();
        $limit = $ruleConfig['limit'];
        $window = $ruleConfig['window'];
        $key = $rule . "\0" . $identifier;

        $hits = $this->windows[$key] ?? [];

        // Fenêtre glissante : on évince les horodatages plus vieux que la fenêtre.
        $cutoff = $now - $window;
        while ($hits !== [] && $hits[0] <= $cutoff) {
            array_shift($hits);
        }

        if (count($hits) >= $limit) {
            $this->windows[$key] = $hits;

            return [
                'allowed' => false,
                'limit' => $limit,
                'remaining' => 0,
                'retry_after' => max(1, $hits[0] + $window - $now),
                'reset' => $hits[0] + $window,
            ];
        }

        $hits[] = $now;
        $this->windows[$key] = $hits;

        return [
            'allowed' => true,
            'limit' => $limit,
            'remaining' => max(0, $limit - count($hits)),
            'retry_after' => 0,
            'reset' => $now + $window,
        ];
    }
}
