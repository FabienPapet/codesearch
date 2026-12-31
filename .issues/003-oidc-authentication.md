# OIDC — authenticate humans and machines against any OpenID Connect provider

**Epic.** Security · **Label.** `enhancement` · **Suggested version.** 0.10.0

## Context

The app has **no user authentication at all**: public search UI, `X-API-Key` for the write API, webhook secrets. Teams that put it on a shared network want SSO: “only our members may search/index/add repos, and we want to know **who** did what”. Every company already runs an identity provider (Keycloak, Authentik, or cloud IdPs), so the app must speak the universal protocol: **OpenID Connect** (authorization code flow + PKCE for browsers; client credentials / device-free service tokens for machines).

Constraint tension: D-002 says no database. Resolution: **no local user store** — the IdP is the source of truth for identity; the app keeps only:
- ephemeral **server-side session cookie** for the browser code flow (same class of ephemeral state as D-018 in-memory rate-limit counters — a deliberate, documented trade-off, not a user database),
- optional **versionable config files** for access rules (groups/emails allowlists), GitOps-friendly like `api-keys.php`.

Stateless invariant preserved: `rm -rf data/` still works; no migration path; restart loses sessions (users re-authenticate — documented).

## Scope

### In

1. **New bundle**: `symfony/security-bundle` + `symfony/security_oidc` (well-maintained, no third-party service). Firewall `main` guarding:
   - everything under `/api/repos` write methods, `/webhook/*` keeps its **existing** secret auth (unchanged — webhooks are machine-to-machine with HMAC/token, D-016),
   - optional write surfaces gated by OIDC groups (see 4),
   - search/browse/read stay public **unless** `config/auth.php` says `require_login: true` (default `false` → back-compat, opt-in like D-017).
2. **Config** (versionable + `.local` gitignored variants, existing conventions):
   - `config/oidc.php`: provider list (`issuer`, `client_id`, `client_secret` from env only, `display_name`), multiple providers → login page with provider chooser.
   - `config/auth.php`: `require_login` (bool), `allow_groups` (per-provider list of group claims), `allow_emails` (fallback), `redirect_after_login`, `logout_to` (IdP end-session endpoint, optional).
   - Default deny: no `oidc.php` + no env → `/login` shows “SSO not configured” and guarded routes 403 (same philosophy as webhooks/API keys).
3. **Routes**: `/login` (provider chooser + start flow), `/auth/oidc/callback` (handled by the bundle), `/logout` (local session destroy + optional IdP RP-initiated logout), minimal Twig login page in French consistent with existing UI.
4. **Authorization mapping**: after login, session carries verified claims (email, name, groups). Access rule evaluation in a small `AuthorizationService` (pure, unit-testable): user allowed if `allow_groups` ∩ user groups ≠ ∅ OR `allow_emails` ∩ user emails ≠ ∅; else 403 page. Claims never logged in full; only masked identifiers in logs (D-005/D-016 spirit).
5. **Audit trail — stateless**: structured log lines (`monolog` channel `audit`) for login success/failure, logout, and every write action (`add_repo`/`remove_repo` via API or MCP) tagged with the authenticated identity when present. No DB — logs are the trail, shipped like every other log.
6. **API tokens for machines**: `/api/*` write endpoints accept **either** `X-API-Key` (existing) **or** `Authorization: Bearer <OIDC access token>` verified against the provider's userinfo/JWKS (via the security bundle resource-server support, read-only scope check). Default deny kept.
7. **Docs** (English): `docs/guide/oidc.md` (Keycloak + Authentik + generic provider examples, env vars, claim mapping, “why no local user store”), update `api-keys.md`, `webhooks.md` (cross-refs), decision **D-021** (ephemeral sessions + IdP-as-truth trade-off), OpenAPI spec: document `bearerAuth` scheme on write endpoints.

### Out

- Local password accounts, user management UI, roles beyond allowlist — explicitly out (no DB).
- OIDC discovery caching tuning, token refresh for long-lived API calls — v2.
- Session storage in Redis/DB — rejected (violates D-002); framework file session storage is acceptable and documented.

## Acceptance criteria

- [ ] No `oidc.php`/env → guarded routes 403, `/login` explanatory page, public search unaffected (back-compat matrix tested).
- [ ] `require_login: true` → anonymous search redirects to `/login`; after mocked OIDC login, search works.
- [ ] Group allowlist: member of allowed group → 200; not member → 403 page; email fallback works.
- [ ] Write API: valid `X-API-Key` still works (regression); valid Bearer token works; invalid/expired token → 401; default deny preserved.
- [ ] Audit lines emitted for login + write actions with masked identity; secrets/tokens never in logs.
- [ ] `/logout` destroys session and redirects (to `logout_to` when configured).

## Tests

**Unit**: `AuthorizationService` claim/group matrix (pure); config loaders (`oidc.php`/`auth.php` + `.local` merge, default deny); claim masking helper.

**Functional** (`KernelTestCase` + mocked IdP — **no network, no real IdP in CI**):
- Mock `AuthorizationCodeFlow`/userinfo via the bundle's test doubles or a local fake issuer stub (framework-injected client) → full code+PKCE callback handling, session establishment, guarded route access.
- Back-compat matrix: config off/on × Zoekt up/down (D-006).
- Regression: existing `ApiWriteTest`, `WebhookTest` unchanged and green.

**Open-source repo smoke test**: unchanged from issue 001 (OIDC does not touch indexing); but the Bearer-token write test may reuse the `file://` fixture repo for `POST /api/repos`.