<?php

declare(strict_types=1);

// Spécification OpenAPI 3.1 de l'API HTTP publique de CodeSearch.
//
// Fichier de configuration versionnable (même pattern que
// config/saved-searches.php ou config/repos.php) : la spec vit dans le repo,
// est relue à chaque requête par App\Service\OpenApiSpec puis servie sur
// GET /api/openapi.json. Aucune base de données, aucun état serveur.
//
// Version : garder `info.version` synchronisé avec CHANGELOG.md à chaque
// release. La page de documentation interactive (GET /api/doc) charge cette
// spec via Redoc (CDN, sans étape de build npm — voir ADR D-015).
//
// Structure OpenAPI 3.1 : https://spec.openapis.org/oas/v3.1.0.html

return [
    'openapi' => '3.1.0',
    'info' => [
        'title' => 'CodeSearch',
        'version' => '0.7.0',
        'summary' => 'Self-hosted code search engine (Zoekt backend)',
        'description' => <<<'MD'
            Public HTTP surface of CodeSearch: full-text and regex code search
            over indexed GitHub/GitLab repositories, repository listing, saved
            searches, Prometheus metrics, OpenSearch descriptor, SVG badges,
            an embeddable widget and an operational status page (/status).
            Reads are stateless and public; the write API
            (POST/DELETE /api/repos) is authenticated with an X-API-Key header
            and default-deny, and the webhook receivers re-index on push.

            Every HTTP response carries an `X-CodeSearch-Version` header (the
            app version, same value as `info.version`). Two opt-in hardening
            layers are config-file driven: rate limiting (`config/rate-limits.php`,
            429 + `Retry-After` when a rule is exceeded) and CORS
            (`config/cors.php`). Both are disabled by default — see the
            Rate Limiting and CORS guides.
            MD,
        'license' => [
            'name' => 'MIT',
        ],
    ],
    'servers' => [
        [
            'url' => 'http://localhost:8080',
            'description' => 'Default local development server (app:serve)',
        ],
    ],
    'tags' => [
        ['name' => 'search', 'description' => 'Code search and repository browsing'],
        ['name' => 'saved', 'description' => 'Pinned queries from versionable config'],
        ['name' => 'ops', 'description' => 'Monitoring, health and documentation'],
        ['name' => 'badges', 'description' => 'Shields-style SVG badges'],
        ['name' => 'widget', 'description' => 'Embeddable search widget (plain HTML)'],
        ['name' => 'automation', 'description' => 'Write API (X-API-Key) and inbound webhooks (default-deny)'],
    ],
    'components' => [
        'securitySchemes' => [
            'apiKey' => [
                'type' => 'apiKey',
                'in' => 'header',
                'name' => 'X-API-Key',
                'description' => 'Write API key declared in config/api-keys.php (or CODESEARCH_API_KEYS env). Default-deny: when no key is configured, write endpoints answer 403.',
            ],
        ],
    ],
    'paths' => [
        '/api/search' => [
            'get' => [
                'tags' => ['search'],
                'summary' => 'Search the Zoekt index',
                'description' => 'Full-text and regex search. Without `format`, returns the raw normalized Zoekt response. `format=csv` or `format=json` downloads normalized matches instead.',
                'parameters' => [
                    ['name' => 'q', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'Zoekt query (e.g. `regex:func \\w+\\(`, `repo:zoekt TODO`, `-deprecated`).'],
                    ['name' => 'num', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50], 'description' => 'Maximum number of file matches.'],
                    ['name' => 'ctx', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10, 'default' => 0], 'description' => 'Context lines around each match.'],
                    ['name' => 'format', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'enum' => ['json', 'csv']], 'description' => 'Export normalized matches as a download; omitted preserves the raw Zoekt JSON response.'],
                ],
                'responses' => [
                    '200' => [
                        'description' => 'Raw normalized JSON, or a downloadable CSV/normalized JSON export.',
                        'headers' => [
                            'Content-Disposition' => ['description' => 'Present only for format=csv or format=json.', 'schema' => ['type' => 'string']],
                            'X-CodeSearch-Match-Count' => ['description' => 'Number of exported matches.', 'schema' => ['type' => 'integer']],
                        ],
                        'content' => [
                            'text/csv' => ['schema' => ['type' => 'string', 'description' => 'RFC 4180 CSV with repo,file,line,content columns.']],
                            'application/json' => [
                                'oneOf' => [
                                    [
                                        'type' => 'object',
                                        'required' => ['ok', 'q', 'data'],
                                        'properties' => [
                                            'ok' => ['type' => 'boolean'],
                                            'error' => ['type' => ['string', 'null']],
                                            'q' => ['type' => 'string'],
                                            'data' => ['type' => ['object', 'null'], 'description' => 'Raw normalized Zoekt response.'],
                                        ],
                                    ],
                                    [
                                        'type' => 'object',
                                        'required' => ['ok', 'query', 'match_count', 'results'],
                                        'properties' => [
                                            'ok' => ['type' => 'boolean'],
                                            'query' => ['type' => 'string'],
                                            'match_count' => ['type' => 'integer'],
                                            'results' => ['type' => 'array', 'items' => [
                                                'type' => 'object',
                                                'required' => ['repo', 'file', 'line', 'text'],
                                                'properties' => [
                                                    'repo' => ['type' => 'string'],
                                                    'file' => ['type' => 'string'],
                                                    'line' => ['type' => 'integer'],
                                                    'text' => ['type' => 'string'],
                                                ],
                                            ]],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    '400' => ['description' => 'Missing `q` or unsupported `format`.'],
                    '429' => ['description' => 'Rate limit exceeded (opt-in: `config/rate-limits.php`). Carries a `Retry-After` header and an `{"ok": false, "error": "…", "retry_after": N}` body.'],
                    '502' => ['description' => 'Zoekt unreachable or returned an error.'],
                ],
            ],
        ],
        '/api/repos' => [
            'get' => [
                'tags' => ['search'],
                'summary' => 'List indexed repositories',
                'description' => 'Repositories present in the Zoekt index (repo-only query).',
                'responses' => [
                    '200' => [
                        'description' => 'Repository list.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['ok', 'repos'],
                                    'properties' => [
                                        'ok' => ['type' => 'boolean'],
                                        'repos' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Zoekt repo stats: `name`, `url`, `indextime`, `branches`, `files`, `size`, …'],
                                    ],
                                ],
                                'example' => ['ok' => true, 'repos' => [['name' => 'zoekt', 'files' => 374]]],
                            ],
                        ],
                    ],
                ],
            ],
            'post' => [
                'tags' => ['automation'],
                'summary' => 'Add a repository and index it',
                'description' => 'Write API: adds the repository to the local config (config/repos.local.php, gitignored) and indexes it synchronously (clone + incremental Zoekt index). Mirrors the MCP `add_repo` tool. Requires the X-API-Key header; default-deny (403) when no API key is configured.',
                'security' => [['apiKey' => []]],
                'requestBody' => [
                    'required' => true,
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'required' => ['url'],
                                'properties' => [
                                    'url' => ['type' => 'string', 'description' => 'Git clone URL (https://, git@, ssh:// or file://).'],
                                ],
                            ],
                            'example' => ['url' => 'https://github.com/sourcegraph/zoekt.git'],
                        ],
                    ],
                ],
                'responses' => [
                    '200' => [
                        'description' => 'Repository configured and indexed.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['ok', 'slug'],
                                    'properties' => [
                                        'ok' => ['type' => 'boolean'],
                                        'slug' => ['type' => 'string'],
                                        'url' => ['type' => 'string'],
                                        'provider' => ['type' => 'string'],
                                        'configured' => ['type' => 'boolean'],
                                        'indexed' => ['type' => 'boolean'],
                                        'commit' => ['type' => 'string'],
                                        'error' => ['type' => ['string', 'null']],
                                        'duration_ms' => ['type' => 'integer'],
                                        'cloned' => ['type' => 'boolean'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    '400' => ['description' => 'Malformed JSON body or missing/invalid `url` parameter.'],
                    '401' => ['description' => 'Missing or invalid X-API-Key header.'],
                    '403' => ['description' => 'Write API disabled: no API key configured (default-deny).'],
                    '502' => ['description' => 'Repository configured but indexing failed (Zoekt down, unreachable clone, …).'],
                ],
            ],
        ],
        '/api/repos/{name}' => [
            'delete' => [
                'tags' => ['automation'],
                'summary' => 'Remove a repository',
                'description' => 'Write API: removes the repository from the local config, deletes its git clone and its Zoekt index shards. Mirrors the MCP `remove_repo` tool. Requires the X-API-Key header; default-deny (403) when no API key is configured.',
                'security' => [['apiKey' => []]],
                'parameters' => [
                    ['name' => 'name', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'Repository slug (lowercase).'],
                ],
                'responses' => [
                    '200' => [
                        'description' => 'Repository removed.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['ok', 'removed'],
                                    'properties' => [
                                        'ok' => ['type' => 'boolean'],
                                        'removed' => ['type' => 'string'],
                                        'shards_removed' => ['type' => 'integer'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    '401' => ['description' => 'Missing or invalid X-API-Key header.'],
                    '403' => ['description' => 'Write API disabled: no API key configured (default-deny).'],
                    '404' => ['description' => 'Unknown repository (nothing removed).'],
                ],
            ],
        ],
        '/webhook/github' => [
            'post' => [
                'tags' => ['automation'],
                'summary' => 'GitHub webhook receiver',
                'description' => 'Accepts GitHub webhook deliveries and re-indexes synchronously on `push` events (same logic as `app:sync --repo=SLUG`). Authenticates the `X-Hub-Signature-256` header (HMAC-SHA256 of the raw body, constant-time comparison) against the secret configured in config/webhooks.php. Default-deny: 403 when no secret is configured. Non-push events are acknowledged 200 `{"ok":true,"ignored":true}`; pushes for repositories not in the config get the same 200 ignored answer (nothing is revealed).',
                'requestBody' => [
                    'required' => true,
                    'description' => 'GitHub webhook delivery payload (push event).',
                    'content' => [
                        'application/json' => [
                            'schema' => ['type' => 'object'],
                        ],
                    ],
                ],
                'responses' => [
                    '200' => [
                        'description' => 'Push re-indexed, or event/repo acknowledged without action.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['ok'],
                                    'properties' => [
                                        'ok' => ['type' => 'boolean'],
                                        'ignored' => ['type' => 'boolean', 'description' => 'Present when the event was not a push or the repo is not configured.'],
                                        'repo' => ['type' => 'string', 'description' => 'Repository slug, when a re-index happened.'],
                                        'reindexed' => ['type' => 'boolean'],
                                    ],
                                ],
                                'example' => ['ok' => true, 'repo' => 'github.com_sourcegraph_zoekt', 'reindexed' => true],
                            ],
                        ],
                    ],
                    '400' => ['description' => 'Malformed JSON body or missing repository URL.'],
                    '401' => ['description' => 'Missing or invalid X-Hub-Signature-256 signature.'],
                    '403' => ['description' => 'Webhook not configured (default-deny): no secret in config/webhooks.php.'],
                    '405' => ['description' => 'Method not allowed (POST only).'],
                    '502' => ['description' => 'Re-indexation failed (fetch/index error).'],
                ],
            ],
        ],
        '/webhook/gitlab' => [
            'post' => [
                'tags' => ['automation'],
                'summary' => 'GitLab webhook receiver',
                'description' => 'Accepts GitLab webhook deliveries and re-indexes synchronously on push hooks (same logic as `app:sync --repo=SLUG`). Authenticates the `X-Gitlab-Token` header (constant-time comparison) against the token configured in config/webhooks.php. Default-deny: 403 when no token is configured. Non-push hooks (`object_kind` ≠ push) are acknowledged 200 `{"ok":true,"ignored":true}`.',
                'requestBody' => [
                    'required' => true,
                    'description' => 'GitLab webhook delivery payload.',
                    'content' => [
                        'application/json' => [
                            'schema' => ['type' => 'object'],
                        ],
                    ],
                ],
                'responses' => [
                    '200' => [
                        'description' => 'Push re-indexed, or hook/repo acknowledged without action.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['ok'],
                                    'properties' => [
                                        'ok' => ['type' => 'boolean'],
                                        'ignored' => ['type' => 'boolean', 'description' => 'Present when the hook was not a push or the repo is not configured.'],
                                        'repo' => ['type' => 'string', 'description' => 'Repository slug, when a re-index happened.'],
                                        'reindexed' => ['type' => 'boolean'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    '400' => ['description' => 'Malformed JSON body or missing repository URL.'],
                    '401' => ['description' => 'Missing or invalid X-Gitlab-Token.'],
                    '403' => ['description' => 'Webhook not configured (default-deny): no token in config/webhooks.php.'],
                    '405' => ['description' => 'Method not allowed (POST only).'],
                    '502' => ['description' => 'Re-indexation failed (fetch/index error).'],
                ],
            ],
        ],
        '/api/browse' => [
            'get' => [
                'tags' => ['search'],
                'summary' => 'Browse GitHub/GitLab repositories',
                'description' => 'Repository discovery for the "add repository" form. Requires an API token in the pool for private results and higher rate limits.',
                'parameters' => [
                    ['name' => 'provider', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'enum' => ['github', 'gitlab'], 'default' => 'github'], 'description' => 'Hosting provider to browse.'],
                    ['name' => 'q', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Search query (GitHub: repositories search; GitLab: project search).'],
                ],
                'responses' => [
                    '200' => [
                        'description' => 'Repository candidates.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['ok', 'items'],
                                    'properties' => [
                                        'ok' => ['type' => 'boolean'],
                                        'provider' => ['type' => 'string'],
                                        'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'full_name' => ['type' => 'string'], 'url' => ['type' => 'string'], 'description' => ['type' => ['string', 'null']], 'stars' => ['type' => ['integer', 'null']]]]],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    '502' => ['description' => 'Provider unreachable, unknown provider, or rate-limited after token failover.'],
                ],
            ],
        ],
        '/api/saved' => [
            'get' => [
                'tags' => ['saved'],
                'summary' => 'List saved searches',
                'description' => 'Pinned queries declared in the versionable config files (config/saved-searches.php + optional gitignored .local variant).',
                'responses' => [
                    '200' => [
                        'description' => 'Saved searches.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['ok', 'searches'],
                                    'properties' => [
                                        'ok' => ['type' => 'boolean'],
                                        'searches' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'query' => ['type' => 'string'], 'description' => ['type' => 'string']]]],
                                    ],
                                ],
                                'example' => ['ok' => true, 'searches' => [['name' => 'todo-fixme', 'query' => 'TODO|FIXME|HACK', 'description' => 'Notes de développement']]],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        '/status' => [
            'get' => [
                'tags' => ['ops'],
                'summary' => 'Operational status page (HTML)',
                'description' => 'Live status, recomputed per request (nothing persisted): Zoekt connectivity and address, configured/indexed repositories, saved searches, webhooks and API keys configured (yes/no), rate-limiting rules, CORS, app and PHP version. Every response also carries the `X-CodeSearch-Version` header.',
                'responses' => [
                    '200' => ['description' => 'HTML status page (French UI).', 'content' => ['text/html' => ['schema' => ['type' => 'string']]]],
                    '429' => ['description' => 'Rate limit exceeded (opt-in: `config/rate-limits.php`).'],
                ],
            ],
        ],
        '/status.json' => [
            'get' => [
                'tags' => ['ops'],
                'summary' => 'Operational status (JSON)',
                'description' => 'Same data as the HTML status page, machine-readable. `repos.indexed` is `null` when Zoekt is unreachable (never a misleading `0`).',
                'responses' => [
                    '200' => [
                        'description' => 'Status envelope.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['application', 'zoekt', 'repos', 'saved_searches', 'webhooks', 'api_keys', 'rate_limits', 'cors'],
                                    'properties' => [
                                        'application' => ['type' => 'object', 'properties' => ['version' => ['type' => 'string'], 'php' => ['type' => 'string']]],
                                        'zoekt' => ['type' => 'object', 'properties' => ['online' => ['type' => 'boolean'], 'address' => ['type' => 'string']]],
                                        'repos' => ['type' => 'object', 'properties' => ['configured' => ['type' => 'integer'], 'indexed' => ['type' => ['integer', 'null'], 'description' => 'Null when Zoekt is unreachable.']]],
                                        'saved_searches' => ['type' => 'integer'],
                                        'webhooks' => ['type' => 'object', 'properties' => ['configured' => ['type' => 'boolean']]],
                                        'api_keys' => ['type' => 'object', 'properties' => ['configured' => ['type' => 'boolean']]],
                                        'rate_limits' => ['type' => 'object', 'properties' => ['configured' => ['type' => 'boolean'], 'rules' => ['type' => 'array', 'items' => ['type' => 'string']]]],
                                        'cors' => ['type' => 'object', 'properties' => ['configured' => ['type' => 'boolean']]],
                                    ],
                                ],
                                'example' => ['application' => ['version' => '0.7.0', 'php' => '8.6.0'], 'zoekt' => ['online' => true, 'address' => 'http://127.0.0.1:6070'], 'repos' => ['configured' => 4, 'indexed' => 4], 'saved_searches' => 2, 'webhooks' => ['configured' => false], 'api_keys' => ['configured' => false], 'rate_limits' => ['configured' => false, 'rules' => []], 'cors' => ['configured' => false]],
                            ],
                        ],
                    ],
                    '429' => ['description' => 'Rate limit exceeded (opt-in: `config/rate-limits.php`).'],
                ],
            ],
        ],
        '/metrics' => [
            'get' => [
                'tags' => ['ops'],
                'summary' => 'Prometheus metrics',
                'description' => 'Prometheus text exposition format 0.0.4. Gauges computed per request (stateless): configured repos, Zoekt health/ready, index stats, build age.',
                'responses' => [
                    '200' => [
                        'description' => 'Metrics.',
                        'content' => [
                            'text/plain' => [
                                'schema' => ['type' => 'string'],
                                'example' => "# HELP codesearch_repos_indexed Nombre de dépôts configurés\n# TYPE codesearch_repos_indexed gauge\ncodesearch_repos_indexed 4\ncodesearch_zoekt_up 1\ncodesearch_zoekt_ready 1\n",
                            ],
                        ],
                    ],
                ],
            ],
        ],
        '/opensearch.xml' => [
            'get' => [
                'tags' => ['ops'],
                'summary' => 'OpenSearch 1.1 descriptor',
                'description' => 'Lets browsers (Chrome/Firefox/Safari) add CodeSearch as a search engine. The URL template is built from the request host, so the descriptor is valid behind any domain.',
                'responses' => [
                    '200' => [
                        'description' => 'OpenSearch description XML.',
                        'content' => [
                            'application/opensearchdescription+xml' => [
                                'schema' => ['type' => 'string', 'format' => 'binary'],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        '/badge.svg' => [
            'get' => [
                'tags' => ['badges'],
                'summary' => 'SVG badge: repositories indexed',
                'description' => 'Shields-style two-section badge. Label "repos indexed", value = number of configured repositories (green when > 0, light grey when 0). Generated per request, cached 60s.',
                'responses' => [
                    '200' => [
                        'description' => 'SVG image.',
                        'content' => [
                            'image/svg+xml' => ['schema' => ['type' => 'string', 'format' => 'binary']],
                        ],
                    ],
                ],
            ],
        ],
        '/badge/{repo}.svg' => [
            'get' => [
                'tags' => ['badges'],
                'summary' => 'SVG badge: repository indexed',
                'description' => 'Label "repo", value = repository slug (green when the repo is in the Zoekt index, red otherwise, grey "unknown" when Zoekt is unreachable). Badges never return 500.',
                'parameters' => [
                    ['name' => 'repo', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'Repository slug (lowercase, e.g. `zoekt`). Dynamic text is XML-escaped.'],
                ],
                'responses' => [
                    '200' => [
                        'description' => 'SVG image.',
                        'content' => [
                            'image/svg+xml' => ['schema' => ['type' => 'string', 'format' => 'binary']],
                        ],
                    ],
                ],
            ],
        ],
        '/widget' => [
            'get' => [
                'tags' => ['widget'],
                'summary' => 'Embeddable search widget (home)',
                'description' => 'Plain-HTML search form + iframe embed snippet, no JavaScript and no cookies. Sends `X-Frame-Options: SAMEORIGIN`.',
                'parameters' => [
                    ['name' => 'q', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Prefilled query.'],
                ],
                'responses' => [
                    '200' => [
                        'description' => 'HTML page.',
                        'content' => ['text/html' => ['schema' => ['type' => 'string']]],
                    ],
                ],
            ],
        ],
        '/widget/search' => [
            'get' => [
                'tags' => ['widget'],
                'summary' => 'Embeddable search widget (results)',
                'description' => 'Simplified HTML results, designed to be embedded in an iframe. Degrades gracefully when Zoekt is absent (message, never a 500).',
                'parameters' => [
                    ['name' => 'q', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Query to run.'],
                ],
                'responses' => [
                    '200' => [
                        'description' => 'HTML fragment.',
                        'content' => ['text/html' => ['schema' => ['type' => 'string']]],
                    ],
                ],
            ],
        ],
        '/healthz' => [
            'get' => [
                'tags' => ['ops'],
                'summary' => 'Liveness probe',
                'description' => 'The app is alive even when Zoekt is down (graceful degradation).',
                'responses' => [
                    '200' => [
                        'description' => 'Health envelope.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['status', 'zoekt', 'time'],
                                    'properties' => [
                                        'status' => ['type' => 'string', 'example' => 'ok'],
                                        'zoekt' => ['type' => 'boolean', 'description' => 'Zoekt sidecar reachable.'],
                                        'time' => ['type' => 'string', 'format' => 'date-time'],
                                    ],
                                ],
                                'example' => ['status' => 'ok', 'zoekt' => true, 'time' => '2026-12-23T09:00:00+01:00'],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        '/file' => [
            'get' => [
                'tags' => ['search'],
                'summary' => 'File viewer (syntax highlighted)',
                'description' => 'Serves a file from the Zoekt index, falling back to the on-disk git clone.',
                'parameters' => [
                    ['name' => 'repo', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'Repository slug.'],
                    ['name' => 'path', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'File path inside the repository.'],
                    ['name' => 'line', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 0, 'default' => 0], 'description' => 'Line to scroll to.'],
                    ['name' => 'q', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Original query (kept for context).'],
                ],
                'responses' => [
                    '200' => ['description' => 'HTML file view.', 'content' => ['text/html' => ['schema' => ['type' => 'string']]]],
                    '404' => ['description' => 'Missing parameters or file not found in the index.'],
                ],
            ],
        ],
        '/file/raw' => [
            'get' => [
                'tags' => ['search'],
                'summary' => 'Raw file content',
                'description' => 'Raw bytes of a file (Zoekt /print first, disk clone fallback).',
                'parameters' => [
                    ['name' => 'repo', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'Repository slug.'],
                    ['name' => 'path', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'File path inside the repository.'],
                ],
                'responses' => [
                    '200' => ['description' => 'Raw content.', 'content' => ['text/plain' => ['schema' => ['type' => 'string']]]],
                    '400' => ['description' => 'Missing `repo` or `path` parameter.'],
                    '404' => ['description' => 'File not found.'],
                ],
            ],
        ],
        '/api/openapi.json' => [
            'get' => [
                'tags' => ['ops'],
                'summary' => 'This OpenAPI 3.1 specification',
                'description' => 'Serves the specification defined in `config/openapi.php` (versionable config file, read per request).',
                'responses' => [
                    '200' => [
                        'description' => 'OpenAPI document.',
                        'content' => ['application/json' => ['schema' => ['type' => 'object']]],
                    ],
                ],
            ],
        ],
        '/api/doc' => [
            'get' => [
                'tags' => ['ops'],
                'summary' => 'Interactive API documentation (Redoc)',
                'description' => 'Minimal HTML page rendering this specification with Redoc, loaded from a CDN (no npm build step — keeps the app stateless).',
                'responses' => [
                    '200' => [
                        'description' => 'HTML page.',
                        'content' => ['text/html' => ['schema' => ['type' => 'string']]],
                    ],
                ],
            ],
        ],
    ],
];
