<?php

// Clés d'API de l'API d'écriture (POST/DELETE /api/repos).
//
// Ce fichier est versionné mais vide par défaut : décommentez pour activer
// l'écriture, ou placez les clés réelles dans config/api-keys.local.php
// (gitignoré — jamais de clé committée).
//
// Structure : une simple liste de clés — [ 'cle1', 'cle2', ... ].
//
// Les clés peuvent aussi venir des variables d'environnement
// CODESEARCH_API_KEYS (liste CSV) / CODESEARCH_API_KEY (clé simple) —
// pratique en conteneur / CI. Default deny : aucune clé configurée → 403,
// l'API d'écriture est désactivée (GET /api/repos reste public).

return [
    // 'ck_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
    // 'ck_yyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyy',
];
