# Embeddable Widget

The widget lets you embed CodeSearch results in any page with a single
`<iframe>` — useful for internal wikis, dashboards, READMEs rendered on an
intranet, or a "search this code" box on your team portal.

## Pages

| Route | Description |
|---|---|
| `GET /widget` | Standalone page: search box + copyable `<iframe>` snippet |
| `GET /widget/search?q=…` | Simplified HTML results (file list + line numbers), designed for iframes |

Both routes answer with `X-Frame-Options: SAMEORIGIN` (and nothing else changes:
no global firewall is added, the rest of the app keeps its current behaviour).

## Integration snippet

Open `/widget`, copy the snippet and paste it anywhere:

```html
<iframe src="https://codesearch.example.com/widget/search?q=regex:func"
        width="100%" height="600"
        style="border:1px solid #30363d;border-radius:6px"></iframe>
```

- The query is passed through to Zoekt, so the full
  [query syntax](./query-syntax) works (`repo:`, `lang:`, `regex:`…).
- Results link to the full CodeSearch UI (`/file?repo=…&path=…&line=…`), which
  opens in the parent browsing context when the iframe navigates.
- When Zoekt is unreachable the iframe degrades gracefully with a readable
  message — it never shows a crash page.

## The widget home page

`/widget` (optionally `/widget?q=…` to prefill the input) provides:

- a search field submitting to `/search` in a new tab (full UI),
- the ready-to-copy iframe snippet for the current host,
- a link back to the full search UI.

The pages are self-contained (inline CSS, dark theme, no JavaScript, no external
assets), so they render correctly even inside restrictive CSP or sandboxed
iframes.

## Styling notes

The widget uses a minimal dark palette (`#0d1117` background, `#e6edf3` text)
close to GitHub's. It is intentionally frame-friendly: no scripts, no cookies,
no session — embedding it leaks nothing about your visitors.
