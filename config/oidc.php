<?php

// Providers OIDC pour l'authentification SSO (issue #3, v0.10.0).
//
// Ce fichier est versionné mais vide par défaut : décommentez pour activer
// le SSO, ou placez les providers réels dans config/oidc.local.php
// (gitignoré — jamais de secret committé).
//
// Structure :
//
//     return [
//         'keycloak' => [
//             'issuer'       => 'https://id.example.com/realms/main',
//             'client_id'    => 'codesearch',
//             'display_name' => 'Keycloak (pro)',   // optionnel
//         ],
//     ];
//
// Le client_secret est lu EXCLUSIVEMENT depuis l'environnement :
// OIDC_<PROVIDER>_SECRET (OIDC_KEYCLOAK_SECRET, OIDC_GITLAB_SECRET, ...)
// — même discipline que les secrets de webhooks (WEBHOOK_*).
//
// Le provider configuré en premier alimente le firewall « main »
// (OIDC_ISSUER / OIDC_CLIENT_ID / OIDC_CLIENT_SECRET dans .env) ; un
// deuxième provider et au-delà alimentent le choix de la page /login.
//
// Default deny : aucun provider configuré → /login explique que le SSO
// n'est pas configuré, les routes gardées refusent l'accès (GET /api/repos
// et la recherche publique restent disponibles tant que auth.php ne dit
// pas require_login).

return [
    // 'keycloak' => [
    //     'issuer' => 'https://id.example.com/realms/main',
    //     'client_id' => 'codesearch',
    //     'display_name' => 'Keycloak',
    // ],
];