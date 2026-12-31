# Changelog

Tous les changements notables de ce projet sont documentés ici.
Format inspiré de [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/),
cette projet adhère au [Semantic Versioning](https://semver.org/lang/fr/).

## [Unreleased]

## [0.10.0] - 2026-12-31

### Ajouté — « OIDC SSO » (authentification humaine + tokens machines, default deny — voir D-021)
- **SSO OpenID Connect** (issue #3) : `symfony/security-bundle` + firewall `oidc_login` (authorization code + PKCE). Aucun magasin d'utilisateurs local — **l'IdP est la source de vérité** (D-002/D-021) : session cookie éphémère côté navigateur, règles d'accès versionables (`config/oidc.php` providers + `config/auth.php` `require_login`/`allow_groups`/`allow_emails`, patterns gitignorés `.local`), secret client **exclusivement** en environnement (`OIDC_<PROVIDER>_SECRET`).
- **Routes** : `/login` (choix du provider ou page « SSO non configuré »), `/oidc/start` (démarrage du flux), `/oidc/callback` (échange de code + vérification ID token/userinfo), `/logout` (destruction de session + RP-initiated logout optionnel).
- **Default deny partout** : aucun provider configuré → `/login` explique, routes gardées 403, recherche publique intacte (rétro-compatibilité, opt-in comme D-017). `require_login: true` → redirection vers `/login` ; après connexion, autorisé si groupes/emails autorisés sinon 403.
- **API d'écriture** : accepte désormais `X-API-Key` (historique) **ou** `Authorization: Bearer <token OIDC>` vérifié contre le provider (découverte + JWKS, claims iss/aud/exp/sub, scope lecture seule imposé). Default deny conservé : ni clé ni provider → 403 ; token invalide/expiré → 401.
- **Audit stateless** : lignes de log structurées (channel `audit`) pour connexions/déconnexions + actions d'écriture, identité masquée (`key:…`/`oidc:<sub>`) — jamais de secret ni de token en clair.
- **Visibilité** : `GET /status.json` expose `oidc.configured` + `oidc.require_login`. Spec OpenAPI 3.1 : schéma `bearerAuth` documenté sur les endpoints d'écriture.
- 13 tests fonctionnels avec un **faux IdP** (aucun réseau, aucun vrai provider en CI) + tests unitaires (OidcConfig, AuthConfig, AuthorizationService) ; page de doc EN : OIDC SSO ; décision D-021.

## [0.8.0] - 2026-12-31

### AjoutÃ© â€” Â« MCP over HTTP Â» (transport stateless, opt-in / default deny â€” voir D-019)
- **`POST /mcp`** : le serveur MCP existant (mÃªmes 7 tools, mÃªme noyau `McpServer`) est dÃ©sormais exposÃ© sur HTTP pour les clients qui ne peuvent pas lancer un processus local (agents web, serveurs d'Ã©quipe partagÃ©s, CI). Sous-ensemble **stateless** du transport Â« Streamable HTTP Â» : une requÃªte JSON-RPC 2.0 en entrÃ©e, une rÃ©ponse `application/json` en sortie ; pas de flux SSE (`GET /mcp` â†’ 405 + `Allow`), pas de session `Mcp-Session-Id` (`DELETE /mcp` â†’ 405), pas de batch (supprimÃ© par la spec 2025-06-18 â†’ erreur JSON-RPC -32600 ; le stdio garde le batch par rÃ©tro-compatibilitÃ©). Les notifications rÃ©pondent 202 sans corps ; les erreurs de protocole voyagent dans des rÃ©ponses HTTP 200 (convention JSON-RPC).
- **Auth opt-in / default deny** (mÃªme philosophie que l'API d'Ã©criture, D-016) : pool de clÃ©s dÃ©diÃ© `McpHttpConfig` (`config/mcp-http.php` + variante `.local` gitignorÃ©e, env `MCP_HTTP_KEYS` / `MCP_HTTP_KEY`), en-tÃªte `X-API-Key`. Aucune clÃ© configurÃ©e â†’ 403 (transport dÃ©sactivÃ©) ; clÃ© absente/invalide â†’ 401 ; clÃ© jamais loguÃ©e (masquÃ©e). Les clÃ©s d'API d'Ã©criture et les clÃ©s MCP sont des espaces distincts.
- **Protocole MCP passÃ© en `2025-06-18`** sur les deux transports : les tools portent dÃ©sormais `annotations` (`readOnlyHint` sur search/repos/read_file/search_repos/health, `destructiveHint` sur add_repo/remove_repo) ; `SERVER_VERSION` alignÃ© sur la version applicative (0.8.0).
- **VisibilitÃ© opÃ©rationnelle** : `GET /status.json` expose `mcp_http.configured` ; la page HTML affiche Â« Transport MCP HTTP : activÃ©/dÃ©sactivÃ© Â». Spec OpenAPI 3.1 mise Ã  jour (version 0.8.0, chemin `/mcp`, tag `mcp`, schÃ©ma `apiKey` rÃ©utilisÃ©).
- 41 tests (total 267), dÃ©terministes avec Zoekt up **et** down ; page de doc EN : MCP over HTTP ; dÃ©cision D-019.

## [0.7.0] - 2026-12-24

### Ajouté — « operations & hardening » (toujours sans état, voir D-017/D-018)
- **Page de statut** : `GET /status` (HTML, UI française, lien dans la navigation) et `GET /status.json` (même données en JSON) — état vivant recalculé à chaque requête : version applicative, PHP, sonde Zoekt (en ligne/hors ligne + adresse), dépôts configurés/indexés (`null` plutôt qu'un 0 mensonger quand Zoekt est absent), requêtes sauvegardées, webhooks/clés d'API configurés (oui/non), règles de rate limiting, CORS.
- **En-tête `X-CodeSearch-Version`** sur **toutes** les réponses HTTP ; valeur unique : `info.version` de `config/openapi.php` (service `AppVersion`), synchronisée avec le CHANGELOG à chaque release.
- **Rate limiting HTTP opt-in, déclaratif** : `config/rate-limits.php` (+ variante `.local` gitignorée) — règles nommées `anonymous` (par IP cliente) et `api_key` (par clé masquée), fenêtre glissante en mémoire éphémère (D-018), restriction optionnelle par préfixes de chemin (`paths`). Dépassé : 429 + `Retry-After` + JSON `{ok:false, error, retry_after}` ; en-têtes `X-RateLimit-Limit/-Remaining/-Reset` sur toute réponse passant par une règle. Opt-in : aucun fichier → aucune limitation (comportement historique).
- **CORS opt-in, déclaratif** : `config/cors.php` (+ `.local` gitignorée) — origines autorisées (exactes ou `*`), en-têtes de preflight, credentials. Preflight `OPTIONS` court-circuité en 204 immédiat (avant le routeur) ; requêtes réelles : `Access-Control-Allow-Origin` toujours renvoyé explicitement (jamais `*`) + `Vary: Origin`.
- Spec OpenAPI 3.1 mise à jour (version 0.7.0, chemins `/status` + `/status.json`, réponse 429 documentée, en-tête de version décrit).
- 35 tests (total 226), déterministes avec Zoekt up **et** down ; pages de doc EN : Status, Rate Limiting, CORS ; décisions D-017 (page de statut + header de version) et D-018 (rate limiting en mémoire = choix « sans état »).

## [0.6.0] - 2026-12-23

### Ajouté — « automation » (webhooks entrants + API d'écriture authentifiée, default deny — toujours sans état, voir D-016)
- **Webhooks GitHub / GitLab → re-indexation auto** : `POST /webhook/github` (signature HMAC-SHA256 `X-Hub-Signature-256` vérifiée sur le corps brut, `hash_equals`) et `POST /webhook/gitlab` (en-tête `X-Gitlab-Token`, comparaison en temps constant). Secrets via `config/webhooks.php` (+ variante `.local` gitignorée) ou env `WEBHOOK_<PROVIDER>_SECRET` / `WEBHOOK_<PROVIDER>_TOKEN` (service `WebhookConfig`). **Default deny** : provider non configuré → 403 ; auth absente/invalide → 401 ; JSON invalide → 400 ; méthode non-POST → 405. Seuls les événements `push` sont traités ; dépôt inconnu → 200 `{"ok":true,"ignored":true}` (rien de révélé) ; dépôt connu → re-indexation **synchrone** (même logique qu'`app:sync --repo`, 502 en cas d'échec). Pas de file d'attente, par design.
- **API d'écriture** : `POST /api/repos` (ajout + indexation synchrone) et `DELETE /api/repos/{name}` (retrait entrée + clone + shards), authentifiées par en-tête `X-API-Key` (service `ApiKeyPool` : `config/api-keys.php` + `.local` gitignoré, env `CODESEARCH_API_KEYS` / `CODESEARCH_API_KEY`). **Default deny** : aucune clé configurée → 403 ; clé absente/invalide → 401 (jamais loguée, masquée comme `app:doctor`). `GET /api/repos` reste public. Logique add/remove extraite dans `RepoWriter`, partagée avec les tools MCP `add_repo`/`remove_repo`.
- Spec OpenAPI 3.1 mise à jour (version 0.6.0, tag `automation`, security scheme `apiKey`, 4 nouvelles opérations) ; `RepoManager::findByUrl()` (correspondance URL ↔ dépôt configuré).
- 48 tests (total 191), déterministes avec Zoekt up **et** down ; pages de doc EN : Webhooks, API Keys ; décision D-016.

## [0.5.0] - 2026-12-23

### Ajouté — « developer experience » (toujours sans état, voir D-015)
- **`app:search`** : recherche de code dans le terminal (Zoekt) — formats table/json/csv, codes de sortie type grep (0 = résultat, 1 = aucun, 2 = erreur : options invalides ou Zoekt injoignable), options `--repo`, `--num`, `--ctx`, `--format`, `--case-sensitive`. Doc : guide CLI Search.
- **Spec OpenAPI 3.1** : `config/openapi.php` (fichier de config versionnable, relu à chaque requête) servi sur `GET /api/openapi.json` + page de doc interactive Redoc (CDN, sans build npm — stateless) sur `GET /api/doc`.
- **Badges SVG style shields.io** : `GET /badge.svg` (dépôts configurés) et `GET /badge/{repo}.svg` (dépôt indexé : vert/rouge, gris « unknown » si Zoekt absent) — générés par requête, `Cache-Control: max-age=60`, texte dynamique échappé (`htmlspecialchars` ENT_QUOTES), jamais de 500.
- 44 tests (total 143) ; pages de doc EN : CLI Search, OpenAPI, Badges ; décision D-015.

## [0.3.0] - 2026-12-23

### Ajouté
- **Serveur MCP** (`php bin/console app:mcp`) : Model Context Protocol (JSON-RPC 2.0 sur stdio) intégré à l'app Symfony — 7 tools (`search`, `repos`, `read_file`, `search_repos`, `add_repo`, `remove_repo`, `health`) utilisables depuis Claude Desktop / Code et tout client MCP. Docs : guide MCP (`docs/guide/mcp.md`), décision D-013.
- Couverture de tests : unitaire (handler JSON-RPC sans kernel) + fonctionnel (processus `app:mcp` réel, tolère l'absence de Zoekt).

## [0.4.0] - 2026-12-23

### Ajouté — « stateless power-ups » (aucun état serveur, voir D-014)
- **`/metrics`** : jauges Prometheus (text format 0.0.4) calculées à la volée — dépôts indexés, santé/ready Zoekt, stats d'index, âge du build.
- **`/opensearch.xml`** : descripteur OpenSearch 1.1 généré par requête (template basé sur le host de la requête) → CodeSearch ajoutable comme moteur de recherche du navigateur.
- **`app:doctor`** : diagnostic en une commande — binaires Zoekt, sidecar health/ready, ping des tokens du pool (masqué), atteignabilité `git ls-remote` de chaque dépôt, writabilité de `data/`. Options `--skip-network`, `--timeout`.
- **Saved searches** : `config/saved-searches.php` (+ variante `.local` gitignorée) = requêtes épinglées **versionnables** ; pages `/saved`, `/saved/{name}` (302), API `/api/saved`.
- **Widget embed** : `/widget` + `/widget/search` en HTML pur (sans JS/cookies), `X-Frame-Options: SAMEORIGIN` scopé aux routes widget.
- 42 tests (total 99) ; pages de doc EN correspondantes.

## [0.3.0] - 2026-12-23

### Ajouté — serveur MCP
- **`app:mcp`** : serveur [Model Context Protocol](https://modelcontextprotocol.io) **stdio** intégré à l'app (JSON-RPC 2.0, protocole `2024-11-05`) — aucun port, aucun processus supplémentaire, lancée à la demande par le client MCP.
- 7 tools : `search`, `repos`, `read_file`, `search_repos`, `add_repo`, `remove_repo`, `health` (le surface miroir de l'API HTTP).
- Erreurs structurées (`isError: true`) au lieu de crash ; logs sur stderr uniquement (stdout = canal protocole propre).
- Doc EN complète : `docs/guide/mcp.md` + config client Claude Desktop/Code ; ADR D-013.
- Tests unit (handler JSON-RPC en isolation) + fonctionnel (commande + kernel booté).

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

[Unreleased]: https://github.com/FabienPapet/codesearch/compare/v0.3.0...HEAD
[0.3.0]: https://github.com/FabienPapet/codesearch/releases/tag/v0.3.0
[0.2.0]: https://github.com/FabienPapet/codesearch/releases/tag/v0.2.0
[0.1.0]: https://github.com/FabienPapet/codesearch/releases/tag/v0.1.0
