---
layout: home

hero:
  name: CodeSearch
  text: Self-hosted code search engine
  tagline: Zoekt backend, Symfony 8.2 frontend
  tagline2: 🔮 100% vibecoded with Qwen4 (self-hosted)
  actions:
    - theme: brand
      text: Get Started →
      link: /guide/getting-started
    - theme: alt
      text: View on GitHub
      link: https://github.com/FabienPapet/codesearch
    - theme: alt
      text: Architecture Decisions
      link: /decisions

features:
  - icon: 🔍
    title: Zoekt search
    details: >-
      Full-text and regular-expression search powered by Zoekt — the code search engine built by
      Sourcegraph for Sourcebot. Query with repo:, file:, lang:, sym:, regex: filters, negation and booleans.
  - icon: 🐙
    title: GitHub & GitLab
    details: >-
      Index repositories from GitHub, GitLab (including self-hosted instances via GITLAB_URL), or any git URL
      (https/git/ssh/file). Per-repo tokens via token_env, multi-key pools to dodge rate limits.
  - icon: 🧊
    title: Stateless by design
    details: >-
      No database. config/repos.php is the source of truth; data/ (Zoekt shards + shallow git clones) is a
      disposable build artifact rebuilt from scratch by make rebuild.
  - icon: ☸️
    title: Kubernetes sidecar
    details: >-
      Deploy as a two-container pod — your PHP app plus zoekt-webserver sharing an emptyDir volume. New shards
      are hot-reloaded by fsnotify, no sidecar restart needed.
  - icon: 🎟️
    title: Multi-token pool
    details: >-
      A per-provider pool of API keys (config/tokens.php + GITHUB_TOKENS / GITLAB_TOKENS / <PROVIDER>_TOKENS CSV
      env vars) with round-robin dispatch and automatic failover on 403/429 rate limits.
  - icon: 📦
    title: MIT licensed
    details: >-
      Free forever. Single multi-stage Docker image, Docker Compose stack, Kubernetes manifests, and a PHP matrix
      CI (8.4 / 8.6) publishing to GHCR on every v* tag.
---
