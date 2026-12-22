import { defineConfig } from 'vitepress'

export default defineConfig({
  title: 'Gymie Docs',
  description: 'Documentation for Gymie, a Laravel-based gym and club management application.',
  cleanUrls: true,
  lastUpdated: true,

  head: [
    ['link', { rel: 'icon', type: 'image/svg+xml', href: '/favicon.svg' }],
    ['meta', { property: 'og:site_name', content: 'Gymie Docs' }],
    ['meta', { property: 'og:url', content: 'https://docs.gymie.in' }],
  ],

  themeConfig: {
    logo: { light: '/logo.svg', dark: '/logo-dark.svg' },
    siteTitle: false,

    nav: [
      { text: 'Website', link: 'https://www.gymie.in' },
      { text: 'Playground', link: 'https://playground.gymie.in/' },
    ],

    sidebar: [
      {
        text: 'Getting Started',
        items: [
          { text: 'Introduction', link: '/' },
          { text: 'Installation', link: '/getting-started/installation' },
          { text: 'Setup Wizard', link: '/getting-started/onboarding-wizard' },
        ],
      },
      {
        text: 'User Guide',
        items: [
          { text: 'Financial Dashboard', link: '/guide/financial-dashboard' },
        ],
      },
      {
        text: 'Developer Guide',
        items: [
          { text: 'Local Development', link: '/developer/local-development' },
          { text: 'Testing & Quality', link: '/developer/testing-and-quality' },
        ],
      },
      {
        text: 'API Reference',
        items: [
          { text: 'Overview & Endpoints', link: '/api/overview' },
        ],
      },
      {
        text: 'Deployment',
        items: [
          { text: 'Server Deployment', link: '/deployment/server-deployment' },
          { text: 'Docs Hosting', link: '/deployment/docs-hosting' },
        ],
      },
    ],

    search: {
      provider: 'local',
    },

    editLink: {
      pattern: 'https://github.com/lubusIN/gymie/edit/3.x/docs/:path',
      text: 'Edit this page on GitHub',
    },

    socialLinks: [
      { icon: 'github', link: 'https://github.com/lubusIN/gymie' },
    ],

    footer: {
      message: 'Released under the MIT License.',
      copyright: 'Built and maintained by <a href="https://lubus.in" target="_blank" rel="noreferrer">LUBUS</a>',
    },
  },
})
