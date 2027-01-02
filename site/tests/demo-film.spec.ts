import { expect, test } from '@playwright/test'
import { findWaits, frameKey, stillScreen } from '../../scripts/demo/film.mjs'

// The wait detection of the demonstration films, scripts/demo/film.mjs, with samples of Claude Code CLI 2.1.352 and
// BookStack v26.12.1, as the recorder reads them every 250 ms.
type Frame = { screen: string[], page: string }

// Claude Code calls the MCP server: the sign of the tool blinks, the call counter, the sign, the seconds and the
// tokens of the status line change.
const calling = [
    { tool: '● Calling bookstack-demo…', status: '✢ Swooping… (16s · ↓ 1.1k tokens)' },
    { tool: '  Calling bookstack-demo 2 times…', status: '✻ Swooping… (17s · ↓ 1.2k tokens)' },
    { tool: '● Calling bookstack-demo 3 times…', status: '· Swooping… (19s · ↓ 1.3k tokens · thinking)' },
    { tool: '  Calling bookstack-demo 4 times…', status: '✽ Swooping… (20s · ↓ 1.3k tokens · thought for 1s)' },
]

function screen(tool: string, status: string, extra: string[] = []): string[] {
    return [
        '❯ Turn these incident notes into a Disaster recovery book.',
        '',
        '● I will create the book, then one chapter per phase.',
        '',
        ...extra,
        tool,
        '',
        status,
        '',
        '────────────────────────────────────────────────────────────',
        '❯',
        '────────────────────────────────────────────────────────────',
        '  ⏵⏵ auto mode on (shift+tab to cycle) · esc to interrupt',
    ]
}

// A date of BookStack in the text of a page, as readPage of film.mjs gives it: between the marks U+E000 and U+E001.
function date(text: string): string {
    return `\u{E000}${text}\u{E001}`
}

// The book page of BookStack after a reload: the relative times of its dates grow. The content lines come after the
// title of the book.
function page(seconds: number, pages: string[] = [], content: string[] = []): string {
    return [
        'Disaster recovery',
        ...content,
        `Created ${date(`${seconds} seconds ago`)} by Morgan Lee`,
        'Recent Activity',
        ...pages.flatMap((name) => [`Morgan Lee created page ${name}`, date(`${seconds - 3} seconds ago`)]),
        'Morgan Lee created book Disaster recovery',
        date(`${seconds} seconds ago`),
        '1. Detect and assess',
    ].join('\n')
}

// A sample every 250 ms for each frame.
function samples(frames: Frame[]) {
    return frames.map((frame, index) => ({ time: index * 0.25, key: frameKey(frame.screen, frame.page) }))
}

// Four seconds of frames: each frame comes from make, with the index of the sample.
function seconds(make: (index: number) => Frame): Frame[] {
    return Array.from({ length: 16 }, (_, index) => make(index))
}

