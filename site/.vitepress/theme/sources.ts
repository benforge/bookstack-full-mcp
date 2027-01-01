import { posix } from 'node:path'
import type { MarkdownRenderer } from 'vitepress'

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

// The Markdown parser of the site: the markdown-it instance that VitePress makes with createMarkdownRenderer.
// The reader takes the structure of the sources from its tokens, as the pages of the site and GitHub read it
// (CommonMark): a code block, a fence of any length, or an indent has the same meaning here.
// Tokens: https://markdown-it.github.io/markdown-it/#Token
export type MarkdownParser = Pick<MarkdownRenderer, 'parse'>
type Token = ReturnType<MarkdownParser['parse']>[number]

// The blocks at the top level of a Markdown file, each with its tokens from its opening token to its closing token.
function blocks(md: MarkdownParser, markdown: string): Token[][] {
    const result: Token[][] = []
    for (const token of md.parse(markdown, {})) {
        if (token.level === 0 && token.nesting !== -1) result.push([token])
        else result.at(-1)?.push(token)
    }
    return result
}

// The text of the first paragraph or title in these tokens, without the Markdown marks of its block.
const text = (tokens: Token[]) => tokens.find((token) => token.type === 'inline')?.content ?? ''
const heading = (block: Token[], tags: string[]) => block[0].type === 'heading_open' && tags.includes(block[0].tag)
// The first line of a block in the source, for the errors.
const line = (markdown: string, block: Token[]) => markdown.split('\n')[block[0].map?.[0] ?? 0].trim()

const join = (lines: string) => lines.split('\n').map((line) => line.trim()).filter(Boolean).join(' ')

// The level 1 title of a Markdown file. A "#" line in a code block is not a title.
export function pageTitle(md: MarkdownParser, markdown: string, source: string): string {
    const title = blocks(md, markdown).find((block) => heading(block, ['h1']))
    if (!title || !text(title).trim()) throw new SourceError(source, 'no level 1 title "# TITLE" with a text')
    return text(title).trim()
}

// The blocks of the level 2 section with this title, up to the next level 1 or 2 title.
function section(md: MarkdownParser, markdown: string, title: string, source: string): Token[][] | undefined {
    const sections: { title?: string, blocks: Token[][] }[] = []
    for (const block of blocks(md, markdown)) {
        if (heading(block, ['h1', 'h2'])) sections.push({ title: block[0].tag === 'h2' ? text(block).trim() : undefined, blocks: [] })
        else sections.at(-1)?.blocks.push(block)
    }
    const found = sections.filter((part) => part.title === title)
    if (found.length > 1) throw new SourceError(source, `the file has ${found.length} "## ${title}" sections, not one`)
    return found[0]?.blocks
}

// The items of a list block, each with its tokens, from its opening token to its closing token.
function items(list: Token[]): Token[][] {
    const result: Token[][] = []
    for (const token of list.slice(1, -1)) {
        if (token.type === 'list_item_open' && token.level === list[0].level + 1) result.push([token])
        else result.at(-1)?.push(token)
    }
    return result
}

const badgeLine = /^\[!\[([^\]]+)\]\(([^)\s]+)\)\]\(([^)\s]+)\)$/

function badges(block: string, resolve: LinkResolver): Badge[] {
    return block.split('\n').map((line) => {
        const match = line.match(badgeLine)
        if (!match) throw new SourceError('README.md', `the line "${line}" after the title is not a badge [![LABEL](IMAGE)](LINK)`)
        return { label: match[1], image: match[2], href: resolve(match[3], 'README.md') }
    })
}

function demonstration(md: MarkdownParser, markdown: string, exists: (path: string) => boolean, resolve: LinkResolver): Demonstration | undefined {
    const image = new RegExp(`^!\\[([^\\]]*)\\]\\(${demonstrationFile.replace(/[.]/g, '\\.')}\\)$`)
    const shown = md.parse(markdown, {}).filter((token) => token.type === 'inline' && token.content.includes(demonstrationFile))
    if (shown.length === 0) {
        if (exists(demonstrationFile)) throw new SourceError('README.md', `${demonstrationFile} exists, but the README does not show it`)
        return undefined
    }
    if (shown.length > 1) throw new SourceError('README.md', `the README shows ${demonstrationFile} more than once`)
    const [first, ...caption] = shown[0].content.split('\n')
    const alt = first.trim().match(image)?.[1]
    if (!alt) throw new SourceError('README.md', `${demonstrationFile} must be alone on its line, with an alternative text: ![TEXT](${demonstrationFile})`)
    if (!exists(demonstrationFile)) throw new SourceError('README.md', `the README shows ${demonstrationFile}, which does not exist`)
    return { alt, caption: inline(join(caption.join('\n')), 'README.md', resolve) }
}

