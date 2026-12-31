<?php

// Règles d'accès de l'authentification SSO (issue #3, v0.10.0).
//
// Ce fichier est versionné ; la variante config/auth.local.php (gitignorée)
// AJOUTE des règles (les listes sont fusionnées, jamais écrasées).
//
// Structure :
//
//     return [
//         'require_login'        => true,                  // bool, défaut false
//         'allow_groups'         => ['dev', 'ops'],        // claim « groups »
//         'allow_emails'         => ['alice@example.com'], // repli email
//         'group_claim'          => 'groups',              // optionnel
//         'redirect_after_login' => '/',                   // optionnel
//         'logout_to'            => 'https://id/...',     // optionnel (fin de session IdP)
//     ];
//
// Default deny : require_login sans provider OIDC configuré (config/oidc.php
// vide) est une configuration cassée que /login signale explicitement.

return [
    // 'require_login' => false,
    // 'allow_groups' => [],
    // 'allow_emails' => [],
];