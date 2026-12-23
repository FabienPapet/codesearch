# Releases

CodeSearch follows [Semantic Versioning](https://semver.org/). Releases are
tag-driven: **you tag, CI publishes**.

## Versioning

- `MAJOR.MINOR.PATCH` per [semver](https://semver.org/).
- Each feature iteration bumps the **minor** version (0.2.0 → 0.3.0 → …).
- The [CHANGELOG](https://github.com/FabienPapet/codesearch/blob/main/CHANGELOG.md)
  (Keep a Changelog format) is the source of the release notes.

## Cutting a release

```bash
make release V=0.3.0
```

The target:

1. Refuses to run on a dirty working tree (commit first).
2. Refuses if tag `v0.3.0` already exists.
3. Creates an annotated tag `v0.3.0` and pushes `main` + tags.

Then **GitHub Actions does the rest** — no extra secrets needed (GHCR uses the
runner's native `GITHUB_TOKEN`).

## CI pipeline (`.github/workflows/ci.yml`)

```
tests (PHP 8.4 / 8.6 matrix)
   │  php -l, lint:twig, lint:container, phpunit
   ▼
docker
   │  buildx + gha cache → push to GHCR
   │  tags: semver (v0.3.0) on tags, latest on main
   ▼
release (on v* tags only)
   │  extracts the CHANGELOG section for the version
   └─► GitHub Release with notes
```

## Image tags (GHCR)

| Trigger | Tags pushed |
|---|---|
| Tag `v0.3.0` | `ghcr.io/fabienpapet/codesearch:0.3.0`, `…:latest` |
| Push to `main` | `ghcr.io/fabienpapet/codesearch:latest` |

Pull and run:

```bash
docker pull ghcr.io/fabienpapet/codesearch:latest
docker run -p 8080:8080 ghcr.io/fabienpapet/codesearch:latest
```

## Rollback

Every release is a git tag and an immutable GHCR tag — roll back by re-deploying
the previous image tag or checking out the previous `v*` tag.
