# Changelog

Tous les changements notables de ce projet sont documentés ici.
Format inspiré de [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/),
cette projet adhère au [Semantic Versioning](https://semver.org/lang/fr/).

## [Unreleased]

## [0.2.0] - 2026-12-23

### Ajouté
- Suite de tests PHPUnit : tests unitaires (services) et fonctionnels (controllers, CRUD repos) avec isolation `when@test` (data + fichier local de repos redirigés vers `var/`).
- Support de **plusieurs clés d'API GitHub/GitLab** : variables `GITHUB_TOKENS` / `GITLAB_TOKENS` (listes séparées par virgules) + pool round-robin `TokenPool` avec bascule automatique sur 403/429 (rate limit).
- CI GitHub Actions : matrice PHP 8.4/8.6 (tests + lint), **analyse statique PHPStan niveau 9 + Rector (dry-run)**, build Docker, publication GHCR + GitHub Release sur tag `v*`, job docs VitePress.
- Licence MIT.
- Cible `make release V=x.y.z` (tag semver + push, la CI publie la release).
- `docs/decisions.md` : journal des choix d'architecture (ADR allégé).
- Site de documentation **VitePress en anglais** (`docs/`) : guide complet (getting started, configuration, syntaxe de requête, API, déploiement, tests, releases) + journal des décisions.
- Note README : repo 100 % vibecodé avec Qwen4 (self-hosted).

### Changé
- `RepoManager` accepte un fichier « local » injectable (isolation des tests).
- `ZoektClient` tolère zoekt-webserver indisponible (réponse structurée au lieu d'une exception non gérée).
- `RepoManager::slugForUrl`/`providerForUrl` : gestion du format scp-like (`git@host:path`) et du casse dans les URLs.
- README et documentation traduits en anglais.

## [0.1.0] - 2026-12-23

### Ajouté
- Version initiale : moteur de recherche de code auto-hébergé (équivalent Sourcebot).
- Backend de recherche [Zoekt](https://github.com/sourcegraph/zoekt) (text + regex, filtres repo/lang/path, sym:, navigation fichier avec coloration syntaxique).
- Frontend Symfony 8.2 (PHP 8.6) sur mesure, UI sombre.
- Intégration GitHub + GitLab : liste de repos configurable (`config/repos.php`), sync à la demande, tokens par repo (`token_env`).
- Déploiement : image Docker unique multi-stage, Docker Compose, Kubernetes (Zoekt en **sidecar** du même pod, hot-reload des shards via fsnotify).
- App stateless : `data/` (index + clones) est un artefact de build jetable, reconstruit par `make rebuild`.

[Unreleased]: https://github.com/FabienPapet/codesearch/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/FabienPapet/codesearch/releases/tag/v0.2.0
[0.1.0]: https://github.com/FabienPapet/codesearch/releases/tag/v0.1.0
