// Cuts the waits out of the raw video of a demonstration film, then writes
// film.mp4 and film.gif with ffmpeg. The GIF must stay under 10 MB, the size
// limit of an image in a GitHub README.
import { execFileSync } from 'node:child_process'
import { rmSync, statSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

export const maxGifBytes = 10 * 1024 * 1024
const frameRate = 25
// Frame rates to try for the GIF, from the best to the smallest file.
const gifFrameRates = [10, 8, 6]

// Texts that change on their own while the content stays the same. Each rule
// is for one kind of line of Claude Code 2.1.352, and replaces only the part
// that changes, so that a new line or a new title still changes the image. A
// line of another kind stays whole.
//
// The status line while Claude Code works, for example
// "✢ Deliberating… (1m 5s · ↓ 2.3k tokens · thinking)": its sign turns, and
// the time, the tokens and the thinking state in its parentheses change.
const statusLine = /^(\s*)[·✢*✶✻✽](\s+[^\s…]+…)(?: \((?:\d+m )?\d+s(?: · [↑↓] [\d.]+k? tokens)?(?: · (?:thinking|thought for \d+s))?\))?$/u
// A tool summary line, for example
// "● Reading 1 file, listing 1 directory, calling bookstack-demo 2 times,".
// The whole line is a list of parts, and each part has one of the forms
// below. A long line continues on the next line, and can end between two
// words of a part: "…, running 1", then "shell command…". A line that has
// another text, for example a sentence that starts with "Reading", is not a
// tool summary line.
const toolPart = '(?:[Cc]alling [^\\s,…]+(?: \\d+ times)?|[Rr]eading \\d+ files?|[Ll]isting \\d+ director(?:y|ies)|' +
    '[Ss]earching for \\d+ patterns?|[Rr]unning \\d+ shell commands?|[Rr]ecalling \\d+ memor(?:y|ies))'
const cutToolPart = '(?:[Cc]alling(?: [^\\s,…]+(?: \\d+)?)?|[Rr]eading(?: \\d+)?|[Ll]isting(?: \\d+)?|' +
    '[Ss]earching(?: for(?: \\d+)?)?|[Rr]unning(?: \\d+(?: shell)?)?|[Rr]ecalling(?: \\d+)?)'
const toolLine = new RegExp(`^(\\s*)(● )?((?:${toolPart}, )*(?:${toolPart}[,…]?|${cutToolPart}))$`, 'u')
// The counter of the calls to an MCP server in one part of a tool summary
// line. It grows while the tool runs: "Calling bookstack-demo…", then
// "Calling bookstack-demo 2 times…".
const callPart = /^([Cc]alling [^\s,…]+)(?: \d+ times)?([,…]?)$/u
// The status bar, with the hint that Claude Code shows while it works.
const statusBar = /^(\s*⏵⏵ .*?) · esc to interrupt$/u

// The sign in front of a tool that runs blinks, and the call counters change.
function stillToolLine(line) {
    const [, indent, sign, parts] = line.match(toolLine)
    const still = parts.split(', ').map((part) => part.replace(callPart, '$1 N times$2'))
    return `${indent}${sign ? '  ' : ''}${still.join(', ')}`
}

const terminalLines = [
    { line: statusLine, still: (line) => line.replace(statusLine, '$1$2') },
    { line: toolLine, still: stillToolLine },
    { line: statusBar, still: (line) => line.replace(statusBar, '$1') },
]
// The marks around the relative time of a BookStack date, for example
// "17 seconds ago", in the key of a page, and the escape character. In the
// key, each of these characters that the text of the page has becomes the
// escape character and its index in this list: only a date has the marks.
export const dateMarks = ['\u{E000}', '\u{E001}', '\u{E002}']
const markedDate = new RegExp(`${dateMarks[0]}[^${dateMarks.join('')}]*${dateMarks[1]}`, 'gu')

// The terminal screen without the texts that change on their own.
export function stillScreen(lines) {
    return lines.map((line) => {
        const kind = terminalLines.find(({ line: pattern }) => pattern.test(line))
        return kind ? kind.still(line) : line
    }).join('\n')
}

// Runs in the BookStack page, with dateMarks. Gives the text of the page, for
// the privacy check, and the key of the page, for the wait detection: the
// same rendered text, with the relative time of each BookStack date between
// the marks, and the characters of dateMarks of the text escaped.
export function readPage(marks) {
    const [open, close, escape] = marks
    const body = document.body
    if (!body) return { text: '', key: '' }
    // The elements of the BookStack v26.12.1 views that show a date: the
    // metadata of an entity (resources/views/entities/meta.blade.php, lines
    // 34, 42, 51 and 59), an activity (common/activity-list.blade.php, line 5,
    // and common/activity-item.blade.php, line 29) and a book card of a shelf
    // (entities/grid-item.blade.php, lines 13 and 14). Each one has the
    // absolute date in its title, in the format "Y-m-d H:i:s T" of
    // DateFormatter::absolute, and the relative time of
    // DateFormatter::relative in its text.
    const dates = '.entity-meta-item > span[title], .entity-meta-item > div > span[title], ' +
        '.activity-list-item > div > span.text-muted[title], .grid-card-footer > p > span[title]'
    const absolute = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} \S+$/u
    const relative = /\b\d+ (?:second|minute|hour|day|week|month|year)s? ago\b/u
    const text = body.innerText
    // The read marks the dates with two characters that the text does not
    // have, then the key gets dateMarks in their place.
    const free = []
    for (let code = open.codePointAt(0); free.length < 2; code++) {
        const char = String.fromCodePoint(code)
        if (!text.includes(char)) free.push(char)
    }
    const [start, end] = free
    const special = new RegExp(`[${[start, end, ...marks].join('')}]`, 'gu')
    const keyChar = (char) => {
        if (char === start) return open
        if (char === end) return close
        return `${escape}${marks.indexOf(char)}`
    }
    // The marks go in the text of the dates for the time of one read of
    // innerText. The page changes back before it can show them, because the
    // browser paints the page only after this function.
    const marked = []
    for (const element of body.querySelectorAll(dates)) {
        if (!absolute.test(element.title)) continue
        const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT)
        for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
            if (!relative.test(node.data)) continue
            marked.push([node, node.data])
            node.data = node.data.replace(relative, `${start}$&${end}`)
            break
        }
    }
    try {
        return { text, key: body.innerText.replace(special, keyChar) }
    } finally {
        for (const [node, data] of marked) node.data = data
    }
}

