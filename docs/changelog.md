# Changelog

All notable changes to this project are documented here.
The format is inspired by [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

The canonical, always-up-to-date changelog lives in
[CHANGELOG.md](https://github.com/FabienPapet/codesearch/blob/main/CHANGELOG.md)
at the repository root — the content below is kept in sync with it.

## [Unreleased]

## [0.2.0] - 2026-12-23

### Added
- PHPUnit test suite: unit tests (services) and functional tests (controllers, repos CRUD) with `when@test` isolation (data + local repos file redirected to `var/`).
- Support for **multiple GitHub/GitLab API keys**: `GITHUB_TOKENS` / `GITLAB_TOKENS` env vars (comma-separated lists) + `TokenPool` round-robin pool with automatic failover on 403/429 (rate limit).
- GitHub Actions CI: PHP 8.4/8.6 matrix (tests + lint), **static analysis job (PHPStan level 9 + Rector dry-run)**, Docker build, GHCR + GitHub Release publication on `v*` tags, VitePress docs job.
- MIT license.
- `make release V=x.y.z` target (semver tag + push, CI publishes the release).
- `docs/decisions.md`: architecture decision log (lightweight ADRs).
- English **VitePress documentation site** (`docs/`): full guide (getting started, configuration, query syntax, API, deployment, testing, releases) + decision log.
- README note: repo 100% vibecoded with Qwen4 (self-hosted).

### Changed
- `RepoManager` accepts an injectable "local" file (test isolation).
- `ZoektClient` tolerates zoekt-webserver being unavailable (structured response instead of an unhandled exception).
- `RepoManager::slugForUrl`/`providerForUrl`: scp-like format (`git@host:path`) and URL case handling.
- README and documentation translated to English.

## [0.1.0] - 2026-12-23

### Added
- Initial version: self-hosted code search engine (Sourcebot equivalent).
- [Zoekt](https://github.com/sourcegraph/zoekt) search backend (text + regex, repo/lang/path filters, sym:, file navigation with syntax highlighting).
- Custom Symfony 8.2 (PHP 8.6) frontend, dark UI.
- GitHub + GitLab integration: configurable repo list (`config/repos.php`), on-demand sync, per-repo tokens (`token_env`).
- Deployment: single multi-stage Docker image, Docker Compose, Kubernetes (Zoekt as a **sidecar** of the same pod, hot shard reload via fsnotify).
- Stateless app: `data/` (index + clones) is a disposable build artifact, rebuilt by `make rebuild`.

[Unreleased]: https://github.com/FabienPapet/codesearch/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/FabienPapet/codesearch/releases/tag/v0.2.0
[0.1.0]: https://github.com/FabienPapet/codesearch/releases/tag/v0.1.0
