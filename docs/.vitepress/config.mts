import { defineConfig } from 'vitepress'

export default defineConfig({
  title: 'CodeSearch',
  description: 'Self-hosted code search engine — Zoekt backend, Symfony 8.2 frontend. Search your GitHub/GitLab repositories from a single stateless container or a Kubernetes sidecar pod.',
  appearance: 'dark',
  lastUpdated: true,
  cleanUrls: true,

  srcDir: '.',

  themeConfig: {
    nav: [
      { text: 'Guide', link: '/guide/getting-started' },
      { text: 'Decisions', link: '/decisions' },
      { text: 'Changelog', link: 'https://github.com/FabienPapet/codesearch/blob/main/CHANGELOG.md' },
      { text: 'GitHub', link: 'https://github.com/FabienPapet/codesearch' },
    ],

    sidebar: {
      '/guide/': [
        {
          text: 'Guide',
          items: [
            { text: 'Getting Started', link: '/guide/getting-started' },
            { text: 'Configuration', link: '/guide/configuration' },
            { text: 'Query Syntax', link: '/guide/query-syntax' },
            { text: 'API', link: '/guide/api' },
            { text: 'API Keys', link: '/guide/api-keys' },
            { text: 'Webhooks', link: '/guide/webhooks' },
            { text: 'MCP', link: '/guide/mcp' },
            { text: 'MCP over HTTP', link: '/guide/mcp-http' },
            { text: 'Saved Searches', link: '/guide/saved-searches' },
            { text: 'Widget', link: '/guide/widget' },
            { text: 'Metrics', link: '/guide/metrics' },
            { text: 'OpenSearch', link: '/guide/opensearch' },
            { text: 'Doctor', link: '/guide/doctor' },
            { text: 'CLI Search', link: '/guide/cli-search' },
            { text: 'OpenAPI', link: '/guide/openapi' },
            { text: 'Badges', link: '/guide/badges' },
            { text: 'Status', link: '/guide/status' },
            { text: 'Rate Limiting', link: '/guide/rate-limiting' },
            { text: 'CORS', link: '/guide/cors' },
            { text: 'Deployment', link: '/guide/deployment' },
            { text: 'Testing', link: '/guide/testing' },
            { text: 'Releases', link: '/guide/releases' },
          ],
        },
      ],
    },

    outline: {
      level: [2, 3],
      label: 'On this page',
    },

    socialLinks: [
      { icon: 'github', link: 'https://github.com/FabienPapet/codesearch' },
    ],

    footer: {
      message: 'Released under the MIT License.',
      copyright: '🔮 100% vibecoded with Qwen4 (self-hosted).',
    },

    search: {
      provider: 'local',
      options: {
        translations: {
          button: {
            buttonText: 'Search docs',
            buttonAriaLabel: 'Search docs',
          },
        },
      },
    },

    docFooter: {
      prev: 'Previous',
      next: 'Next',
    },
  },
})
