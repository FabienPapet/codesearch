# Testing

CodeSearch has a two-layer PHPUnit suite that runs **without any external service**
(no Zoekt binary, no network) — by design.

## Strategy

### Unit tests (`tests/Unit`)

Pure logic, no kernel, no I/O:

- **`RepoManagerTest`** — repo slugs, provider detection, auth URLs.
- **`ZoektClientTest`** — JSON normalization (`lowerKeys`: Capitalized Go struct
  keys → lowercase), structured error responses.
- **`TokenPoolTest`** — round-robin dispatch, CSV env parsing, file/env merging,
  `markFailed()` cursor advancement on 403/429.

### Functional tests (`tests/Functional`)

Controllers booted through the real Symfony kernel in the `test` environment,
with **complete isolation**:

- `when@test` in `config/services.yaml` redirects `app.data_dir` to
  `var/data-test` (instead of `data/`), so tests never touch the real index.
- The local repos file is redirected to `var/repos.local-test.php` — tests write
  their own repo fixtures without polluting `config/repos.local.php`.

### Zoekt absence = tested graceful degradation

`ZoektClient` tolerates zoekt-webserver being unreachable: instead of throwing a
raw exception, it returns a **structured error** (`ok: false`, HTTP 502 on the API).
This behavior is explicitly tested, which is why the CI matrix stays green with
no Go toolchain available.

## Commands

```bash
make test              # unit + functional suites (PHPUnit)
make test-unit         # unit tests only
make test-functional   # functional tests only
make lint              # php -l + Twig lint + container lint
```

Run a single suite or file:

```bash
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit tests/Unit/Service/TokenPoolTest.php
```

Test artifacts live under `var/` (`var/data-test`, `var/repos.local-test.php`)
and are wiped by `make clean` / `make rebuild`.

## CI

The GitHub Actions matrix (`.github/workflows/ci.yml`) runs the full suite on
**PHP 8.4 and 8.6** on every push and pull request — no external dependencies.
Full end-to-end coverage (real Zoekt) happens locally via `make build` + fixtures,
and in the Docker CI job that compiles Zoekt into the image.
