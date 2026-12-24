<?php

// Configuration CORS (Cross-Origin Resource Sharing) — opt-in, déclaratif.
//
// Ce fichier est versionné mais vide par défaut : décommentez pour activer
// les en-têtes Access-Control-*, ou placez les valeurs réelles dans
// config/cors.local.php (gitignoré).
//
// Structure :
//
//     return [
//         'allowed_origins'   => ['https://example.com'], // ou ['*']
//         'allowed_headers'   => ['X-Foo', 'X-Bar'],
//         'allow_credentials' => false,
//     ];
//
//  - allowed_origins   : liste d'origines exactes (schéma://hôte[:port])
//                        ou ['*'] pour toute origine. Une origine non
//                        listée ne reçoit aucun en-tête CORS.
//  - allowed_headers    : en-têtes autorisés en preflight (absent/vide →
//                        l'en-tête Access-Control-Request-Headers de la
//                        requête est renvoyé tel quel).
//  - allow_credentials  : true → Access-Control-Allow-Credentials: true
//                        (nécessite des origines explicites, pas « * »,
//                        côté navigateur).
//
// Opt-in : fichier absent ou vide → aucun en-tête Access-Control-* ajouté
// (comportement par défaut : pas de CORS, comme avant v0.7.0).

return [
    // 'allowed_origins' => ['https://example.com'],
    // 'allowed_headers' => ['X-Foo'],
    // 'allow_credentials' => false,
];
