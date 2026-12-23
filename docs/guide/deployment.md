# Deployment

CodeSearch runs in three shapes, from a single codebase: local PHP, Docker Compose,
and a Kubernetes **sidecar** pod.

## Local

```bash
make install
make build            # clone + index repos from config/repos.php
make dev              # http://127.0.0.1:8080
```

`app:serve` spawns `zoekt-webserver` as a child process (`ZOEKT_SPAWN=1`).

## Docker Compose

```bash
make docker-build
make docker-up        # http://localhost:8080
make docker-down
```

The `Dockerfile` is multi-stage: a Go stage compiles the Zoekt binaries, then a PHP
stage assembles the app. One container runs everything (`ZOEKT_SPAWN=1`).

## Kubernetes (sidecar pattern)

The pod runs **two containers** from the same image, with different commands:

```
┌────────────────────────────── K8s Pod ──────────────────────────────┐
│                                                                    │
│  ┌── "app" container ───────────┐   ┌── "zoekt" container ───────┐ │
│  │ Symfony 8.2 (PHP 8.6)        │   │ zoekt-webserver :6070      │ │
│  │  • web UI (Twig)             │   │  • /search?format=json API │ │
│  │  • app:build / app:sync      │   │  • /print (raw files)      │ │
│  │  • git clones + indexing      │   │  • fsnotify watcher         │ │
│  └───────────────┬───────────────┘   └───────────┬─────────────────┘ │
│                  │ writes shards                   │ hot-reloads them
│                  ▼                                 ▼               │
│            emptyDir volume "data" (/app/data ⇄ /data)               │
│            ├── zoekt-index/   (Zoekt shards)                        │
│            ├── repos/         (shallow git clones)                   │
│            └── build-info.json                                       │
└────────────────────────────────────────────────────────────────────────┘
```

Key points:

- **Shared `emptyDir` volume**: the app writes Zoekt shards into
  `/app/data/zoekt-index`; the sidecar `zoekt-webserver` detects them **hot**
  (fsnotify in `search.NewDirectorySearcherFast`) — **no sidecar restart needed**.
- **No persistent volume required**: the `emptyDir` is recreated with every pod;
  the index is rebuilt at startup (`AUTOBUILD=1` in the entrypoint).
- The app reaches Zoekt over the pod network at `127.0.0.1:6070`
  (`ZOEKT_SPAWN=0`, `ZOEKT_ADDR=127.0.0.1:6070`).

### Deploy

```bash
make docker-build                      # codesearch:latest (push to your registry)
# edit deploy/k8s/configmap-repos.yaml (repos to index)
kubectl create secret generic codesearch-secrets \
  --from-literal=GITHUB_TOKEN=ghp_xxx --from-literal=GITLAB_TOKEN=glpat-xxx
make k8s-deploy
kubectl port-forward svc/codesearch 8080:80   # then http://localhost:8080
```

### Environment in Kubernetes

| Variable | Value |
|---|---|
| `ZOEKT_SPAWN` | `0` (sidecar runs as its own container) |
| `ZOEKT_ADDR` | `127.0.0.1:6070` (pod-local) |
| `AUTOBUILD` | `1` (rebuild the index when the volume is empty) |
| `GITHUB_TOKEN` / `GITLAB_TOKEN` | From the `codesearch-secrets` Secret |
| `GITHUB_TOKENS` / `GITLAB_TOKENS` | Optional CSV pools (see [Configuration](/guide/configuration)) |

## Stateless by design

- No user state in a database: repositories come from config files.
- `data/` (Zoekt index + git clones) is fully disposable: `make rebuild` recreates
  it from scratch.
- In Kubernetes, the `emptyDir` volume is recreated at each pod; the index is
  rebuilt at startup.
- The Symfony cache (`var/cache`) is a compilation artifact, not business data.
