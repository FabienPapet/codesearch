<?php

// Règles de limitation de débit HTTP (rate limiting) — opt-in, déclaratif.
//
// Ce fichier est versionné mais vide par défaut : décommentez pour activer
// la limitation, ou placez les règles réelles dans config/rate-limits.local.php
// (gitignoré).
//
// Structure : [ 'nom-de-règle' => [ 'limit' => int, 'window' => int, 'paths' => [...] ], ... ]
//
// Seuls deux noms de règles sont reconnus (classification par en-tête
// X-API-Key — voir App\EventSubscriber\RateLimitSubscriber) :
//
//  - 'anonymous' : requêtes sans X-API-Key valide (identifiant = IP cliente) ;
//  - 'api_key'   : requêtes avec un X-API-Key valide (identifiant = clé masquée).
//
// Chaque règle : 'limit' = nombre de requêtes max, 'window' = fenêtre en
// secondes (fenêtre glissante, compteurs en mémoire — remis à zéro au
// redémarrage). 'paths' (optionnel) = liste de préfixes de chemin sur
// lesquels la règle s'applique ; absent → tous les chemins.
//
// Opt-in : fichier absent ou vide → AUCUNE limitation (jamais de 429).
// Dépassé : 429 + en-tête Retry-After + JSON {ok:false, error, retry_after}.

return [
    // 'anonymous' => [
    //     'limit' => 60,
    //     'window' => 60,
    // ],
    // 'api_key' => [
    //     'limit' => 600,
    //     'window' => 60,
    // ],
];
