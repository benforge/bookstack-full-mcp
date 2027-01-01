import { existsSync } from 'node:fs'
import { join } from 'node:path'
import { fences, read, root, site } from './source'

// The texts that the home page must show, read from their sources as a reader sees them on GitHub.
// This is a second, simple reading of the contract in CONTRIBUTING.md, independent of the site code.

export const demonstration = 'docs/media/demonstration-1.gif'
export const repository = 'https://github.com/benforge/bookstack-full-mcp'

const readme = () => read(join(root, 'README.md'))
const install = () => read(join(root, 'docs/guide/install.md'))

// The text of inline Markdown: link texts without their targets, no emphasis or code marks.
export function plain(markdown: string): string {
    return markdown.replace(/!?\[([^\]]*)\]\([^)]*\)/g, '$1').replace(/\*\*|`/g, '').replace(/\s+/g, ' ').trim()
}

// The level 1 and 2 sections of a Markdown file: the title of each (empty for level 1), the position of its title
// line in the text, and its lines after the title, up to the next level 1 or 2 title or the end of the file.
// A title is a line of "#" or "##", a space and its text, with end spaces or closing "#" marks as GitHub allows.
// A line in a fence is not a title: a fence ends on a line of the same mark, at least as long as its opening.
function sections(markdown: string): { title: string, start: number, lines: string[] }[] {
    const parts: { title: string, start: number, lines: string[] }[] = []
    let fence = ''
    let start = 0
    for (const line of markdown.split('\n')) {
        const mark = line.match(/^ *(`{3,}|~{3,})/)?.[1]
        if (mark && !fence) fence = mark
        else if (mark && mark[0] === fence[0] && mark.length >= fence.length && line.trim() === mark) fence = ''
        const heading = fence || mark ? null : line.match(/^ {0,3}(##?)(?:[ \t]+(.*?))?(?:[ \t]+#+)?[ \t]*$/)
        if (heading) parts.push({ title: heading[1] === '##' ? heading[2] ?? '' : '', start, lines: [] })
        else parts.at(-1)?.lines.push(line)
        start += line.length + 1
    }
    return parts
}

// The text of a level 2 section, without its title.
function section(markdown: string, title: string): string | undefined {
    return sections(markdown).find((part) => part.title === title)?.lines.join('\n')
}

// The Markdown file without its level 2 section with this title, from its title line up to the next level 1 or 2 title.
export function withoutSection(markdown: string, title: string): string {
    const parts = sections(markdown)
    const index = parts.findIndex((part) => part.title === title)
    if (index < 0) return markdown
    return markdown.slice(0, parts[index].start) + markdown.slice(parts[index + 1]?.start ?? markdown.length)
}

export interface Badge {
    label: string
    image: string
    link: string
}

export function badges(): Badge[] {
    return [...readme().matchAll(/^\[!\[([^\]]+)\]\(([^)\s]+)\)\]\(([^)\s]+)\)$/gm)]
        .map(([, label, image, link]) => ({ label, image, link }))
}

export function title(): string {
    return readme().match(/^# (.+)$/m)![1]
}

// The first paragraph after the title and the badges.
export function hook(): string {
    const paragraphs = readme().split(/\n\s*\n/).map((text) => text.trim())
    return plain(paragraphs.find((text) => !text.startsWith('# ') && !text.startsWith('[![')) ?? '')
}

// The alternative text of demonstration n° 1 in the README, if the README shows it.
export function demonstrationAlt(): string | undefined {
    return readme().match(/!\[([^\]]+)\]\(docs\/media\/demonstration-1\.gif\)/)?.[1]
}

export interface Feature {
    title: string
    text: string
}

// The file that gives the features: the README when it has a "## Features" section, else the home page.
export function featureSource(): 'README.md' | 'site/index.md' {
    return section(readme(), 'Features') === undefined ? 'site/index.md' : 'README.md'
}

// The features of the README, or the features of the home page while the README has none.
export function features(): Feature[] {
    const list = section(readme(), 'Features')
    if (list !== undefined) {
        return [...list.matchAll(/^- \*\*(.+?)\.\*\* (.+(?:\n {2}.+)*)$/gm)]
            .map(([, title, text]) => ({ title, text: plain(text) }))
    }
    // A YAML value in double quotes, such as a text with ": ", without a backslash reads as a JSON string.
    const value = (text: string) => (text.startsWith('"') ? JSON.parse(text) as string : text)
    const home = read(join(site, 'index.md'))
    return [...home.matchAll(/^ {2}- title: (.+)\n {4}details: (.+)$/gm)].map(([, title, text]) => ({ title, text: value(text) }))
}

export interface Step {
    text: string
    code?: string
}

// The numbered steps of "Install the ZIP": the first paragraph of each step and its first code block.
export function steps(): Step[] {
    const list = section(install(), 'Install the ZIP') ?? ''
    return list.split(/^\d+\. /m).slice(1).map((item) => ({
        text: plain(item.split(/\n\s*\n/)[0]),
        code: fences(item)[0]?.code,
    }))
}

// The paragraphs and list items of the sources, which the home page must not repeat.
export function sourceTexts(): string[] {
    return [readme(), install()]
        .flatMap((markdown) => markdown.split(/\n\s*\n|\n(?=\d+\. |- )/))
        .map(plain)
        .filter((text) => text.length > 40 && !text.startsWith('#'))
}

// The local file that a link of the README points to on GitHub, or undefined for another site.
export function repositoryFile(link: string): string | undefined {
    const prefix = `${repository}/blob/main/`
    if (!link.startsWith(prefix)) return undefined
    return new URL(link).pathname.slice(new URL(prefix).pathname.length)
}

export function fileExists(path: string): boolean {
    return existsSync(join(root, path))
}