test.describe('wait detection of the demonstration films', () => {
    test('sees one image when only the status line of Claude Code and the relative times of BookStack change', () => {
        const frames = seconds((index) => {
            const { tool, status } = calling[index % calling.length]
            return { screen: screen(tool, status), page: page(17 + index) }
        })
        expect(new Set(frames.map((frame) => frameKey(frame.screen, frame.page))).size).toBe(1)
        expect(findWaits(samples(frames))).toEqual([{ from: 0.5, to: 3.25 }])
    })

    test('sees one image when a relative time of BookStack goes from seconds to minutes', () => {
        const before = frameKey(screen(calling[0].tool, calling[0].status), `Updated ${date('59 seconds ago')} by Morgan Lee`)
        expect(frameKey(screen(calling[1].tool, calling[1].status), `Updated ${date('1 minute ago')} by Morgan Lee`)).toBe(before)
    })

    test('sees one image when only the call counter of a tool summary line and the minutes of the status line change', () => {
        // Tool summary lines of Claude Code 2.1.352 that the terminal shows on two lines.
        const frames = seconds((index) => ({
            screen: screen(`${index % 2 ? ' ' : '●'} Reading 1 file, listing 1 directory, calling bookstack-demo ${index + 2} times,`,
                `${calling[index % calling.length].status.at(0)} Deliberating… (1m ${index + 10}s · ↓ 2.${index}k tokens${index % 2 ? ' · thinking' : ''})`,
                ['  running 1 shell command, recalling 1 memory…']),
            page: page(17 + index),
        }))
        expect(new Set(frames.map((frame) => frameKey(frame.screen, frame.page))).size).toBe(1)
        expect(findWaits(samples(frames))).toEqual([{ from: 0.5, to: 3.25 }])
    })

    test('sees one image when a tool summary line ends between two words of a part', () => {
        // Claude Code 2.1.352 wraps a long tool summary line at a space, also inside a part.
        const frames = seconds((index) => ({
            screen: screen('  shell command…', calling[index % calling.length].status,
                [`${index % 2 ? ' ' : '●'} Reading 1 file, listing 1 directory, calling bookstack-demo, running 1`]),
            page: page(17 + index),
        }))
        expect(new Set(frames.map((frame) => frameKey(frame.screen, frame.page))).size).toBe(1)
        expect(findWaits(samples(frames))).toEqual([{ from: 0.5, to: 3.25 }])
    })

    const changes: { kind: string, frame: (index: number) => Frame }[] = [
        {
            kind: 'a new page title in BookStack',
            frame: (index) => ({ screen: screen(calling[0].tool, calling[0].status), page: page(17 + index, index % 2 ? ['Checklist: restore'] : []) }),
        },
        {
            // The title and a date of the page have the same relative time, and both change.
            kind: 'a relative time that changes in a title of BookStack',
            frame: (index) => {
                const hours = index % 2 ? 22 : 17
                return { screen: screen(calling[0].tool, calling[0].status), page: page(17, [], [`Last backup failed ${hours} hours ago`, date(`${hours} hours ago`)]) }
            },
        },
        {
            kind: 'a relative time that changes in a paragraph of BookStack',
            frame: (index) => ({ screen: screen(calling[0].tool, calling[0].status), page: page(17 + index, [], [`The last restore test ran ${index % 2 ? 22 : 17} days ago, without errors.`]) }),
        },
        {
            // The new line takes the place of an empty line: the screen keeps its number of lines.
            kind: 'a new line of the conversation',
            frame: (index) => ({ screen: screen(calling[0].tool, calling[0].status, [index % 2 ? '● The book is ready.' : '']), page: page(17) }),
        },
        {
            kind: 'a new tool line',
            frame: (index) => ({ screen: screen(index % 2 ? '● Searching for 1 pattern, reading 1 file…' : calling[0].tool, calling[0].status), page: page(17) }),
        },
        {
            // A line that is not a status line of Claude Code: a number in parentheses after a word with an ellipsis.
            kind: 'a number that changes in parentheses in a line of the conversation',
            frame: (index) => ({ screen: screen(calling[0].tool, calling[0].status, [`● Retrying… (server ${index % 2 ? 22 : 17})`]), page: page(17) }),
        },
        {
            kind: 'a number that changes in parentheses after the sign of a status line',
            frame: (index) => ({ screen: screen(calling[0].tool, `✢ Retrying… (server ${index % 2 ? 22 : 17})`), page: page(17) }),
        },
        {
            // A line that is not a tool line of Claude Code: a counter of calls in a sentence.
            kind: 'a counter of calls that changes in a sentence of the conversation',
            frame: (index) => ({ screen: screen(calling[0].tool, calling[0].status, [`● I tried calling Support ${index % 2 ? 22 : 17} times, without success.`]), page: page(17) }),
        },
        {
            // Sentences that start with a verb of a tool summary line, but whose text is not a part of that line.
            kind: 'a counter of calls that changes in a sentence that starts like a tool line',
            frame: (index) => ({ screen: screen(calling[0].tool, calling[0].status, [`● Reading the report shows we tried calling Support ${index % 2 ? 22 : 17} times`]), page: page(17) }),
        },
        {
            kind: 'a counter of calls that changes in a sentence that starts and ends like a tool line',
            frame: (index) => ({ screen: screen(calling[0].tool, calling[0].status, [`● Running late after calling Support ${index % 2 ? 22 : 17} times…`]), page: page(17) }),
        },
        {
            kind: 'a hint to interrupt in a sentence of the conversation',
            frame: (index) => ({ screen: screen(calling[0].tool, calling[0].status, [`● Stop the restore with Enter${index % 2 ? ' · esc to interrupt' : ''}`]), page: page(17) }),
        },
        {
            kind: 'a new status line of Claude Code',
            frame: (index) => ({ screen: screen(calling[0].tool, index % 2 ? calling[0].status : ''), page: page(17) }),
        },
    ]
    for (const { kind, frame } of changes) {
        test(`does not cut ${kind}`, () => {
            const frames = seconds(frame)
            expect(frameKey(frames[1].screen, frames[1].page)).not.toBe(frameKey(frames[0].screen, frames[0].page))
            expect(findWaits(samples(frames))).toEqual([])
            // The recorder waits for the end of a request until the screen, as stillScreen gives it, stops changing.
            if (frames[1].screen.join('\n') !== frames[0].screen.join('\n')) {
                expect(stillScreen(frames[1].screen)).not.toBe(stillScreen(frames[0].screen))
            }
        })
    }
})
