# OIDC Single Sign-On

CodeSearch can delegate **human authentication** to any OpenID Connect
provider (Keycloak, Authentik, GitLab, Google Workspace, or any spec-compliant
IdP) and accept **machine tokens** (OIDC access tokens) on the write API —
without ever storing a user in the application (D-021).

Everything is **opt-in and default-deny**: with no provider configured, the
login page explains that SSO is not set up, guarded routes refuse access, and
public search keeps working exactly as before.

## Why no local user store

D-002 says *no database*. Authentication normally implies user accounts; here
the **IdP is the source of truth for identity**. The application keeps only:

- an **ephemeral server-side session cookie** for the browser flow (same class
  of ephemeral state as the in-memory rate-limit counters, D-018) — a restart
  simply logs everyone out;
- optional **versionable config files** for access rules (group/email
  allowlists), GitOps-friendly like `api-keys.php`.

`rm -rf data/` still works; there is no migration path; sessions are lost on
restart (users re-authenticate). See decision **D-021**.

## Quick start

1. Register CodeSearch as an OAuth2/OIDC **confidential client** in your IdP:
   - redirect URI: `https://your-host/oidc/callback`
   - scopes: `openid profile email` (plus `groups` if you use group allowlists)
2. Declare the provider in `config/oidc.php` (committed template) or
   `config/oidc.local.php` (gitignored — recommended for real providers):

   ```php
   return [
       'keycloak' => [
           'issuer'       => 'https://id.example.com/realms/main',
           'client_id'    => 'codesearch',
           'display_name' => 'Keycloak (pro)', // optional, shown on /login
       ],
   ];
   ```

3. Put the client secret **only** in the environment (never in a file):

   ```
   OIDC_KEYCLOAK_SECRET=your-client-secret
   ```

   The variable name is derived from the provider key:
   `OIDC_<PROVIDER_KEY_IN_UPPERCASE>_SECRET`.

4. Set the firewall variables in `.env` (or your orchestrator):

   | Variable | Purpose |
   |---|---|
   | `OIDC_ISSUER` | issuer of the **first** provider (firewall `main`) |
   | `OIDC_CLIENT_ID` | client id of the first provider |
   | `OIDC_CLIENT_SECRET` | client secret of the first provider |
   | `OIDC_ID_TOKEN_SIGNATURE_REQUIRED` | `true` (recommended) to verify the ID-token signature against the provider JWKS |

5. Restart. `/login` lists the configured providers; picking one starts the
   **authorization code + PKCE** flow.

Multiple providers are supported: the first one feeds the firewall, the others
appear as choices on the login page.

## Routes

| Route | Description |
|---|---|
| `GET /login` | Login page: provider chooser, or "SSO is not configured" when no provider |
| `GET /oidc/start` | Starts the authorization code + PKCE flow (302 to the IdP) |
| `GET /oidc/callback` | Handles the IdP redirect (code exchange, ID-token + userinfo verification, session establishment) |
| `POST /logout` (or `GET /logout` per config) | Destroys the local session; optional RP-initiated logout to the IdP (`logout_to` in `config/auth.php`) |

## Access rules (`config/auth.php`)

Optional, versionable (+ gitignored `.local` variant), same pattern as the
other config files:

```php
return [
    'require_login' => true,                 // guard ALL routes (default false)
    'allow_groups'  => ['dev', 'ops'],       // provider group claim values
    'allow_emails'  => ['alice@example.com'],// fallback when no group matches
    'redirect_after_login' => '/repos',      // optional landing page
    'logout_to' => 'https://id.example.com/logout', // optional IdP end-session
];
```

Evaluation (service `AuthorizationService`, pure and unit-tested):

- `require_login: false` (default) → everything stays public (back-compat);
- `require_login: true` → anonymous visitors are redirected to `/login`;
  after login, the user is allowed when **`allow_groups` ∩ user groups ≠ ∅**
  or **`allow_emails` ∩ user emails ≠ ∅**; otherwise `403`.

Claims come from the verified ID token and the userinfo endpoint; group and
email claim names follow the OIDC standard (`groups`, `email`).

## Machine tokens on the write API

The write API (`POST /api/repos`, `DELETE /api/repos/{name}`) accepts **either**:

1. the historic `X-API-Key` header (see [API Keys](/guide/api-keys)), or
2. `Authorization: Bearer <OIDC access token>` verified against the configured
   provider (discovery + JWKS), with checks on `iss`, `aud`, `exp`, `sub` and a
   **read-only scope** rule: a token carrying a write-like scope
   (`repos:write`, `admin`, …) is refused — the issue limits Bearer tokens to
   consultation.

Default deny is preserved: **no API key configured AND no OIDC provider
configured → 403**. Invalid/expired token → 401. Tokens are never logged (only
masked identities, same convention as `app:doctor`).

## Audit trail (stateless)

Structured log lines (channel `audit`) record login success/failure, logout
and every write action (`add_repo` / `remove_repo` via API or MCP) tagged with
the authenticated identity. Identities are **masked** (`key:…last4`,
`oidc:<sub>`); secrets, tokens and full claims are never logged (D-005/D-016
spirit). Logs are the trail — shipped like every other log, no database.

## Provider examples

### Keycloak

```php
// config/oidc.local.php
return [
    'keycloak' => [
        'issuer'    => 'https://id.example.com/realms/main',
        'client_id' => 'codesearch',
    ],
];
```

- Client type: *OpenID Connect* / *Confidential*.
- Valid redirect URIs: `https://your-host/oidc/callback`.
- Web origins: `https://your-host` (or `+` for subdomains).
- Magic number / issuer must match `OIDC_ISSUER` exactly (trailing slash
  tolerated).

### Authentik

```php
return [
    'authentik' => [
        'issuer'    => 'https://authentik.example.com/application/o/codesearch/',
        'client_id' => 'codesearch',
    ],
];
```

- Create an application → *Provider* type OAuth2/OpenID → copy the *Consumer
  ID* and *Consumer Secret*.
- Redirect URI: `https://your-host/oidc/callback`.
- Authentik exposes groups via the `groups` scope — add it to the provider's
  scoping claims if you use `allow_groups`.

### Generic / cloud IdP

Any provider implementing OIDC discovery (`/.well-known/openid-configuration`)
works: declare `issuer` + `client_id`, set `OIDC_<PROVIDER>_SECRET`, done.
Google, Okta, GitLab.com, etc. follow the same pattern — check the provider's
docs for the exact group/email claim names (standard `groups` / `email` are
used by default).

## Troubleshooting

| Symptom | Check |
|---|---|
| `/login` says "SSO n'est pas configuré" | `config/oidc.php` (+ `.local`) empty or invalid (issuer/client_id required) |
| Redirect fails / `redirect_uri_mismatch` | redirect URI registered in the IdP must be exactly `…/oidc/callback` |
| `invalid client` / 401 at callback | `OIDC_CLIENT_SECRET` / `OIDC_<PROVIDER>_SECRET` missing or wrong |
| ID token rejected | `OIDC_ID_TOKEN_SIGNATURE_REQUIRED=true` requires a reachable JWKS and a supported algorithm (RS/ES families) |
| Login works but guarded routes 403 | `allow_groups` / `allow_emails` in `config/auth.php` don't match the user's claims |
| Sessions lost after restart | expected — sessions are ephemeral (D-021); users re-authenticate |

## See also

- [API Keys](/guide/api-keys) — the historic write-API authentication
- [Webhooks](/guide/webhooks) — machine-to-machine HMAC auth (unchanged by SSO)
- Decision [D-021](/decisions) — ephemeral sessions + IdP-as-truth trade-off