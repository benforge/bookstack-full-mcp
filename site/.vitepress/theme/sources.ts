import { posix } from 'node:path'

// Reads the texts of the home page from their single sources: the README and the install guide.
// The contract of these sources is in CONTRIBUTING.md, section "Sources of the home page".
// A source that does not follow it stops the build with an error that starts with the path of the source.

export interface Feature {
    title: string
    html: string
}

export interface Step {
    html: string
    code?: string
}

export interface Badge {
    label: string
    image: string
    href: string
}

export interface Demonstration {
    alt: string
    caption: string
}

export interface Readme {
    title: string
    badges: Badge[]
    hook: string
    demonstration?: Demonstration
    features?: Feature[]
}

// The path of demonstration n° 1, from the root of the repository. The README and the site show this file.
export const demonstrationFile = 'docs/media/demonstration-1.gif'

// Gives the URL of a link of a source file: a page of the site, or the file on GitHub.
export type LinkResolver = (target: string, source: string) => string

export class SourceError extends Error {
    constructor(source: string, problem: string) {
        super(`${source}: ${problem}. See "Sources of the home page" in CONTRIBUTING.md.`)
    }
}

const escape = (text: string) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')

// Renders the inline Markdown of the sources: code spans, bold text, and links.
export function inline(markdown: string, source: string, resolve: LinkResolver): string {
    return markdown.split(/(`[^`]+`)/).map((part) => {
        if (/^`[^`]+`$/.test(part)) return `<code>${escape(part.slice(1, -1))}</code>`
        return escape(part)
            .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
            .replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (_, text: string, target: string) => `<a href="${resolve(target, source)}">${text}</a>`)
    }).join('')
}

export function siteLinks(base: string, pages: string[], repository: string): LinkResolver {
    return (target, source) => {
        if (/^[a-z]+:/i.test(target)) return target
        const [path, fragment] = target.split('#')
        const file = path ? posix.normalize(posix.join(posix.dirname(source), path)) : source
        const hash = fragment ? `#${fragment}` : ''
        if (file.endsWith('.md') && pages.includes(file)) return `${base}${file.replace(/\.md$/, '.html')}${hash}`
        return `${repository}/blob/main/${file}${hash}`
    }
}

