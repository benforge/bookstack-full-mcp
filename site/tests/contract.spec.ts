import { expect, test } from '@playwright/test'
import { build, type Changes } from './copy'
import { demonstration } from './home-source'

// Builds the site in a copy of its sources, after a change to one source file. The contract of the sources of
// the home page is in CONTRIBUTING.md, section "Sources of the home page".

const features = [
    '## Features',
    '',
    '- **Your own account.** Each call uses [your BookStack account](docs/guide/connect.md).',
    '- **Inside BookStack.** The module [runs in BookStack](docs/guide/install.md).',
    '- **All routes.** It covers [the REST routes](docs/routes.md).',
    '- **Only the tools you need.** An administrator [turns off tool families](docs/guide/install.md#turn-off-tool-families).',
    '',
].join('\n')

const homeFeatures = [
    'features:',
    ...['Find', 'Write', 'Export', 'Administer'].flatMap((title) => [`  - title: ${title}`, `    details: ${title} the content.`, '    link: /docs/guide/use']),
    '',
].join('\n')

// The README without its features and its demonstration, and the home page without its features: each scenario
// adds the parts that it needs, whatever the sources of the repository have now.
const withoutFeatures = (readme: string) => readme.replace(/^## Features[ \t]*\n[\s\S]*?(?=^## )/m, '')
const withoutDemonstration = (readme: string) => readme.replace(/^!\[[^\]]*\]\(docs\/media\/demonstration-1\.gif\)\n(?:.+\n)*\n?/m, '')
const withoutHomeFeatures = (home: string) => home.replace(/^features:\n(?: {2}.*\n)+/m, '')
const withHomeFeatures = (home: string) => withoutHomeFeatures(home).replace(/^---\n/, `---\n${homeFeatures}`)

// Adds a section before the "Quick start" section of the README.
const beforeQuickStart = (text: string) => (readme: string) => readme.replace(/^## Quick start$/m, `${text}\n## Quick start`)

// The changes of a scenario, after the README and the home page lose the parts that the scenario does not give.
// Without a change to the home page, the home page has its own features.
function scenario(changes: Changes = {}): Changes {
    const readme = changes['README.md'] ?? ((text: string) => text)
    const home = changes['site/index.md'] ?? withHomeFeatures
    return {
        ...changes,
        'README.md': (text) => readme(withoutDemonstration(withoutFeatures(text))),
        'site/index.md': (text) => home(withoutHomeFeatures(text)),
        [demonstration]: changes[demonstration] ?? null,
    }
}

const broken: { name: string, source: string, changes: Changes }[] = [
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
    const result = build(test.info().outputPath('copy'), scenario({
        'README.md': beforeQuickStart(`![${alt}](${demonstration})\n\n${features}`),
        'site/index.md': (home) => home,
    }), { [demonstration]: gif })
    expect(result.status, result.output).toBe(0)
    expect(result.home).toMatch(new RegExp(`<img[^>]+alt="${alt}"`))
    const titles = [...result.home.matchAll(/<h3[^>]*>([\s\S]*?)<\/h3>/g)].map(([, html]) => html.replace(/<[^>]*>/g, '').trim())
    expect(titles).toEqual(['Your own account', 'Inside BookStack', 'All routes', 'Only the tools you need'])
})

for (const { name, source, changes } of broken) {
    test(`stops the build and names ${source} for ${name}`, () => {
        const result = build(test.info().outputPath('copy'), scenario(changes))
        expect(result.status, result.output).not.toBe(0)
        expect(result.output).toContain(`${source}:`)
    })
}
