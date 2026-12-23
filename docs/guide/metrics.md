# Metrics (Prometheus)

CodeSearch exposes a Prometheus-compatible endpoint at **`/metrics`** so the
application can be scraped by Prometheus (or any text-format collector) without
any extra infrastructure.

The endpoint is fully **stateless**: every value is a gauge recomputed on each
scrape (repository config, live Zoekt probes, build-info age). Nothing is
persisted by the application.

## Content type

```
Content-Type: text/plain; version=0.0.4; charset=utf-8
```

## Available metrics

| Metric | Type | Meaning |
|---|---|---|
| `codesearch_repos_indexed` | gauge | Number of repositories configured for indexing (`config/repos.php` + local file) |
| `codesearch_zoekt_up` | gauge | `1` when the Zoekt sidecar answers `/healthz`, `0` otherwise |
| `codesearch_zoekt_ready` | gauge | `1` when Zoekt answers `/readyz`, `0` otherwise |
| `codesearch_index_documents` | gauge | Documents indexed, when Zoekt reports them (repo-only query) |
| `codesearch_index_bytes` | gauge | Bytes indexed, when Zoekt reports them |
| `codesearch_build_age_seconds` | gauge | Seconds elapsed since the last index build (`data/build-info.json`) |

The two index-stat gauges are only emitted when the Zoekt engine is reachable
and reports the corresponding fields — they disappear from the output when the
sidecar is down, rather than reporting a misleading `0`.

## Example output

```text
# HELP codesearch_repos_indexed Nombre de dépôts configurés à indexer (config/repos.php + local).
# TYPE codesearch_repos_indexed gauge
codesearch_repos_indexed 5
# HELP codesearch_zoekt_up Sidecar zoekt-webserver joignable (1) ou non (0).
# TYPE codesearch_zoekt_up gauge
codesearch_zoekt_up 1
# HELP codesearch_zoekt_ready Zoekt prêt à servir (1) ou non (0).
# TYPE codesearch_zoekt_ready gauge
codesearch_zoekt_ready 1
# HELP codesearch_build_age_seconds Seconde(s) écoulées depuis le dernier build index.
# TYPE codesearch_build_age_seconds gauge
codesearch_build_age_seconds 3600
```

## Scraping it

Prometheus scrape config:

```yaml
scrape_configs:
  - job_name: codesearch
    static_configs:
      - targets: ['codesearch.example.com:8080']
    metrics_path: /metrics
```

Because every metric is a gauge derived from live state, a single scrape is
enough for dashboards and alerts (e.g. `codesearch_zoekt_up == 0` for 5
minutes → page the on-call).
