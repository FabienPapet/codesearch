# Getting Started

CodeSearch is a self-hosted code search engine — a [Sourcebot](https://sourcebot.dev) equivalent — built on
**Zoekt** (the code search engine behind Sourcegraph) with a hand-made **Symfony 8.2 / PHP 8.6** frontend.

## Prerequisites

- **PHP ≥ 8.4** (8.6 tested), Composer, and git
- **Zoekt binaries**:

  ```bash
  go install github.com/sourcegraph/zoekt/cmd/zoekt-webserver@latest
  go install github.com/sourcegraph/zoekt/cmd/zoekt-git-index@latest
  ```

  They are installed in `~/go/bin` and found automatically (override with
  `ZOEKT_INDEX_BIN` / `ZOEKT_WEBSERVER_BIN`, see [Configuration](/guide/configuration)).

- For symbol search (`sym:`): `brew install ctags` on macOS, or
  `apt install universal-ctags` on Debian/Ubuntu. The BSD ctags shipped with macOS
  indexes very few languages, so prefer **universal-ctags** when possible.

## Local installation

```bash
make install          # composer install
# edit config/repos.php (or add repos through the /repos web UI)
make build            # clone + Zoekt indexing (incremental)
make dev              # http://127.0.0.1:8080  (zoekt-webserver spawned as a child process)
```

`make dev` runs `php bin/console app:serve`, which launches `zoekt-webserver` as a
child process (`ZOEKT_SPAWN=1`) and serves the app on `APP_HOST`/`APP_PORT`
(default `127.0.0.1:8080`).

Other useful local targets:

| Command | What it does |
|---|---|
| `make build` | Clone + index the repos declared in `config/repos.php` (incremental) |
| `make sync` | Fetch updates and re-index incrementally |
| `make rebuild` | Wipe `data/` and rebuild the whole index from scratch (no cache) |
| `make lint` | `php -l` + Twig lint + container lint |
| `make test` | Unit + functional tests (PHPUnit) |
| `make docs-dev` | VitePress dev server for this documentation site |
| `make docs-build` | Static build of the docs site |

## Docker Compose

```bash
make docker-build
make docker-up        # http://localhost:8080
```

A single container runs everything: `app:serve` spawns `zoekt-webserver` as a child
process. The `docker-compose.yml` stack mirrors the local setup with no extra services.

## Kubernetes (sidecar pattern)

```bash
make docker-build                      # codesearch:latest image (push it to your registry)
# edit deploy/k8s/configmap-repos.yaml (repos to index)
# create secrets if you have private repos:
kubectl create secret generic codesearch-secrets \
  --from-literal=GITHUB_TOKEN=ghp_xxx --from-literal=GITLAB_TOKEN=glpat-xxx
make k8s-deploy
kubectl port-forward svc/codesearch 8080:80   # then open http://localhost:8080
```

The pod runs **two containers** (your PHP app + `zoekt-webserver`) sharing an
`emptyDir` volume: the app writes Zoekt shards into `/app/data/zoekt-index`, and the
sidecar detects them **hot** (fsnotify) — no sidecar restart needed. On a fresh pod
(empty volume), `app:build` runs automatically at startup (`AUTOBUILD=1`).

See [Deployment](/guide/deployment) for the full pod diagram and options.

## First query

Open `http://127.0.0.1:8080` and try:

```
repo:demo TokenPool
lang:php regex:markFailed.*429
-file:*.md sym:search repo:demo
```

The full query syntax is documented in [Query Syntax](/guide/query-syntax).
