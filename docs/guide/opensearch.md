# OpenSearch (browser search engine)

CodeSearch publishes an **OpenSearch 1.1** description document at
**`/opensearch.xml`**, which lets browsers (Chrome, Firefox, Safari, Edge)
register CodeSearch as a search engine — your codebase becomes a search
provider next to Google.

The document is generated per-request and uses the **request host** in its URL
template, so the same deployment works behind any hostname or port without
configuration (stateless / portable).

## How to install it

- **Firefox**: open any CodeSearch page, then the address-book / star menu →
  *Add Search Engine…* → pick CodeSearch. Or visit
  `https://<host>/opensearch.xml` directly.
- **Chrome**: Settings → Search engine → manage search engines & site search →
  add from the URL `https://<host>/opensearch.xml`.
- **Safari**: Search engine preferences → the engine appears automatically once
  the page is visited.

Once installed, typing `codesearch <query>` (or whatever keyword the browser
assigns) in the address bar queries your indexed repositories through
`/search?q=…`.

## The document

```xml
<?xml version="1.0" encoding="UTF-8"?>
<OpenSearchDescription xmlns="http://a9.com/-/spec/opensearch/1.1/">
  <ShortName>CodeSearch</ShortName>
  <Description>Self-hosted code search engine (Zoekt) — full-text and regex search over your indexed repositories.</Description>
  <InputEncoding>UTF-8</InputEncoding>
  <OutputEncoding>UTF-8</OutputEncoding>
  <Language>en</Language>
  <Url type="text/html" method="get" template="http://{host}/search?q={searchTerms}"/>
</OpenSearchDescription>
```

- `Content-Type: application/opensearchdescription+xml`
- `{searchTerms}` is replaced by the browser with the user's query (URL-encoded).
- `{host}` is filled with the host serving the document — no absolute URL is
  baked in, so moving the app (hostname, port, tunnel) never breaks the
  integration.

## Notes

- Queries are passed through to Zoekt verbatim, so the full
  [query syntax](./query-syntax) (`regex:`, `repo:`, `lang:`, `sym:`…) works
  from the browser's address bar.
- The endpoint is a plain `GET`, cacheable and CORS-friendly; you can also link
  it from any HTML page with
  `<link rel="search" type="application/opensearchdescription+xml" href="/opensearch.xml">`.
