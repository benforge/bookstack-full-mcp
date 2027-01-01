import { expect, test } from '@playwright/test'
import { spawnSync } from 'node:child_process'
import { cpSync, existsSync, mkdirSync, readdirSync, readFileSync, statSync, symlinkSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { demonstration } from './home-source'
import { linkedPages, read, root, site } from './source'

// Builds the site in a copy of its sources, after a change to one source file. The contract of the sources of
// the home page is in CONTRIBUTING.md, section "Sources of the home page".

const siteOutput = ['node_modules', '.vitepress/cache', '.vitepress/dist', 'test-results', 'captures']

interface Build {
    status: number | null
    output: string
    home: string
}

function build(folder: string, changes: Record<string, (text: string) => string>, files: Record<string, Buffer> = {}): Build {
    for (const path of ['README.md', 'docs/guide', ...linkedPages()]) cpSync(join(root, path), join(folder, path), { recursive: true })
    for (const entry of readdirSync(site, { recursive: true })) {
        const path = String(entry)
        if (!siteOutput.some((output) => path === output || path.startsWith(`${output}/`))) {
            const target = join(folder, 'site', path)
            if (statSync(join(site, path)).isDirectory()) mkdirSync(target, { recursive: true })
            else cpSync(join(site, path), target)
        }
    }
    symlinkSync(join(site, 'node_modules'), join(folder, 'site/node_modules'))
    for (const [path, change] of Object.entries(changes)) writeFileSync(join(folder, path), change(read(join(folder, path))))
    for (const [path, content] of Object.entries(files)) {
        mkdirSync(dirname(join(folder, path)), { recursive: true })
        writeFileSync(join(folder, path), content)
    }
    const result = spawnSync(process.execPath, [join(site, 'node_modules/vitepress/bin/vitepress.js'), 'build'], {
        cwd: join(folder, 'site'),
        encoding: 'utf8',
        timeout: 120_000,
    })
    const page = join(folder, 'site/.vitepress/dist/index.html')
    return { status: result.status, output: result.stdout + result.stderr, home: existsSync(page) ? readFileSync(page, 'utf8') : '' }
}

const features = [
    '## Features',
    '',
    '- **Your own account.** Each call uses [your BookStack account](docs/guide/connect.md).',
    '- **Inside BookStack.** The module [runs in BookStack](docs/guide/install.md).',
    '- **All routes.** It covers [the REST routes](docs/routes.md).',
    '- **Only the tools you need.** An administrator [turns off tool families](docs/guide/install.md#turn-off-tool-families).',
    '',
].join('\n')

// Adds a section before the "Quick start" section of the README.
const beforeQuickStart = (text: string) => (readme: string) => readme.replace(/^## Quick start$/m, `${text}\n## Quick start`)
const withoutHomeFeatures = (home: string) => home.replace(/^features:\n(?: {2}.*\n)+/m, '')

const broken: { name: string, source: string, changes: Record<string, (text: string) => string> }[] = [
    {
        name: 'features in the README and on the home page',
        source: 'site/index.md',
        changes: { 'README.md': beforeQuickStart(features) },
    },
    {
        name: 'three features',
        source: 'README.md',
        changes: { 'README.md': beforeQuickStart(features.replace(/^- \*\*All routes.*\n/m, '')), 'site/index.md': withoutHomeFeatures },
    },
    {
        name: 'a feature without a bold title',
        source: 'README.md',
        changes: { 'README.md': beforeQuickStart(features.replace('**All routes.**', 'All routes.')), 'site/index.md': withoutHomeFeatures },
    },
    {
        name: 'a feature without a link',
        source: 'README.md',
        changes: { 'README.md': beforeQuickStart(features.replace('[the REST routes](docs/routes.md)', 'the REST routes')), 'site/index.md': withoutHomeFeatures },
    },
    {
        name: 'a title without a hook',
        source: 'README.md',
        changes: { 'README.md': (readme) => readme.replace(/^(\[!\[.*\n)+\n/m, '$&## Overview\n\n') },
    },
    {
        name: 'a badge line that is not a linked image',
        source: 'README.md',
        changes: { 'README.md': (readme) => readme.replace(/^(\[!\[.*)$/m, '$1\n![Plain image](https://example.com/badge.svg)') },
    },
    {
        name: 'demonstration n° 1 that does not exist',
        source: 'README.md',
        changes: { 'README.md': beforeQuickStart(`![A client makes a book in BookStack](${demonstration})\n`) },
    },
    {
        name: 'no "Install the ZIP" section',
        source: 'docs/guide/install.md',
        changes: { 'docs/guide/install.md': (page) => page.replace(/^## Install the ZIP$/m, '## Install') },
    },
    {
        name: 'install steps that do not start at 1',
        source: 'docs/guide/install.md',
        changes: { 'docs/guide/install.md': (page) => page.replace(/^1\. Download the module ZIP/m, '2. Download the module ZIP') },
    },
]

test.describe.configure({ mode: 'parallel' })

test('builds the site from the sources as they are', () => {
    const result = build(test.info().outputPath('copy'), {})
    expect(result.status, result.output).toBe(0)
})

test('shows the features and demonstration n° 1 of the README when the README has them', () => {
    const alt = 'Claude Code makes a Disaster recovery book in BookStack'
    const gif = Buffer.from('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==', 'base64')
    const result = build(test.info().outputPath('copy'), {
        'README.md': beforeQuickStart(`![${alt}](${demonstration})\n\n${features}`),
        'site/index.md': withoutHomeFeatures,
    }, { [demonstration]: gif })
    expect(result.status, result.output).toBe(0)
    expect(result.home).toMatch(new RegExp(`<img[^>]+alt="${alt}"`))
    for (const title of ['Your own account', 'Inside BookStack', 'All routes', 'Only the tools you need']) {
        expect(result.home).toContain(`>${title}</h3>`)
    }
    expect(result.home).not.toContain('>Keep your permissions</h3>')
})

for (const { name, source, changes } of broken) {
    test(`stops the build and names ${source} for ${name}`, () => {
        const result = build(test.info().outputPath('copy'), changes)
        expect(result.status, result.output).not.toBe(0)
        expect(result.output).toContain(`${source}:`)
    })
}
