# Query Syntax

CodeSearch passes queries straight to **Zoekt**, so the full Zoekt query syntax is
available. This page is a quick reference.

## Reference table

| Query | Effect |
|---|---|
| `pattern` | Literal text (case-insensitive by default) |
| `regex:pattern.*` | Regular expression (Go regexp syntax) |
| `repo:name`, `repo:a\|b` | Restrict to one or several repositories |
| `file:*.go`, `f:test` | File path (glob or substring) |
| `lang:php` | Detected language |
| `sym:main` | Symbol search (requires universal-ctags) |
| `branch:main`, `b:dev` | Indexed branch |
| `case:yes` | Force case sensitivity |
| `-pattern` | Negation |
| `a or b`, `( … )` | Boolean operators |
| `"text with spaces"` | Literal string |

## Examples

```text
# All occurrences of a function name across indexed repos
sym:TokenPool

# PHP files mentioning a rate limit, excluding tests
lang:php rate limit -file:*Test.php

# Case-sensitive regex in one repo only
repo:codesearch regex:markFailed.*4[0-9]{2} case:yes

# Boolean grouping
(repo:zoekt or repo:codesearch) and lang:go
```

## Notes

- **Case sensitivity**: queries are case-insensitive by default; add `case:yes`
  (or use a `regex:` query, which is case-sensitive unless you use inline flags).
- **`sym:`** requires **universal-ctags** to be installed and on `PATH`. The BSD
  ctags shipped with macOS indexes very few languages.
- **`branch:`** only matches branches that were indexed — CodeSearch indexes the
  default branch unless a repo entry pins `branch` in `config/repos.php`.
- Regex syntax is Go's [RE2 syntax](https://pkg.go.dev/regexp/syntax) — no
  backreferences or look-around.
