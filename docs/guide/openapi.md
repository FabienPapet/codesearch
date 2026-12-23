# OpenAPI 3.1 & API Docs

The whole public HTTP surface of CodeSearch is described by a hand-written
**OpenAPI 3.1** specification, served as JSON and rendered interactively with
[Redoc](https://redocly.com/docs/redoc/).

## Endpoints

| Route | What it serves |
|---|---|
| `GET /api/openapi.json` | the specification (application/json, one line) |
| `GET /api/doc` | interactive documentation page (Redoc from CDN) |

```bash
curl -s http://127.0.0.1:8080/api/openapi.json | jq '.paths | keys'
# open the interactive page: http://127.0.0.1:8080/api/doc
```

The spec documents every public route: `/api/search`, `/api/repos`,
`/api/browse`, `/api/saved`, `/metrics`, `/opensearch.xml`, `/badge.svg`,
`/badge/{repo}.svg`, `/widget`, `/widget/search`, `/healthz`, `/file`,
`/file/raw`, plus the two documentation routes above.

## Where the spec lives

The specification is a **versionable config file**: `config/openapi.php`
returns a plain PHP array. Following the project's stateless philosophy
(D-001/D-014), it is read per request like `config/repos.php` — editing the
file and clearing the cache (`php bin/console cache:clear`) is enough to update
the served spec; there is no build step and no generated artifact.

The `info.version` field of the spec tracks the app release (kept in sync with
`CHANGELOG.md`).

## Why Redoc from a CDN

The `/api/doc` page loads `redoc.standalone.js` from
`https://unpkg.com/redoc@latest` — no npm bundling, no asset pipeline, no
JavaScript of our own. This keeps the app **stateless** (D-014): the page is a
few lines of HTML rendered by Twig, and the documentation UI is a third-party
asset fetched by the visitor's browser. The trade-off is that `/api/doc` needs
internet access to render; `/api/openapi.json` itself never does.

## Using the spec

Because it is standard OpenAPI 3.1, the document plugs into the usual tooling:

```bash
# Validate against a linter
npx @redocly/cli lint http://127.0.0.1:8080/api/openapi.json

# Generate a client (openapi-generator)
npx @openapitools/openapi-generator-cli generate -i http://127.0.0.1:8080/api/openapi.json -g typescript-fetch -o client/

# Import into Postman / Insomnia / Bruno
```
