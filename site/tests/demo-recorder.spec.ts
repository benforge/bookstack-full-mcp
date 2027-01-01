import { expect, test } from '@playwright/test'
import { spawn, execFileSync, type ChildProcess } from 'node:child_process'
import { existsSync, mkdtempSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs'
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

let site: Server
let siteUrl: string

test.beforeAll(async () => {
    site = createServer((_request, response) => {
        response.writeHead(200, { 'Content-Type': 'text/html' })
        response.end('<!doctype html><title>Fake BookStack</title><h1>Operations</h1><p>Shelf of morgan.lee@example.com</p>')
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

function record(terminal: string[], requests: string[], environment: Record<string, string> = {}): Run {
    const folder = mkdtempSync(join(tmpdir(), 'bsfm-recorder-'))
    const scenario = join(folder, 'scenario.json')
    writeFileSync(scenario, JSON.stringify({ name: 'test', start: '/', requests: requests.map((text) => ({ text })) }))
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
        expect(output).toMatch(/^Request 1: \d+\.\d s, "Turn these notes into a book"\.$/m)
        expect(output).toMatch(/^Request 2: \d+\.\d s, "Tag the old drafts"\.$/m)
        const terminalText = readFileSync(join(film, 'terminal.txt'), 'utf8')
        expect(terminalText).toContain('Done: Tag the old drafts')
        // Claude Code hides the account and the folder, and loads no MCP server of the claude.ai account.
        expect(terminalText).toContain('Fake assistant ready: demo=1 hide-cwd=1 claude.ai-servers=false')
        expect(readFileSync(join(film, 'bookstack.txt'), 'utf8')).toContain('Shelf of morgan.lee@example.com')
    })

    test('stops ttyd after a request that does not end', async () => {
        const before = ttydProcesses()
        const run = record(stuckShell, ['Never ends'], { DEMO_TIMEOUT: '5' })
        const pid = await ttydOf(run)
        expect(await run.exit).toBe(1)
        expect(run.output()).toContain('The request "Never ends" did not end in 5 s.')
        await expectStopped(pid, before)
        expect(existsSync(join(run.folder, 'film', 'film.gif'))).toBe(false)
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
        expect(run.output()).not.toContain('pat.doe@gmail.com')
        await expectStopped(pid, before)
        expect(existsSync(join(run.folder, 'film', 'film.gif'))).toBe(false)
    })
})
