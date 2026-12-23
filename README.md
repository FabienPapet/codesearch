# CodeSearch

Moteur de recherche de code auto-hébergé — équivalent de [Sourcebot](https://sourcebot.dev) — construit sur
**Zoekt** (le moteur de recherche de code de Sourcegraph) avec un frontend **Symfony 8.2 / PHP 8.6** refait maison.

- **Recherche** : texte, regex, filtres `repo:` / `file:` / `lang:` / `sym:` / `branch:`, négation, booléens.
- **Dépôts** : GitHub, GitLab, ou n'importe quel dépôt git (URL https/git/ssh/file).
- **Stateless** : la config (`config/repos.php`) est la source de vérité ; `data/` (index + clones) est un
  artefact de build jetable que `make rebuild` recrée de zéro, sans cache.
- **Déploiement** : local (PHP), Docker Compose, ou **Kubernetes en pattern sidecar** (Zoekt dans un
  conteneur voisin du pod, index partagé via volume, rechargement à chaud).

## Architecture

```
┌────────────────────────────── Pod K8s ──────────────────────────────┐
│                                                                     │
│  ┌── conteneur « app » ──────────┐   ┌── conteneur « zoekt » ────┐ │
│  │ Symfony 8.2 (PHP 8.6)         │   │ zoekt-webserver :6070     │ │
│  │  • interface web (Twig)        │   │  • API /search?format=json│ │
│  │  • app:build / app:sync        │   │  • /print (fichiers bruts)│ │
│  │  • clones git + indexation     │   │  • watcher fsnotify        │ │
│  └───────────────┬────────────────┘   └───────────┬────────────────┘ │
│                  │  écrit les shards               │  les relit à chaud
│                  ▼                                 ▼               │
│            volume emptyDir « data » (/app/data ⇄ /data)              │
│            ├── zoekt-index/   (shards Zoekt)                          │
│            ├── repos/         (clones git peu profonds)                 │
│            └── build-info.json                                          │
└─────────────────────────────────────────────────────────────────────────┘
```

En local / Docker Compose, un seul conteneur : `app:serve` lance `zoekt-webserver` en processus enfant
(`ZOEKT_SPAWN=1`). En K8s, le sidecar tourne séparément (`ZOEKT_SPAWN=0`) et l'app le joint via
`127.0.0.1:6070` (réseau du pod).

## Démarrage rapide

### Prérequis

- PHP ≥ 8.4 (8.6 testé), Composer, git
- Binaires Zoekt : `go install github.com/sourcegraph/zoekt/cmd/zoekt-webserver@latest` et
  `.../zoekt-git-index@latest` (installés dans `~/go/bin`, trouvés automatiquement)
- Pour la recherche de symboles `sym:` : `brew install ctags` (ou `universal-ctags` sous Debian/Ubuntu —
  le ctags BSD de macOS indexe peu de langages)

### Local

```bash
make install          # composer install
# éditez config/repos.php (ou ajoutez des dépôts via l'interface /repos)
make build            # clone + indexation Zoekt (incrémental)
make dev              # http://127.0.0.1:8080  (zoekt-webserver lancé en enfant)
```

### Docker Compose

```bash
make docker-build
make docker-up        # http://localhost:8080
```

### Kubernetes (sidecar)

```bash
make docker-build                      # image codesearch:latest (à pousser vers votre registry)
# éditez deploy/k8s/configmap-repos.yaml (dépôts à indexer)
# créez les secrets si dépôts privés :
kubectl create secret generic codesearch-secrets \
  --from-literal=GITHUB_TOKEN=ghp_xxx --from-literal=GITLAB_TOKEN=glpat-xxx
make k8s-deploy
kubectl port-forward svc/codesearch 8080:80   # puis http://localhost:8080
```

Le volume `emptyDir` est partagé entre les deux conteneurs : l'app écrit les shards dans `/app/data/zoekt-index`,
le sidecar `zoekt-webserver` les détecte à chaud (fsnotify) — **aucun redémarrage du sidecar nécessaire**.
Au démarrage d'un pod (volume vide), `app:build` est lancé automatiquement (`AUTOBUILD=1`).

## Syntaxe de requête (Zoekt)

| Requête | Effet |
|---|---|
| `motif` | texte littéral (insensible à la casse par défaut) |
| `regex:patron.*` | motif régulier (syntaxe Go) |
| `repo:nom`, `repo:a\|b` | restreindre à un/des dépôts |
| `file:*.go`, `f:test` | chemin de fichier (glob ou sous-chaîne) |
| `lang:php` | langage détecté |
| `sym:main` | symbole (nécessite universal-ctags) |
| `branch:main`, `b:dev` | branche indexée |
| `case:yes` | forcer la sensibilité à la casse |
| `-motif` | négation |
| `a or b`, `( … )` | booléens |
| `"texte avec espaces"` | chaîne littérale |

## API

| Route | Description |
|---|---|
| `GET /api/search?q=…&num=50&ctx=0` | recherche (JSON normalisé, clés en minuscules) |
| `GET /api/repos` | dépôts indexés (stats Zoekt) |
| `GET /api/browse?provider=github\|gitlab&q=…` | exploration GitHub/GitLab (nécessite un token) |
| `GET /healthz` | sonde de vivacité (app + état zoekt) |
| `GET /file?repo=…&path=…&line=…` | visionneuse de fichier (depuis l'index, repli sur le clone) |
| `GET /file/raw?repo=…&path=…` | contenu brut d'un fichier |

## Configuration

| Variable | Rôle | Défaut |
|---|---|---|
| `ZOEKT_ADDR` | adresse du sidecar zoekt-webserver | `127.0.0.1:6070` |
| `ZOEKT_SPAWN` | `1` : app:serve lance zoekt en enfant ; `0` : sidecar externe | `1` |
| `ZOEKT_INDEX_BIN` / `ZOEKT_WEBSERVER_BIN` | binaires Zoekt hors PATH | `~/go/bin`, puis PATH |
| `GITHUB_TOKEN` / `GITLAB_TOKEN` | accès aux dépôts privés | — |
| `GITLAB_URL` | instance GitLab auto-hébergée | `https://gitlab.com` |
| `APP_HOST` / `APP_PORT` | serveur web | `127.0.0.1` / `8080` |
| `AUTOBUILD` | `1` : build auto au démarrage si index vide | `1` |

Les dépôts sont déclarés dans **`config/repos.php`** (fichier versionné, source de vérité). Les dépôts ajoutés
via l'interface web atterrissent dans `config/repos.local.php` (gitignoré). En K8s, la source de vérité est le
ConfigMap `codesearch-repos`.

## Stateless par conception

- Aucun état utilisateur en base : les dépôts viennent de fichiers config.
- `data/` (index Zoekt + clones git) est entièrement jetable : `make rebuild` le recrée de zéro.
- En K8s, le volume `emptyDir` est recréé à chaque pod ; l'index est reconstruit au démarrage.
- Le cache Symfony (`var/cache`) est un artefact de compilation, pas une donnée métier.

## Développement

```bash
make lint        # php -l + lint:twig + lint:container
make build       # (re)indexe les dépôts de config/repos.php
make dev         # serveur de dev (php -S + zoekt-webserver enfant)
```
