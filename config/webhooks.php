<?php

// Secrets des webhooks entrants (GitHub / GitLab) → re-indexation auto.
//
// Ce fichier est versionné mais vide par défaut : décommentez pour activer
// un provider, ou placez les secrets réels dans config/webhooks.local.php
// (gitignoré — jamais de secret committé).
//
// Structure : [ 'provider' => [ 'secret'|'token' => 'valeur' ], ... ]
//
//  - github : 'secret' = secret HMAC partagé du webhook GitHub ; la signature
//    X-Hub-Signature-256 est vérifiée (hash_equals) sur le corps brut.
//  - gitlab : 'token'  = secret du webhook GitLab ; l'en-tête X-Gitlab-Token
//    est comparé en temps constant.
//
// Les secrets peuvent aussi venir des variables d'environnement
// WEBHOOK_<PROVIDER>_SECRET / WEBHOOK_<PROVIDER>_TOKEN — pratique en
// conteneur / CI. Default deny : provider non configuré → 403.

return [
    // 'github' => [
    //     'secret' => 'hmac-shared-secret',
    // ],
    // 'gitlab' => [
    //     'token' => 'gitlab-webhook-token',
    // ],
];
