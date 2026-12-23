<?php

declare(strict_types=1);

// Requêtes de recherche sauvegardées — source de vérité versionnable.
//
// Structure :
//   return [
//       ['name' => 'slug-sans-espaces', 'query' => 'requête zoekt', 'description' => '…'],
//   ];
//
// - name    : identifiant court (utilisé dans /saved/{name}, sans espaces)
// - query   : requête Zoekt (voir docs/guide/query-syntax)
// - description : affichée sur la page /saved
//
// Un fichier optionnel config/saved-searches.local.php (gitignoré) est
// fusionné après ce fichier : préférences machine sans polluer le repo.
//
// Plus d'exemples dans config/saved-searches.php.example.
return [
    // Démo « jouable » : quelques requêtes utiles dès l'installation.
    ['name' => 'todo-fixme', 'query' => 'TODO|FIXME|HACK', 'description' => 'Notes de développement éparpillées dans le code'],
    ['name' => 'lang-go', 'query' => 'lang:Go', 'description' => 'Tout le code Go indexé'],
    ['name' => 'go-funcs', 'query' => 'lang:Go regex:func \\w+\\(', 'description' => 'Déclarations de fonctions Go'],
];
