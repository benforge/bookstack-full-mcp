import { expect, test } from '@playwright/test'
import { spawn, execFileSync, type ChildProcess } from 'node:child_process'
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs'
import { createServer, type Server } from 'node:http'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { root } from './source'

// The recorder of the demonstration films, scripts/demo/record.mjs, with a fake terminal and a fake BookStack page.
// It needs ttyd and ffmpeg, as CONTRIBUTING.md says.
const recorder = join(root, 'scripts/demo/record.mjs')
const maxGifBytes = 10 * 1024 * 1024

// Answers each line after 4 s without a change on the screen, with a busy line as Claude Code shows while it works.
// The recorder must wait for the answer, and cut the wait from the film.
const slowShell = [
    'bash', '--norc', '--noprofile', '-c',
    'echo "Fake assistant ready: demo=$IS_DEMO hide-cwd=$CLAUDE_CODE_HIDE_CWD claude.ai-servers=$ENABLE_CLAUDEAI_MCP_SERVERS";' +
    ' while IFS= read -r line; do echo "Working on: $line";' +
    ' printf "Thinking (esc to interrupt)"; sleep 4; printf "\\r\\033[K"; echo "Done: $line"; done',
]
// Shows a busy line and never ends the request.
const stuckShell = [
    'bash', '--norc', '--noprofile', '-c',
    'echo "Fake assistant ready"; read -r line; echo "Thinking (esc to interrupt)"; sleep 600',
]
// Shows a real-looking address at start-up.
const leakingShell = [
    'bash', '--norc', '--noprofile', '-c',
    'echo "Signed in as pat.doe@gmail.com"; while IFS= read -r line; do echo "Done: $line"; done',
]
// After each line, writes an address at the end of the row: the terminal cuts it after the @ sign.
const cuttingShell = [
    'bash', '--norc', '--noprofile', '-c',
    'echo "Fake assistant ready"; while IFS= read -r line; do columns=$(stty size | cut -d" " -f2);' +
    ' printf "%*s%s\\n" $((columns - 7)) "" "patdoe@gmail.com"; done',
]
// After each line, writes a JSON field on three lines: the key, the colon alone, then the value.
const fieldShell = [
    'bash', '--norc', '--noprofile', '-c',
    'echo "Fake assistant ready"; while IFS= read -r line; do printf \'{\\n  "access_token"\\n  :\\n  "%s"\\n}\\n\' "$TOKEN"; done',
]
// A fictitious token value.
const token = 'abc123def456ghi789jkl'
// After each line, writes a JSON password field on three lines, as json.dumps writes it.
const passwordShell = [
    'bash', '--norc', '--noprofile', '-c',
    'echo "Fake assistant ready"; while IFS= read -r line; do printf \'{\\n  "password"\\n  :\\n  "%s"\\n}\\n\' "$PASSWORD"; done',
]
// Fictitious passwords that the privacy check accepted before, and the parts of each that the output must not show.
const passwords = [
    { kind: 'a first character as a JSON surrogate pair', value: '\\ud83d\\ude00q7rT2mK9pLxW3sN8dQa4zYb', parts: ['ud83d', 'ude00', 'q7rT2mK9', 'dQa4zYb'] },
    { kind: 'a passphrase of four short words', value: 'alpha beta gamma delta', parts: ['alpha', 'beta', 'gamma', 'delta'] },
]
// After each line, writes the text of FIELD as it is.
const textShell = [
    'bash', '--norc', '--noprofile', '-c',
    'echo "Fake assistant ready"; while IFS= read -r line; do printf "%s\\n" "$FIELD"; done',
]
// A JSON password field whose key has a JSON Unicode escape and whose fictitious value starts with an escaped quote,
// as json.dumps writes it. The privacy check accepted it before.
const escapedQuoteField = '{"\\u0070assword": "\\"quiet harbor lantern"}'
const escapedQuoteFields = [
    { layout: 'on one line', field: escapedQuoteField },
    { layout: 'on three lines', field: escapedQuoteField.replace(': ', '\n:\n') },
]
// Works 8 s on each line, then creates the book of the fake BookStack: it writes the file BOOK.
const bookShell = [
    'bash', '--norc', '--noprofile', '-c',
    'echo "Fake assistant ready"; while IFS= read -r line; do echo "Working on: $line";' +
    ' printf "Thinking (esc to interrupt)"; sleep 8; touch "$BOOK"; printf "\\r\\033[K"; echo "Done: $line"; done',
]
// The shelf and the book of the fake BookStack. The book exists when the file of the test exists.
const shelfPath = '/shelves/operations'
const bookPath = '/books/disaster-recovery'
let book = ''
// The page of the fake BookStack that answers late once, after 3.5 s: to the request that checks the path, or to the
// navigation of the film. The server writes the file start when its late answer starts.
const slowPath = '/books/slow'
let slow = { navigation: false, start: '' }
// Works until the late answer of the fake BookStack starts. During this answer, shows a message on a green background
// for 2 s, then shows the text before the message again.
const transientShell = [
    'bash', '--norc', '--noprofile', '-c',
    'echo "Fake assistant ready"; read -r line; printf "Working (esc to interrupt)";' +
    ' for i in $(seq 300); do [ -e "$SLOW_START" ] && break; sleep 0.1; done; sleep 0.6;' +
    ' printf "\\r\\033[K\\033[42mCreating chapter Restore (esc to interrupt)\\033[0m"; sleep 2;' +
    ' printf "\\r\\033[KWorking (esc to interrupt)"; sleep 2; printf "\\r\\033[KDone\\n"; read -r line',
]
// Answers each line at once.
const quickShell = ['bash', '--norc', '--noprofile', '-c', 'echo "Fake assistant ready"; while IFS= read -r line; do echo "Done"; done']
// A fictitious value that has the shape of a real address.
const refused = 'pat.doe@gmail.com'

