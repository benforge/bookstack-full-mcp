import type { Page } from '@playwright/test'
import { spawnSync } from 'node:child_process'
import { cpSync, existsSync, mkdirSync, readdirSync, readFileSync, rmSync, statSync, symlinkSync, writeFileSync } from 'node:fs'
import { dirname, join, posix } from 'node:path'
import { base, linkedPages, read, root, site } from './source'

// Builds the site in a copy of its sources, after changes to some source files. The contract of the sources of
// the home page is in CONTRIBUTING.md, section "Sources of the home page".

const siteOutput = ['node_modules', '.vitepress/cache', '.vitepress/dist', 'test-results', 'captures']

// The files of the repository that the site reads.
const sources = () => ['README.md', 'docs/guide', 'docs/media', ...linkedPages()].filter((path) => existsSync(join(root, path)))

export interface Build {
    status: number | null
    output: string
    home: string
    dist: string
}

// A change gives the new text of a file from its text in the copy, or null to remove the file.
export type Changes = Record<string, ((text: string) => string) | null>

// Copies the site folder without its output folders. It does not read them: the other tests write in test-results.
function copySite(path: string, target: string) {
    mkdirSync(target, { recursive: true })
    for (const entry of readdirSync(join(site, path), { withFileTypes: true })) {
        const child = posix.join(path, entry.name)
        if (siteOutput.includes(child)) continue
        if (entry.isDirectory()) copySite(child, join(target, entry.name))
        else cpSync(join(site, child), join(target, entry.name))
    }
}

export function build(folder: string, changes: Changes, files: Record<string, Buffer> = {}): Build {
    for (const path of sources()) cpSync(join(root, path), join(folder, path), { recursive: true })
    copySite('', join(folder, 'site'))
    symlinkSync(join(site, 'node_modules'), join(folder, 'site/node_modules'))
    for (const [path, change] of Object.entries(changes)) {
        if (change === null) rmSync(join(folder, path), { force: true })
        else writeFileSync(join(folder, path), change(read(join(folder, path))))
    }
    for (const [path, content] of Object.entries(files)) {
        mkdirSync(dirname(join(folder, path)), { recursive: true })
        writeFileSync(join(folder, path), content)
    }
    const result = spawnSync(process.execPath, [join(site, 'node_modules/vitepress/bin/vitepress.js'), 'build'], {
        cwd: join(folder, 'site'),
        encoding: 'utf8',
        timeout: 120_000,
    })
    const dist = join(folder, 'site/.vitepress/dist')
    const page = join(dist, 'index.html')
    return { status: result.status, output: result.stdout + result.stderr, home: existsSync(page) ? readFileSync(page, 'utf8') : '', dist }
}

// The origin on which serve() gives the pages of a built copy to the browser of the test.
export const copyOrigin = 'http://copy.test'

// Serves the build output of a copy to the page, on the base path of the project, without a server.
export async function serve(page: Page, dist: string) {
    await page.route(`${copyOrigin}/**`, (route) => {
        const path = new URL(route.request().url()).pathname
        if (!path.startsWith(base)) return route.fulfill({ status: 404 })
        const file = join(dist, path.slice(base.length).replace(/(^|\/)$/, '$1index.html'))
        if (!existsSync(file) || statSync(file).isDirectory()) return route.fulfill({ status: 404 })
        return route.fulfill({ path: file })
    })
}
