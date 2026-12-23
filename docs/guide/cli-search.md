# CLI Search (`app:search`)

`app:search` runs a Zoekt search from your terminal and prints the results in a
script-friendly format. It is the command-line twin of `GET /api/search`: same
engine, same query language, grep-like exit codes.

```bash
php bin/console app:search <query> [options]
```

The positional `query` words are joined with spaces and passed to Zoekt mostly
as-is — every [query syntax](/guide/query-syntax) filter works directly
(`regex:`, `repo:`, `file:`, `lang:`, `sym:`, `case:`, negation, booleans).

## Options

| Option | Default | Description |
|---|---|---|
| `--repo=SLUG` | all repos | Prepend `repo:SLUG` to the query (restrict to one repository) |
| `--num=N` | `50` | Maximum number of file matches (1–200, Zoekt's `Num`) |
| `--ctx=N` | `0` | Context lines around each match (0–10) |
| `--format=table\|json\|csv` | `table` | Output format (see below) |
| `--case-sensitive` | off | Append `case:yes` to the query |

Invalid options (non-numeric or out-of-range `--num` / `--ctx`, unknown format,
empty query) print a French error on **stderr** and exit `2`.

## Output formats

### table (default)

Aligned columns `repo | file:line | content`, truncated with an ellipsis to the
terminal width (`COLUMNS` env var, fallback 120). Nothing is printed when there
is no match — grep-like.

```bash
php bin/console app:search 'func main' --repo=zoekt
# zoekt  cmd/zoekt/main.go:16    package main
# zoekt  cmd/zoekt/main.go:40    func displayMatches(files []zoekt.FileMatch, pat string, …
```

### json

A single line, always parseable (even with zero matches):

```bash
php bin/console app:search 'func main' --repo=zoekt --format=json
# {"ok":true,"query":"repo:zoekt func main","match_count":24,"results":[{"repo":"zoekt","file":"cmd/zoekt/main.go","line":16,"text":"package main"},…]}
```

### csv

RFC 4180 quoting (fields containing `,`, `"` or newlines are quoted), always
starting with the header `repo,file,line,content` — even when there is no match
(header only, so `wc -l` is 1):

```bash
php bin/console app:search 'func main' --repo=zoekt --format=csv | head -3
# repo,file,line,content
# zoekt,cmd/zoekt/main.go,16,package main
# zoekt,cmd/zoekt/main.go,40,"func displayMatches(files []zoekt.FileMatch, pat string, withRepo bool, list bool) {"
```

## Exit codes (grep-like)

| Code | Meaning |
|---|---|
| `0` | at least one match |
| `1` | no match (Zoekt answered, index is empty for this query) |
| `2` | error: invalid options, or Zoekt unreachable (French message on stderr) |

Because the exit codes follow the grep convention, `app:search` composes in
shell pipelines and CI scripts:

```bash
# Count matches per repo
php bin/console app:search 'TODO' --format=csv | tail -n +2 | cut -d, -f1 | sort | uniq -c

# CI gate: exit 1 = no match (clean), exit 0 = match found (forbidden pattern present)
php bin/console app:search 'eval(' --format=table > /dev/null; test $? -eq 1 && echo 'clean'
```

## Notes

- The query is **not** interpreted by the app: Zoekt sees it as-is (except the
  `repo:` prefix / `case:yes` suffix the options add, and parentheses around a
  top-level `or` when combined with `--repo`, to preserve boolean priority).
- Stateless like everything else: no history, no cache, no state written.
