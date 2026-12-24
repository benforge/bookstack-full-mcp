import { expect, test } from '@playwright/test'
import { existsSync, readdirSync } from 'node:fs'
import { join, relative } from 'node:path'
import { base, dist, guidePages, linkedPages, read, site } from './source'

function builtPages(folder: string): string[] {
    return readdirSync(folder, { withFileTypes: true, recursive: true })
        .filter((entry) => entry.isFile() && entry.name.endsWith('.html'))
        .map((entry) => relative(folder, join(entry.parentPath, entry.name)))
        .sort()
}

test('has a site configuration and a home page', () => {
    expect(existsSync(join(site, '.vitepress/config.mts')), 'Missing site/.vitepress/config.mts').toBe(true)
    expect(existsSync(join(site, 'index.md')), 'Missing site/index.md').toBe(true)
})

test('builds one page for each guide page and each page that the guide links to', () => {
    expect(existsSync(dist), 'Missing build output in site/.vitepress/dist').toBe(true)
    const expected = ['404.html', 'index.html', ...[...guidePages(), ...linkedPages()].map((page) => page.replace(/\.md$/, '.html'))]
    expect(builtPages(dist)).toEqual(expected.sort())
})

test('loads every built file from the base path of the project', () => {
    for (const page of builtPages(dist)) {
        const html = read(join(dist, page))
        for (const [, url] of html.matchAll(/\s(?:href|src)="(\/[^"]*)"/g)) {
            expect(url.startsWith(base), `${url} in ${page}`).toBe(true)
        }
    }
})

test('keeps the site dependencies for development and build only', () => {
    const manifest = JSON.parse(read(join(site, 'package.json')))
    expect(manifest.private).toBe(true)
    expect(manifest.dependencies).toBeUndefined()
    const lock = JSON.parse(read(join(site, 'package-lock.json')))
    for (const [path, entry] of Object.entries<{ dev?: boolean }>(lock.packages)) {
        if (path !== '') expect(entry.dev, `${path} in package-lock.json`).toBe(true)
    }
})
