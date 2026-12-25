import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'

// The project base path of the site.
export const base = '/bookstack-full-mcp/'

export const root = resolve(import.meta.dirname, '../..')
export const site = resolve(import.meta.dirname, '..')
export const dist = join(site, '.vitepress/dist')
const guide = join(root, 'docs/guide')

export function read(path: string): string {
    return readFileSync(path, 'utf8')
}

// The Markdown files of the guide, relative to the root of the repository.
export function guidePages(): string[] {
    return readdirSync(guide)
        .filter((name) => name.endsWith('.md'))
        .sort()
        .map((name) => relative(root, join(guide, name)))
}

// The other Markdown files that the guide links to, such as the release notes.
export function linkedPages(): string[] {
    const targets = new Set<string>()
    for (const page of guidePages()) {
        for (const [, target] of read(join(root, page)).matchAll(/\]\(([^\s)#]+\.md)(?:#[^)]*)?\)/g)) {
            const path = relative(root, resolve(root, page, '..', target))
            if (!path.startsWith('docs/guide/') && existsSync(join(root, path))) targets.add(path)
        }
    }
    return [...targets].sort()
}

// The URL path of the page built from a Markdown file of the repository.
export function route(page: string): string {
    return base + page.replace(/\.md$/, '.html')
}

export function title(markdown: string): string {
    const heading = markdown.match(/^# (.+)$/m)
    if (!heading) throw new Error('The page has no title')
    return heading[1]
}

export interface Fence {
    language: string
    // The tab name in brackets after the language, such as [Claude Code]. GitHub does not show it.
    tab?: string
    code: string
}

// The fenced code blocks of a Markdown page, as a reader sees them on GitHub.
export function fences(markdown: string): Fence[] {
    const blocks: Fence[] = []
    const fence = /^( *)```(\S*)([^\n]*)\n([\s\S]*?)^\1```$/gm
    for (const [, indent, language, info, code] of markdown.matchAll(fence)) {
        const lines = code.replace(/\n$/, '').split('\n')
        const tab = info.match(/\[(.+)\]/)?.[1]
        blocks.push({ language, tab, code: lines.map((line) => line.slice(indent.length)).join('\n') })
    }
    return blocks
}