// The image of one sample, for the wait detection: the terminal screen and
// the key of the BookStack page, without the texts that change on their own.
// Only the dates of BookStack lose their relative time, and keep their marks:
// a title or a paragraph stays as it is.
export function frameKey(lines, pageKey) {
    const page = pageKey.replace(markedDate, `${dateMarks[0]}${dateMarks[1]}`)
    return `${stillScreen(lines)}\n\0\n${page}`
}

// A static part of the film longer than minWait seconds is a wait. The film
// keeps keep seconds of it, half at its start and half at its end.
export function findWaits(samples, { minWait = 2, keep = 1 } = {}) {
    const waits = []
    let start = 0
    for (let index = 1; index <= samples.length; index++) {
        if (index < samples.length && samples[index].key === samples[start].key) continue
        const end = samples[index - 1].time
        if (end - samples[start].time >= minWait) {
            waits.push({ from: samples[start].time + keep / 2, to: end - keep / 2 })
        }
        start = index
    }
    return waits
}

function ffmpeg(args) {
    execFileSync('ffmpeg', ['-hide_banner', '-loglevel', 'error', '-y', ...args], { stdio: ['ignore', 'inherit', 'inherit'] })
}

function keptParts(duration, cuts) {
    const parts = []
    let from = 0
    for (const cut of [...cuts].sort((a, b) => a.from - b.from)) {
        if (cut.from > from) parts.push([from, cut.from])
        from = Math.max(from, cut.to)
    }
    if (duration > from) parts.push([from, duration])
    return parts
}

function writeGif(folder) {
    const gif = join(folder, 'film.gif')
    for (const rate of gifFrameRates) {
        ffmpeg(['-i', join(folder, 'film.mp4'), '-vf',
            `fps=${rate},split[a][b];[a]palettegen=max_colors=128:stats_mode=diff[p];` +
            '[b][p]paletteuse=dither=bayer:bayer_scale=4:diff_mode=rectangle', gif])
        const bytes = statSync(gif).size
        if (bytes < maxGifBytes) return bytes
    }
    rmSync(gif)
    throw new Error(`The GIF is over 10 MB at ${gifFrameRates.at(-1)} frames per second. Make the film shorter.`)
}

// Writes film.mp4, film.gif and cuts.txt in the folder, and returns the report lines.
export function makeFilm(raw, duration, cuts, folder) {
    const parts = keptParts(duration, cuts)
    const select = parts.map(([from, to]) => `between(t,${from.toFixed(3)},${to.toFixed(3)})`).join('+')
    ffmpeg(['-i', raw, '-an', '-vf', `fps=${frameRate},select='${select}',setpts=N/${frameRate}/TB`,
        '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-crf', '23', '-movflags', '+faststart', join(folder, 'film.mp4')])
    const bytes = writeGif(folder)
    const kept = parts.reduce((total, [from, to]) => total + to - from, 0)
    const lines = [
        `Raw film: ${duration.toFixed(1)} s, film: ${kept.toFixed(1)} s, ${cuts.length} waits cut.`,
        'Cut waits:',
        ...cuts.map((cut) => `  cut at ${cut.from.toFixed(1)} s: ${(cut.to - cut.from).toFixed(1)} s`),
    ]
    writeFileSync(join(folder, 'cuts.txt'), lines.join('\n') + '\n')
    return [...lines, `GIF: film.gif, ${bytes} bytes, under 10 MB.`]
}