function features(md: MarkdownParser, markdown: string, resolve: LinkResolver): Feature[] | undefined {
    const parts = section(md, markdown, 'Features', 'README.md')
    if (parts === undefined) return undefined
    const [list, ...others] = parts
    const bullets = list?.[0].type === 'bullet_list_open' && list[0].markup === '-'
    const outside = bullets ? others[0] : list
    if (outside) throw new SourceError('README.md', `the "## Features" section has the line "${line(markdown, outside)}", which is not in its list`)
    const features = (bullets ? items(list) : []).map((item) => {
        const blocks = item.filter((token) => token.level === item[0].level + 1 && token.nesting !== -1)
        const match = join(text(item)).match(/^\*\*([^*]+?)\.\*\* (.+)$/)
        if (!match || blocks.length !== 1 || blocks[0].type !== 'paragraph_open') {
            throw new SourceError('README.md', `the "## Features" item "${line(markdown, item)}" is not "- **Title.** Text"`)
        }
        // Markdown joins a line without indent to the item, but the contract wants two spaces before each line that wraps.
        const [first, end] = item[0].map ?? [0, 0]
        const wrong = markdown.split('\n').slice(first + 1, end).find((source) => source.trim() && !source.startsWith('  '))
        if (wrong !== undefined) throw new SourceError('README.md', `the "## Features" section has the line "${wrong.trim()}", which is not in its list`)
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

export function readme(md: MarkdownParser, markdown: string, exists: (path: string) => boolean, resolve: LinkResolver): Readme {
    const [title, badgeBlock, hook] = blocks(md, markdown)
    if (!title || !heading(title, ['h1']) || !text(title).trim()) {
        throw new SourceError('README.md', 'the file does not start with a "# " title on one line')
    }
    if (badgeBlock?.[0].type !== 'paragraph_open' || !text(badgeBlock).startsWith('[![')) {
        throw new SourceError('README.md', 'no badge line [![LABEL](IMAGE)](LINK) follows the title')
    }
    if (hook?.[0].type !== 'paragraph_open' || /^[!<]/.test(text(hook))) {
        throw new SourceError('README.md', 'the first paragraph after the title and the badges must be the hook')
    }
    return {
        title: text(title).trim(),
        badges: badges(text(badgeBlock), resolve),
        hook: inline(join(text(hook)), 'README.md', resolve),
        demonstration: demonstration(md, markdown, exists, resolve),
        features: features(md, markdown, resolve),
    }
}

// The numbered steps of "## Install the ZIP": the first paragraph of each step and its first code block.
export function installSteps(md: MarkdownParser, markdown: string, resolve: LinkResolver): Step[] {
    const source = 'docs/guide/install.md'
    const blocks_ = section(md, markdown, 'Install the ZIP', source)
    if (blocks_ === undefined) throw new SourceError(source, 'no "## Install the ZIP" section')
    const [list, ...notes] = blocks_
    if (list?.[0].type !== 'ordered_list_open' || list[0].markup !== '.') {
        throw new SourceError(source, 'the "## Install the ZIP" section does not start with a numbered list "1. "')
    }
    const broken = (at: string) => new SourceError(source, `the line "${at.trim()}" breaks the numbered list of "## Install the ZIP": `
        + 'start each step with "N. " and indent its other lines by three spaces')
    // After the list, the section can have notes: paragraphs without indent. Another block there is a step that breaks the list.
    const note = notes.find((block) => block[0].type !== 'paragraph_open')
    if (note) throw broken(line(markdown, note))
    // Each line of the section outside code that starts with a number is the first line of a step. Markdown joins
    // a step with a wrong form, such as "3.Make" or an indented "3. Make", to the text of the step before it.
    const lines = markdown.split('\n')
    const inCode = new Set(blocks_.flat().filter((token) => ['fence', 'code_block'].includes(token.type))
        .flatMap(({ map }) => (map ? lines.slice(map[0], map[1]).map((_, at) => map[0] + at) : [])))
    const steps = new Set(items(list).map((item) => item[0].map?.[0]))
    const end = Math.max(...blocks_.map((block) => block[0].map?.[1] ?? 0))
    for (let at = list[0].map?.[0] ?? 0; at < end; at++) {
        if (!inCode.has(at) && !steps.has(at) && /^\s*\d+[.)](?!\d)/.test(lines[at])) throw broken(lines[at])
    }
    return items(list).map((item, index) => {
        const number = index + 1
        if (Number(item[0].info) !== number) throw new SourceError(source, `step ${item[0].info} of "## Install the ZIP" must be step ${number}`)
        const paragraph = item.findIndex((token) => token.type === 'paragraph_open')
        if (paragraph < 0) throw new SourceError(source, `step ${number} of "## Install the ZIP" has no text`)
        const code = item.find((token) => token.type === 'fence')?.content.replace(/\n$/, '')
        return { html: inline(join(text(item.slice(paragraph))), source, resolve), code }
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
