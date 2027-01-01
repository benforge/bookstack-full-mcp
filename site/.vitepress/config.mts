import { readdirSync, readFileSync } from 'node:fs'
import { basename } from 'node:path'
import { fileURLToPath } from 'node:url'
import tailwindcss from '@tailwindcss/vite'
import type { Plugin } from 'vite'
import { defineConfig, type MarkdownRenderer } from 'vitepress'
import { demonstrationFile, firstImage } from './theme/sources.ts'

export const repository = 'https://github.com/benforge/bookstack-full-mcp'
const base = '/bookstack-full-mcp/'

// The guide in docs/guide is the only source of the guide pages. The sidebar follows the list of its index page.
const guide = new URL('../../docs/guide/', import.meta.url)
const read = (page: string) => readFileSync(new URL(page, guide), 'utf8')
const guidePages = [...read('index.md').matchAll(/^(?:\d+\.|-) \[([^\]]+)\]\(([\w-]+)\.md\)/gm)]
    .map(([, text, page]) => ({ text, link: `/docs/guide/${page}` }))
// The pages at the root of the repository that the guide links to, such as the release notes.
const linkedPages = new Set(readdirSync(guide).filter((name) => name.endsWith('.md'))
    .flatMap((name) => [...read(name).matchAll(/\]\(\.\.\/\.\.\/([\w.-]+\.md)[#)]/g)].map(([, page]) => page)))

// Puts adjacent code blocks with a tab name, such as ```sh [Claude Code], in one VitePress group of tabs.
// The guide stays standard Markdown: GitHub ignores the tab name and shows the blocks one after the other.
function codeTabs(md: MarkdownRenderer) {
    md.core.ruler.after('block', 'code_tabs', (state) => {
        const tokens = state.tokens
        const tab = (index: number, level: number) =>
            tokens[index]?.type === 'fence' && tokens[index].level === level && /\[.+\]/.test(tokens[index].info)
        for (let start = 0; start < tokens.length; start++) {
            const level = tokens[start].level
            if (!tab(start, level)) continue
            let end = start
            while (tab(end + 1, level)) end++
            tokens.splice(end + 1, 0, new state.Token('container_code-group_close', 'div', -1))
            tokens.splice(start, 0, new state.Token('container_code-group_open', 'div', 1))
            start = end + 2
        }
    })
}

// With reduced motion, the home page shows a still image of demonstration n° 1 in place of the film. The build makes
// it from the film: the import of a GIF with the query ?still gives the URL of its first image. The plugin runs
// before the asset plugin of Vite, which would give the URL of the film. The emitted file and its URL follow
// https://vite.dev/guide/api-plugin and https://rollupjs.org/plugin-development/#file-urls.
function stillImage(): Plugin {
    let build = false
    return {
        name: 'bookstack-full-mcp:still-image',
        enforce: 'pre',
        configResolved(config) {
            build = config.command === 'build'
        },
        load(id) {
            const [file, query] = id.split('?')
            if (query !== 'still') return undefined
            const image = firstImage(readFileSync(file), demonstrationFile)
            if (!build) return `export default ${JSON.stringify(`data:image/gif;base64,${Buffer.from(image).toString('base64')}`)}`
            const reference = this.emitFile({ type: 'asset', name: `${basename(file, '.gif')}-still.gif`, source: image })
            return `export default import.meta.ROLLUP_FILE_URL_${reference}`
        },
    }
}

export default defineConfig({
    lang: 'en-US',
    title: 'BookStack Full MCP',
    description: 'Let an AI client read, search, change, and export BookStack content with your own BookStack account.',
    base,
    srcDir: '..',
    // The site pages are the home page, the guide, and the pages that the guide links to. All other files are excluded.
    srcExclude: [`!(${['docs', 'site', ...linkedPages].join('|')})/**`, 'docs/!(guide)/**', 'site/!(index.md)/**'],
    rewrites: { 'site/index.md': 'index.md' },
    markdown: { config: codeTabs },
    vite: {
        // Tailwind CSS for the home page, with its official Vite plugin. See site/.vitepress/theme/home.css.
        plugins: [tailwindcss(), stillImage()],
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
        footer: {
            message: 'Independent project, not affiliated with the <a href="https://codeberg.org/bookstack/bookstack">BookStack project</a>. BookStack® is a registered trade mark of Daniel Brown.',
            copyright: `Released under the <a href="${repository}/blob/main/LICENSE">AGPL-3.0-only</a> license. Written with AI coding agents.`,
        },
    },
})