let site: Server
let siteUrl: string

test.beforeAll(async () => {
    site = createServer((request, response) => {
        if (request.url === shelfPath) {
            response.writeHead(200, { 'Content-Type': 'text/html' })
            return response.end('<!doctype html><title>Fake BookStack</title><h1>Shelf Operations</h1>')
        }
        if (request.url === slowPath) {
            // Chromium gives this header to the navigation of a frame, not to a request of the recorder.
            const navigation = request.headers['sec-fetch-dest'] === 'iframe'
            const late = slow.start !== '' && !existsSync(slow.start) && navigation === slow.navigation
            if (late) writeFileSync(slow.start, '')
            return setTimeout(() => {
                response.writeHead(200, { 'Content-Type': 'text/html' })
                response.end('<!doctype html><title>Fake BookStack</title><h1>Book Restore</h1>')
            }, late ? 3500 : 0)
        }
        if (request.url === bookPath) {
            const found = book !== '' && existsSync(book)
            response.writeHead(found ? 200 : 404, { 'Content-Type': 'text/html' })
            return response.end(`<!doctype html><title>Fake BookStack</title><h1>${found ? 'Book Disaster recovery' : 'Book not found'}</h1>`)
        }
        response.writeHead(200, { 'Content-Type': 'text/html' })
        // A page whose text cannot be read after some reads, as a page that the recorder cannot capture.
        const unreadable = request.url === '/unreadable'
            ? '<script>let reads = 0; Object.defineProperty(document, "body", { get() { if (++reads > 8) throw new Error("x"); ' +
              'return document.documentElement } })</script>'
            : ''
        response.end(`<!doctype html><title>Fake BookStack</title>${unreadable}<h1>Operations</h1><p>Shelf of morgan.lee@example.com</p>` +
            // A date of BookStack: the privacy check reads the text of the page as it shows.
            '<p>Created <span title="2027-01-02 09:43:00 UTC">17 seconds ago</span></p>')
    })
    await new Promise<void>((resolve) => site.listen(0, '127.0.0.1', resolve))
    const address = site.address()
    if (address === null || typeof address === 'string') throw new Error('The fake BookStack has no port.')
    siteUrl = `http://127.0.0.1:${address.port}`
})

