import { expect, test } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { build, copyOrigin, serve, type Changes } from './copy'
import { demonstration } from './home-source'
import { base, site } from './source'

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
// The "## Features" section goes up to the next level 1 or 2 title or to the end of the file.
const withoutFeatures = (readme: string) => readme.replace(/^ {0,3}## +Features[ \t]*(?:#+[ \t]*)?(?:\n|$)[\s\S]*?(?=^ {0,3}##? |(?![\s\S]))/m, '')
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

// The install guide with this text in its "## Install the ZIP" section, whatever the steps of the guide are now.
const withInstallSection = (text: string) => (page: string) => page.replace(/^(## Install the ZIP\n\n)[\s\S]*?(?=^## |(?![\s\S]))/m, `$1${text}\n`)

// A valid list of three install steps and a note. The invalid cases change this list, not the steps of the guide.
const installList = [
    '1. Download [the module ZIP](https://github.com/benforge/bookstack-full-mcp/releases).',
    '2. Install the ZIP:',
    '',
    '   ```sh',
    '   php artisan bookstack:install-module MODULE_ZIP',
    '   ```',
    '',
    '   `MODULE_ZIP` is the path of the ZIP file.',
    '3. Make the route cache again:',
    '',
    '   ```sh',
    '   php artisan route:cache',
    '   ```',
    '',
    'Keep the module data private.',
    '',
].join('\n')
const withInstallList = (change: (list: string) => string) => withInstallSection(change(installList))

// A feature of the README, for the lists of more than four features. Its text wraps, as the contract allows.
const feature = (title: string) => `- **${title}.** It has\n  [a proof](docs/guide/use.md).\n`
const moreFeatures = (titles: string[]) => `${features}${titles.map(feature).join('')}\n`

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
        name: 'a feature line that wraps without its indent',
        source: 'README.md',
        changes: {
            'README.md': beforeQuickStart(features.replace(' [your BookStack account]', '\n[your BookStack account]')),
            'site/index.md': withoutHomeFeatures,
        },
    },
    {
        name: 'seven features',
        source: 'README.md',
        changes: { 'README.md': beforeQuickStart(moreFeatures(['Five', 'Six', 'Seven'])), 'site/index.md': withoutHomeFeatures },
    },
    {
        name: 'a "## Features" title with trailing spaces and a list that is not in the contract',
        source: 'README.md',
        changes: { 'README.md': beforeQuickStart('## Features  \n\n- Not a feature\n') },
    },
    {
        name: 'an empty "## Features" title at the end of the file without a line break',
        source: 'README.md',
        changes: { 'README.md': (readme) => readme.replace(/\n*$/, '\n\n## Features') },
    },
    {
        name: 'a second "## Features" section that is not in the contract',
        source: 'README.md',
        changes: { 'README.md': beforeQuickStart(`${features}\n## Features\n\n- Not a feature\n`), 'site/index.md': withoutHomeFeatures },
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
        changes: { 'docs/guide/install.md': withInstallList((list) => list.replace(/^1\. /m, '2. ')) },
    },
    {
        name: 'a numbered list of install steps that breaks before its last step',
        source: 'docs/guide/install.md',
        changes: { 'docs/guide/install.md': withInstallList((list) => list.replace(/^3\. /m, '3) ')) },
    },
    {
        name: 'an install guide without a "# " title',
        source: 'docs/guide/install.md',
        changes: { 'docs/guide/install.md': (page) => page.replace(/^# (.+)$/m, '## $1') },
    },
    {
        name: 'an install guide whose only "# " line is a comment in a code block',
        source: 'docs/guide/install.md',
        changes: { 'docs/guide/install.md': (page) => `${page.replace(/^# (.+)$/m, '## $1')}\n\`\`\`sh\n# Set permissions\n\`\`\`\n` },
    },
    {
        name: 'a "## Features" section after a Markdown example in a fence of four backticks',
        source: 'README.md',
        changes: { 'README.md': (readme) => `${readme}\n\`\`\`\`markdown\n\`\`\`\n\`\`\`\`\n\n## Features\n\n- Not a feature\n` },
    },
    {
        name: 'an install step whose number is indented like the text of the step before it',
        source: 'docs/guide/install.md',
        changes: { 'docs/guide/install.md': withInstallList((list) => list.replace(/^3\. /m, '   3. ')) },
    },
    {
        name: 'an install step without text',
        source: 'docs/guide/install.md',
        changes: { 'docs/guide/install.md': withInstallList((list) => list.replace(/^3\. [\s\S]*?(?=^\S)/m, '3. \n\n')) },
    },
    {
        name: 'an install step without a space after its number',
        source: 'docs/guide/install.md',
        changes: { 'docs/guide/install.md': withInstallList((list) => list.replace(/^3\. /m, '3.')) },
    },
]

test.describe.configure({ mode: 'parallel' })

test('removes from a README only its "## Features" section outside code', () => {
    const example = ['````markdown', '## Features', '', '- A sample', '````', '']
    const readme = (...section: string[]) => ['# Title', '', ...example, ...section, '## Quick start', ''].join('\n')
    expect(withoutFeatures(readme('## Features', '', '- **Feature 1.** See [the guide](docs/guide/use.md).', ''))).toBe(readme())
})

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

// A GIF of 2 s that plays in a loop, made with FFmpeg:
// ffmpeg -f lavfi -i "testsrc=size=80x48:rate=4:duration=2" -vf "split[a][b];[a]palettegen=max_colors=32[p];[b][p]paletteuse" -loop 0 animated.gif
const part = (page: import('@playwright/test').Page) => page.locator('#home > section[data-section="demonstration"] img')
const film = () => readFileSync(join(site, 'tests/fixtures/animated.gif'))

test('shows a still image of demonstration n° 1 with reduced motion, and the film without it', async ({ browser }) => {
    const alt = 'A test animation that plays in a loop'
    const result = build(test.info().outputPath('copy'), scenario({
        'README.md': beforeQuickStart(`![${alt}](${demonstration})\n`),
    }), { [demonstration]: film() })
    expect(result.status, result.output).toBe(0)
    // The number of different images in five screenshots of the demonstration, 360 ms apart.
    const images = async (reducedMotion: 'reduce' | 'no-preference') => {
        const context = await browser.newContext({ reducedMotion })
        const page = await context.newPage()
        await serve(page, result.dist)
        await page.goto(`${copyOrigin}${base}`)
        const image = part(page)
        await expect(image).toHaveAttribute('alt', alt)
        await expect(image).toHaveJSProperty('complete', true)
        const shots = new Set<string>()
        for (let shot = 0; shot < 5; shot++) {
            if (shot > 0) await page.waitForTimeout(360)
            shots.add((await image.screenshot()).toString('base64'))
        }
        await context.close()
        return shots.size
    }
    expect(await images('reduce'), 'Images of the demonstration with reduced motion').toBe(1)
    expect(await images('no-preference'), 'Images of the demonstration without reduced motion').toBeGreaterThan(1)
})

test('shows six features of the README', () => {
    const result = build(test.info().outputPath('copy'), scenario({
        'README.md': beforeQuickStart(moreFeatures(['Five', 'Six'])),
        'site/index.md': (home) => home,
    }))
    expect(result.status, result.output).toBe(0)
    const titles = [...result.home.matchAll(/<h3[^>]*>([\s\S]*?)<\/h3>/g)].map(([, html]) => html.replace(/<[^>]*>/g, '').trim())
    expect(titles).toEqual(['Your own account', 'Inside BookStack', 'All routes', 'Only the tools you need', 'Five', 'Six'])
})

test('shows any number of install steps, and not the note after the last step', () => {
    const steps = [
        '1. Download [the module ZIP](https://github.com/benforge/bookstack-full-mcp/releases).',
        '2. Install the ZIP:',
        '',
        '   ```sh',
        '   php artisan bookstack:install-module MODULE_ZIP',
        '   ```',
        '',
        '   `MODULE_ZIP` is the path of the ZIP file.',
        '',
        'Keep the module data private.',
        '',
    ].join('\n')
    const result = build(test.info().outputPath('copy'), scenario({ 'docs/guide/install.md': withInstallSection(steps) }))
    expect(result.status, result.output).toBe(0)
    expect(result.home).toContain('Install in 2 steps')
    expect(result.home).toContain('php artisan bookstack:install-module MODULE_ZIP')
    expect(result.home).not.toContain('Keep the module data private')
})

for (const { name, source, changes } of broken) {
    test(`stops the build and names ${source} for ${name}`, () => {
        const result = build(test.info().outputPath('copy'), scenario(changes))
        expect(result.status, result.output).not.toBe(0)
        expect(result.output).toContain(`${source}:`)
    })
}
