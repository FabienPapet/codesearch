<?php

// Source de vérité des dépôts à indexer (fichier source, versionnable).
//
// Chaque entrée :
//   [
//       'url'       => 'https://github.com/owner/repo',  // requis
//       'name'      => 'mon-alias',                      // optionnel (slug par défaut)
//       'token_env' => 'GITHUB_TOKEN',                   // optionnel: variable d'env du token
//       'branch'    => 'develop',                        // optionnel: branche à indexer
//   ]
//
// Les dépôts ajoutés via l'interface web atterissent dans config/repos.local.php
// (gitignoré), qui est fusionné avec ce fichier au démarrage.
//
// Stateless : ce fichier est la source de vérité. `make rebuild` reconstruit
// l'index entier (data/) à partir de ici, sans cache.

return [
    // Dépôt de démonstration local (créé par les tests, voir README) :
    ['url' => 'file:///Users/fabien/cs-fixtures/demo', 'name' => 'demo'],

    // Exemples (décommentez pour indexer) :
    // ['url' => 'https://github.com/sourcegraph/zoekt'],
    // ['url' => 'https://github.com/git/git'],
    // ['url' => 'https://gitlab.com/gitlab-org/gitlab', 'token_env' => 'GITLAB_TOKEN'],
];