test.afterAll(async () => {
    await new Promise((resolve) => site.close(resolve))
})

function ttydProcesses(): number[] {
    return readdirSync('/proc')
        .filter((name) => /^\d+$/.test(name))
        .filter((pid) => {
            try {
                return readFileSync(`/proc/${pid}/comm`, 'utf8').trim() === 'ttyd'
            } catch {
                return false
            }
        })
        .map(Number)
}

type Run = { child: ChildProcess, output: () => string, exit: Promise<number | null>, folder: string }

function record(terminal: string[], requests: string[], environment: Record<string, string> = {}, start = '/', scenarioText?: string): Run {
    const folder = mkdtempSync(join(tmpdir(), 'bsfm-recorder-'))
    const scenario = join(folder, 'scenario.json')
    writeFileSync(scenario, scenarioText ?? JSON.stringify({ name: 'test', start, requests: requests.map((text) => ({ text })) }))
    const child = spawn('node', [recorder, scenario, join(folder, 'film')], {
        env: { ...process.env, DEMO_URL: siteUrl, DEMO_TERMINAL: JSON.stringify(terminal), DEMO_SETTLE: '1.5', ...environment },
        stdio: ['ignore', 'pipe', 'pipe'],
    })
    let output = ''
    child.stdout!.on('data', (chunk) => { output += chunk })
    child.stderr!.on('data', (chunk) => { output += chunk })
    const exit = new Promise<number | null>((resolve) => child.on('exit', (code) => resolve(code)))
    return { child, output: () => output, exit, folder }
}

// Waits for the line "ttyd: pid <pid>, port <port>" of the recorder.
async function ttydOf(run: Run): Promise<number> {
    let match: RegExpMatchArray | null = null
    await expect.poll(() => (match = run.output().match(/^ttyd: pid (\d+), port (\d+)$/m)), { timeout: 30_000 }).not.toBeNull()
    return Number(match![1])
}

function listenAddresses(pid: number): string[] {
    const lines = execFileSync('ss', ['-Hltnp'], { encoding: 'utf8' }).split('\n')
    return lines.filter((line) => line.includes(`pid=${pid},`)).map((line) => line.trim().split(/\s+/)[3])
}

async function expectStopped(pid: number, before: number[]) {
    await expect.poll(() => existsSync(`/proc/${pid}`), { timeout: 10_000 }).toBe(false)
    expect(ttydProcesses().filter((other) => !before.includes(other))).toEqual([])
}

// After a failure, the output folder keeps no file: no capture, no raw video, no film.
function expectNoOutput(run: Run) {
    expect(filesOf(run)).toEqual([])
}

function filesOf(run: Run): string[] {
    const film = join(run.folder, 'film')
    return existsSync(film) ? readdirSync(film, { recursive: true, encoding: 'utf8' }) : []
}

// The BookStack pages that the film showed, in their order: the path of each page and its text.
function shownPages(run: Run): { path: string, text: string }[] {
    return readFileSync(join(run.folder, 'film', 'bookstack.txt'), 'utf8').trimEnd().split('\n\0\n').map((page) => {
        const [url, ...text] = page.split('\n')
        return { path: new URL(url).pathname, text: text.join('\n') }
    })
}

// The number of frames of the film, at 10 frames per second, that show a green background at the top of the terminal.
function greenFrames(run: Run): number {
    const [width, height] = [640, 160]
    const video = execFileSync('ffmpeg', ['-loglevel', 'error', '-i', join(run.folder, 'film', 'film.mp4'),
        '-vf', `fps=10,crop=${width}:${height}:0:0`, '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-'], { maxBuffer: 1 << 28 })
    const frame = width * height * 3
    let frames = 0
    for (let start = 0; start + frame <= video.length; start += frame) {
        let green = 0
        for (let pixel = start; pixel < start + frame; pixel += 3) {
            if (video[pixel + 1] > 150 && video[pixel] < 100 && video[pixel + 2] < 100) green++
        }
        if (green > 500) frames++
    }
    return frames
}

// A JSON file with a comma after its last value: JSON.parse refuses it, and its error message can show a part of it.
function invalidJson(value: string): string {
    return `{"name": "test", "requests": [{"text": "${value}"}],}`
}

