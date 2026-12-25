import { readdirSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vitepress'

const repository = 'https://github.com/benforge/bookstack-full-mcp'
const base = '/bookstack-full-mcp/'

// The guide in docs/guide is the only source of the guide pages. The sidebar follows the list of its index page.
const guide = new URL('../../docs/guide/', import.meta.url)
const read = (page: string) => readFileSync(new URL(page, guide), 'utf8')
const guidePages = [...read('index.md').matchAll(/^(?:\d+\.|-) \[([^\]]+)\]\(([\w-]+)\.md\)/gm)]
    .map(([, text, page]) => ({ text, link: `/docs/guide/${page}` }))
// The pages at the root of the repository that the guide links to, such as the release notes.
const linkedPages = new Set(readdirSync(guide).filter((name) => name.endsWith('.md'))
    .flatMap((name) => [...read(name).matchAll(/\]\(\.\.\/\.\.\/([\w.-]+\.md)[#)]/g)].map(([, page]) => page)))

export default defineConfig({
    lang: 'en-US',
    title: 'BookStack Full MCP',
    description: 'Let an AI client read, search, change, and export BookStack content with your own BookStack account.',
    base,
    srcDir: '..',
    // The site pages are the home page, the guide, and the pages that the guide links to. All other files are excluded.
    srcExclude: [`!(${['docs', 'site', ...linkedPages].join('|')})/**`, 'docs/!(guide)/**', 'site/!(index.md)/**'],
    rewrites: { 'site/index.md': 'index.md' },
    vite: {
        publicDir: 'site/public',
        // The guide is outside the site folder: its pages take Vue from the site dependencies.
        resolve: { alias: { vue: fileURLToPath(new URL('../node_modules/vue', import.meta.url)) } },
    },
    head: [['link', { rel: 'icon', type: 'image/svg+xml', href: `${base}logo.svg` }]],
    themeConfig: {
        logo: { src: '/logo.svg', alt: '' },
        nav: [
            { text: 'Install', link: '/docs/guide/install' },
            { text: 'Connect', link: '/docs/guide/connect' },
            { text: 'Guide', link: '/docs/guide/' },
        ],
        sidebar: {
            '/docs/guide/': [{ text: 'Guide', link: '/docs/guide/', items: guidePages }],
        },
        socialLinks: [{ icon: 'github', link: repository, ariaLabel: 'BookStack Full MCP on GitHub' }],
        search: { provider: 'local' },
        footer: { message: `Released under the <a href="${repository}/blob/main/LICENSE">AGPL-3.0-only</a> license.` },
    },
})