// The level 1 and 2 titles of a Markdown file and the text after each, as GitHub reads them: a title is a line of
// at most three spaces, "#" or "##", then a space or the end of the line. Closing "#" and end spaces are not part
// of it. A line in a fenced code block is not a title.
function sections(markdown: string): { level: number, title: string, text: string[] }[] {
    const parts: { level: number, title: string, text: string[] }[] = []
    let fenced = false
    for (const line of markdown.split('\n')) {
        if (/^\s*(```|~~~)/.test(line)) fenced = !fenced
        const heading = fenced ? null : line.match(/^ {0,3}(#{1,2})(?:[ \t]+(.*?))?[ \t]*$/)
        if (heading) parts.push({ level: heading[1].length, title: (heading[2] ?? '').replace(/(?:^|[ \t]+)#+$/, ''), text: [] })
        else parts.at(-1)?.text.push(line)
    }
    return parts
}

// The text of the level 2 section with this title, without its title, up to the next level 1 or 2 title.
function section(markdown: string, title: string, source: string): string | undefined {
    const found = sections(markdown).filter((part) => part.level === 2 && part.title === title)
    if (found.length > 1) throw new SourceError(source, `the file has ${found.length} "## ${title}" sections, not one`)
    return found[0]?.text.join('\n')
}

const paragraphs = (markdown: string) => markdown.split(/\n[ \t]*\n/).map((text) => text.trim()).filter(Boolean)
const join = (lines: string) => lines.split('\n').map((line) => line.trim()).filter(Boolean).join(' ')

const badgeLine = /^\[!\[([^\]]+)\]\(([^)\s]+)\)\]\(([^)\s]+)\)$/
const notParagraph = /^(#|-|\*|>|\||!|\d+\.|```|<)/

function badges(block: string, resolve: LinkResolver): Badge[] {
    return block.split('\n').map((line) => {
        const match = line.match(badgeLine)
        if (!match) throw new SourceError('README.md', `the line "${line}" after the title is not a badge [![LABEL](IMAGE)](LINK)`)
        return { label: match[1], image: match[2], href: resolve(match[3], 'README.md') }
    })
}

function demonstration(markdown: string, exists: (path: string) => boolean, resolve: LinkResolver): Demonstration | undefined {
    const image = new RegExp(`^!\\[([^\\]]*)\\]\\(${demonstrationFile.replace(/[.]/g, '\\.')}\\)$`)
    const shown = paragraphs(markdown).filter((text) => text.includes(demonstrationFile))
    if (shown.length === 0) {
        if (exists(demonstrationFile)) throw new SourceError('README.md', `${demonstrationFile} exists, but the README does not show it`)
        return undefined
    }
    if (shown.length > 1) throw new SourceError('README.md', `the README shows ${demonstrationFile} more than once`)
    const [line, ...caption] = shown[0].split('\n')
    const alt = line.match(image)?.[1]
    if (!alt) throw new SourceError('README.md', `${demonstrationFile} must be alone on its line, with an alternative text: ![TEXT](${demonstrationFile})`)
    if (!exists(demonstrationFile)) throw new SourceError('README.md', `the README shows ${demonstrationFile}, which does not exist`)
    return { alt, caption: inline(join(caption.join('\n')), 'README.md', resolve) }
}

function features(markdown: string, resolve: LinkResolver): Feature[] | undefined {
    const list = section(markdown, 'Features', 'README.md')?.trim()
    if (list === undefined) return undefined
    const items: string[] = []
    for (const line of list ? list.split('\n') : []) {
        if (line.startsWith('- ')) items.push(line)
        else if (items.length > 0 && (line === '' || line.startsWith('  '))) items[items.length - 1] += `\n${line}`
        else throw new SourceError('README.md', `the "## Features" section has the line "${line}", which is not in its list`)
    }
    const features = items.map((item) => {
        const match = join(item).match(/^- \*\*([^*]+?)\.\*\* (.+)$/)
        if (!match) throw new SourceError('README.md', `the "## Features" item "${item.split('\n')[0]}" is not "- **Title.** Text"`)
        if (!/\[[^\]]+\]\([^)\s]+\)/.test(match[2])) {
            throw new SourceError('README.md', `the "## Features" item "${match[1]}" has no link to its proof`)
        }
        return { title: match[1], html: inline(match[2], 'README.md', resolve) }
    })
    if (features.length < 4 || features.length > 6) {
        throw new SourceError('README.md', `the "## Features" section has ${features.length} items, not 4 to 6`)
    }
    return features
}

export function readme(markdown: string, exists: (path: string) => boolean, resolve: LinkResolver): Readme {
    const blocks = paragraphs(markdown)
    const title = blocks[0]?.match(/^# (.+)$/)?.[1]
    if (!title) throw new SourceError('README.md', 'the file does not start with a "# " title on one line')
    const badgeBlock = blocks[1]?.startsWith('[![') || blocks[1]?.startsWith('![') ? blocks[1] : undefined
    if (!badgeBlock) throw new SourceError('README.md', 'no badge line [![LABEL](IMAGE)](LINK) follows the title')
    const hook = blocks[2]
    if (!hook || notParagraph.test(hook)) throw new SourceError('README.md', 'the first paragraph after the title and the badges must be the hook')
    return {
        title,
        badges: badges(badgeBlock, resolve),
        hook: inline(join(hook), 'README.md', resolve),
        demonstration: demonstration(markdown, exists, resolve),
        features: features(markdown, resolve),
    }
}

// The numbered steps of "## Install the ZIP": the first paragraph of each step and its first code block.
export function installSteps(markdown: string, resolve: LinkResolver): Step[] {
    const source = 'docs/guide/install.md'
    const list = section(markdown, 'Install the ZIP', source)
    if (list === undefined) throw new SourceError(source, 'no "## Install the ZIP" section')
    const lines = list.replace(/^\n+/, '').split('\n')
    const items: string[][] = []
    let end = 0
    for (; end < lines.length; end++) {
        const line = lines[end]
        const item = line.match(/^(\d+)\. (.*)$/)
        if (item) {
            if (Number(item[1]) !== items.length + 1) throw new SourceError(source, `step ${item[1]} of "## Install the ZIP" must be step ${items.length + 1}`)
            items.push([item[2]])
        } else if (items.length > 0 && (line === '' || line.startsWith('   '))) {
            items[items.length - 1].push(line.slice(3))
        } else break
    }
    if (items.length === 0) throw new SourceError(source, 'the "## Install the ZIP" section does not start with a numbered list')
    // After the list, the section can have notes. A numbered or indented line there is a step that breaks the list.
    const broken = lines.slice(end).find((line) => /^\s*\d+[.)]/.test(line) || line.startsWith('   '))
    if (broken !== undefined) {
        throw new SourceError(source, `the line "${broken.trim()}" breaks the numbered list of "## Install the ZIP": `
            + 'start each step with "N. " and indent its other lines by three spaces')
    }
    return items.map((lines) => {
        const text = lines.join('\n')
        const code = text.match(/^```\S*\n([\s\S]*?)\n```$/m)?.[1]
        return { html: inline(join(paragraphs(text)[0]), source, resolve), code }
    })
}

// The first image of a GIF as a GIF of one image: the same header, screen and colors, the control block of the
// first image, the first image, and the end. The film of the home page starts with this image, so it is the same
// image in the browser. See the GIF89a specification: https://www.w3.org/Graphics/GIF/spec-gif89a.txt
export function firstImage(gif: Uint8Array, source: string): Uint8Array {
    const colors = (packed: number) => (packed & 0x80 ? 3 * 2 ** ((packed & 0x07) + 1) : 0)
    // The end of a list of data blocks: each block starts with its size, and a block of size 0 ends the list.
    const blocks = (start: number) => {
        let at = start
        while (at < gif.length && gif[at] !== 0) at += gif[at] + 1
        if (at >= gif.length) throw new SourceError(source, 'the GIF ends before the end of its first image')
        return at + 1
    }
    if (!['GIF87a', 'GIF89a'].includes(String.fromCharCode(...gif.subarray(0, 6)))) throw new SourceError(source, 'the file is not a GIF image')
    const screen = 13 + colors(gif[10])
    let control = new Uint8Array()
    for (let at = screen; at < gif.length;) {
        if (gif[at] === 0x21) {
            const end = blocks(at + 2)
            if (gif[at + 1] === 0xf9) control = gif.subarray(at, end)
            at = end
        } else if (gif[at] === 0x2c) {
            const end = blocks(at + 10 + colors(gif[at + 9]) + 1)
            return Buffer.concat([gif.subarray(0, screen), control, gif.subarray(at, end), Uint8Array.of(0x3b)])
        } else break
    }
    throw new SourceError(source, 'the GIF has no image')
}

export function hasHomeFeatures(home: string): boolean {
    return /^features:/m.test(home.split(/^---$/m)[1] ?? '')
}