test.describe('demonstration recorder', () => {
    test.setTimeout(180_000)

    test('films the terminal on loopback only, cuts the waits, and writes a GIF under 10 MB', async () => {
        const before = ttydProcesses()
        const run = record(slowShell, ['Turn these notes into a book', 'Tag the old drafts'])
        const pid = await ttydOf(run)
        const addresses = listenAddresses(pid)
        expect(addresses.length).toBeGreaterThan(0)
        for (const address of addresses) expect(address).toMatch(/^127\.0\.0\.1:\d+$/)

        expect(await run.exit, run.output()).toBe(0)
        await expectStopped(pid, before)
        const output = run.output()
        expect(output).toMatch(/Privacy check: 2 files, no address outside example\.com, no token\./)
        const cuts = [...output.matchAll(/^ {2}cut at (\d+\.\d) s: (\d+\.\d) s$/gm)].map((cut) => Number(cut[2]))
        expect(cuts.filter((length) => length >= 2).length).toBeGreaterThanOrEqual(2)
        const film = join(run.folder, 'film')
        const gif = statSync(join(film, 'film.gif')).size
        expect(gif).toBeGreaterThan(0)
        expect(gif).toBeLessThan(maxGifBytes)
        expect(statSync(join(film, 'film.mp4')).size).toBeGreaterThan(0)
        expect(output).toMatch(new RegExp(`^GIF: film\\.gif, ${gif} bytes, under 10 MB\\.$`, 'm'))
        const lengths = output.match(/^Raw film: (\d+\.\d) s, film: (\d+\.\d) s, (\d+) waits cut\.$/m)
        expect(lengths).not.toBeNull()
        expect(Number(lengths![2])).toBeLessThan(Number(lengths![1]) - 4)
        // The log gives the length of each request, not its text.
        expect(output).toMatch(/^Request 1: \d+\.\d s\.$/m)
        expect(output).toMatch(/^Request 2: \d+\.\d s\.$/m)
        expect(output).not.toContain('Turn these notes')
        const terminalText = readFileSync(join(film, 'terminal.txt'), 'utf8')
        expect(terminalText).toContain('Done: Tag the old drafts')
        // Claude Code hides the account and the folder, and loads no MCP server of the claude.ai account.
        expect(terminalText).toContain('Fake assistant ready: demo=1 hide-cwd=1 claude.ai-servers=false')
        const siteText = readFileSync(join(film, 'bookstack.txt'), 'utf8')
        expect(siteText).toContain('Shelf of morgan.lee@example.com')
        expect(siteText).toContain('Created 17 seconds ago')
        expect(siteText).not.toMatch(/[\u{E000}\u{E001}]/u)
    })

    test('stops ttyd after a request that does not end, checks the capture and keeps no output', async () => {
        const before = ttydProcesses()
        const run = record(stuckShell, [`Never ends, mail ${refused}`], { DEMO_TIMEOUT: '5' })
        const pid = await ttydOf(run)
        expect(await run.exit).toBe(1)
        expect(run.output()).toMatch(/^Recording failed at request 1 after \d+\.\d s: the request did not end in 5 s\.$/m)
        expect(run.output()).toMatch(/terminal\.txt:\d+: real e-mail address/)
        expect(run.output()).not.toContain(refused)
        await expectStopped(pid, before)
        expectNoOutput(run)
    })

    test('stops ttyd when the recorder is killed', async () => {
        const before = ttydProcesses()
        const run = record(stuckShell, ['Never ends'], { DEMO_TIMEOUT: '300' })
        const pid = await ttydOf(run)
        run.child.kill('SIGKILL')
        await run.exit
        await expectStopped(pid, before)
    })

    test('refuses a film that shows an address outside example.com', async () => {
        const before = ttydProcesses()
        const run = record(leakingShell, ['Hello'])
        const pid = await ttydOf(run)
        expect(await run.exit).toBe(1)
        expect(run.output()).toMatch(/terminal\.txt:\d+: real e-mail address/)
        expect(run.output()).not.toContain(refused)
        await expectStopped(pid, before)
        expectNoOutput(run)
    })

    test('refuses a film whose request shows an address outside example.com, and keeps no output', async () => {
        const run = record(quickShell, [`Mail ${refused}`])
        expect(await run.exit).toBe(1)
        expect(run.output()).toMatch(/terminal\.txt:\d+: real e-mail address/)
        expect(run.output()).not.toContain(refused)
        expectNoOutput(run)
    })

    test('refuses a film where the terminal cuts an address after the @ sign', async () => {
        const run = record(cuttingShell, ['Who owns the shelf'])
        expect(await run.exit, run.output()).toBe(1)
        expect(run.output()).toMatch(/terminal\.txt:\d+: real e-mail address/)
        expect(run.output()).not.toContain('gmail.com')
        expectNoOutput(run)
    })

    test('refuses a film where the terminal shows a secret JSON field on three lines, and keeps no output', async () => {
        const run = record(fieldShell, ['Show the login'], { TOKEN: token })
        expect(await run.exit, run.output()).toBe(1)
        expect(run.output()).toMatch(/terminal\.txt:\d+: secret field/)
        expect(run.output()).not.toContain(token)
        expectNoOutput(run)
    })

    for (const { kind, value, parts } of passwords) {
        test(`refuses a film where the terminal shows a JSON password with ${kind}, and keeps no output`, async () => {
            const run = record(passwordShell, ['Show the login'], { PASSWORD: value })
            expect(await run.exit, run.output()).toBe(1)
            expect(run.output()).toMatch(/terminal\.txt:\d+: secret field/)
            for (const part of parts) expect(run.output()).not.toContain(part)
            expectNoOutput(run)
        })
    }

    for (const { layout, field } of escapedQuoteFields) {
        test(`refuses a film where the terminal shows a JSON password with an escaped key and an escaped quote ${layout}, and keeps no output`, async () => {
            const run = record(textShell, ['Show the login'], { FIELD: field })
            expect(await run.exit, run.output()).toBe(1)
            expect(run.output()).toMatch(/terminal\.txt:\d+: secret field/)
            for (const part of ['quiet', 'harbor', 'lantern']) expect(run.output()).not.toContain(part)
            expectNoOutput(run)
        })
    }

    test('stops with exit code 1 on a scenario, a terminal or an accounts file that is not valid JSON, and shows no part of it', async () => {
        const marker = 'Pw-Leaked-Marker-1444'
        const cases = [
            { scenario: invalidJson(marker), environment: {}, reason: /^Recording failed at the start after \d+\.\d s: the scenario file .+scenario\.json is not valid JSON\.$/m },
            { scenario: undefined, environment: { DEMO_TERMINAL: `["bash", "${marker}",]` }, reason: /^Recording failed at the start after \d+\.\d s: DEMO_TERMINAL is not a JSON array of strings\.$/m },
            { scenario: undefined, environment: { DEMO_ACCOUNTS: 'accounts', DEMO_EMAIL: 'morgan.lee@example.com' }, reason: /^Recording failed at the start after \d+\.\d s: the accounts file .+accounts\.json is not valid JSON\.$/m },
        ]
        for (const { scenario, environment, reason } of cases) {
            const accounts = join(mkdtempSync(join(tmpdir(), 'bsfm-accounts-')), 'accounts.json')
            writeFileSync(accounts, `{"morgan.lee@example.com": "${marker}",}`, { mode: 0o600 })
            const files = 'DEMO_ACCOUNTS' in environment ? { ...environment, DEMO_ACCOUNTS: accounts } : environment
            const run = record(quickShell, ['Hello'], files, '/', scenario)
            expect(await run.exit, run.output()).toBe(1)
            expect(run.output()).toMatch(reason)
            expect(run.output()).not.toContain('Leaked')
            expect(run.output()).not.toContain('"text"')
            expectNoOutput(run)
        }
    })

    test('removes every output after a request that does not end and a privacy check that fails, and names an output that it cannot remove', async () => {
        const run = record(stuckShell, [`Never ends, mail ${refused}`], { DEMO_TIMEOUT: '3' })
        const film = join(run.folder, 'film')
        const locked = join(film, 'cuts.txt', 'locked')
        try {
            // As soon as the video starts: the capture of BookStack cannot be written, and one output cannot be removed.
            await expect.poll(() => existsSync(join(film, 'raw')), { timeout: 60_000 }).toBe(true)
            mkdirSync(join(film, 'bookstack.txt'))
            mkdirSync(locked, { recursive: true })
            writeFileSync(join(locked, 'file'), 'x')
            chmodSync(locked, 0o500)
            expect(await run.exit, run.output()).toBe(1)
            expect(run.output()).toMatch(/^Recording failed at request 1 after \d+\.\d s: the request did not end in 3 s\.$/m)
            expect(run.output()).toMatch(/^The privacy check of the capture failed: EISDIR\.$/m)
            expect(run.output()).toMatch(/^Cannot remove the output cuts\.txt: EACCES\.$/m)
            expect(run.output()).not.toContain(refused)
            expect(filesOf(run).sort()).toEqual(['cuts.txt', join('cuts.txt', 'locked'), join('cuts.txt', 'locked', 'file')])
        } finally {
            run.child.kill('SIGKILL')
            if (existsSync(locked)) chmodSync(locked, 0o700)
            rmSync(run.folder, { recursive: true, force: true })
        }
    })

    test('shows the first path of a show list while BookStack does not find the last one, then the last one', async () => {
        book = join(mkdtempSync(join(tmpdir(), 'bsfm-book-')), 'created')
        const scenario = JSON.stringify({ name: 'test', start: '/', requests: [{ text: 'Create the book', show: [shelfPath, bookPath] }] })
        const run = record(bookShell, [], { BOOK: book }, '/', scenario)
        expect(await run.exit, run.output()).toBe(0)
        const pages = shownPages(run)
        expect(pages.map(({ path }) => path)).toEqual(['/', shelfPath, bookPath])
        expect(pages.find(({ path }) => path === bookPath)?.text).toContain('Book Disaster recovery')
        expect(pages.map(({ text }) => text).join('\n')).not.toContain('not found')
    })

    test('shows the path of a show string', async () => {
        const scenario = JSON.stringify({ name: 'test', start: '/', requests: [{ text: 'Hello', show: shelfPath }] })
        const run = record(quickShell, [], {}, '/', scenario)
        expect(await run.exit, run.output()).toBe(0)
        expect(shownPages(run).map(({ path }) => path)).toEqual(['/', shelfPath])
    })

    for (const { kind, navigation, show } of [
        { kind: 'the check of a show path', navigation: false, show: ['/', slowPath] },
        { kind: 'the navigation to a show path', navigation: true, show: [slowPath] },
    ]) {
        test(`captures the terminal while ${kind} waits for a late answer of BookStack`, async () => {
            slow = { navigation, start: join(mkdtempSync(join(tmpdir(), 'bsfm-slow-')), 'started') }
            const scenario = JSON.stringify({ name: 'test', start: '/', requests: [{ text: 'Create a chapter', show }] })
            const run = record(transientShell, [], { SLOW_START: slow.start, DEMO_TIMEOUT: '30' }, '/', scenario)
            expect(await run.exit, run.output()).toBe(0)
            expect(existsSync(slow.start)).toBe(true)
            // The privacy check reads terminal.txt.
            expect(readFileSync(join(run.folder, 'film', 'terminal.txt'), 'utf8')).toContain('Creating chapter Restore')
            expect(greenFrames(run)).toBeGreaterThanOrEqual(5)
            expect(shownPages(run).map(({ path }) => path)).toEqual(['/', slowPath])
        })
    }

    test('refuses a film when a read of the BookStack page fails after a successful read', async () => {
        const run = record(quickShell, ['Hello'], {}, '/unreadable')
        expect(await run.exit, run.output()).toBe(1)
        expect(run.output()).toMatch(/^Recording failed at .+: the capture of BookStack is incomplete\.$/m)
        expectNoOutput(run)
    })
})
