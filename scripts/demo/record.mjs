// Films one demonstration in one Playwright page: the terminal of Claude Code
// CLI in ttyd on the left, BookStack on the right. It types the requests of the
// scenario, cuts the waits, checks the captured text with privacy-check.py,
// then writes film.mp4 and film.gif.
//
// Usage: node scripts/demo/record.mjs <scenario.json> <output-folder>
//
// The scenario file has a name, the BookStack path to show first ("start") and
// the requests: [{"text": "...", "show": "/optional/path/to/show"}].
//
// ttyd runs only during the film, on the loopback interface (-i lo), for one
// client (-o): the page of the recorder. The recorder stops it at the end of
// the film, also after a failure. setpriv --pdeathsig stops it when the
// recorder itself is killed. Never start ttyd.service.
//
// Environment:
//   DEMO_URL            BookStack, for example http://127.0.0.1:8080. Required.
//   DEMO_ACCOUNTS, DEMO_EMAIL
//                       The accounts file of scripts/demo/bench.sh and the
//                       account that signs in to BookStack. Optional.
//   DEMO_STAGE          Working folder of the terminal (default: current folder).
//   DEMO_TERMINAL       Command of the terminal, a JSON array (default: Claude
//                       Code, with the tools of the bookstack-demo MCP server
//                       allowed).
//   DEMO_SETTLE         Seconds without a change that end a request (default 5).
//   DEMO_TIMEOUT        Maximum seconds of a request (default 600).
//   CLAUDE_CONFIG_DIR   The Claude Code profile of the demonstrations.
// The browser comes from the Playwright of site/ (npm ci, then
// npx playwright install chromium in site/).
import { spawn, spawnSync } from 'node:child_process'
import { mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { connect, createServer } from 'node:net'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { findWaits, makeFilm } from './film.mjs'

const require = createRequire(new URL('../../site/package.json', import.meta.url))
const { chromium } = require('@playwright/test')
const here = dirname(fileURLToPath(import.meta.url))

const [scenarioFile, outputFolder] = process.argv.slice(2)
if (!scenarioFile || !outputFolder || !process.env.DEMO_URL) {
    console.error('Usage: DEMO_URL=<BookStack URL> node scripts/demo/record.mjs <scenario.json> <output-folder>')
    process.exit(2)
}
const scenario = JSON.parse(readFileSync(scenarioFile, 'utf8'))
const site = new URL(process.env.DEMO_URL)
const terminal = JSON.parse(process.env.DEMO_TERMINAL ?? '["claude", "--allowedTools", "mcp__bookstack-demo"]')
const settle = Number(process.env.DEMO_SETTLE ?? 5) * 1000
const timeout = Number(process.env.DEMO_TIMEOUT ?? 600) * 1000
const folder = resolve(outputFolder)
const width = 1280
const height = 720
// The status line of Claude Code while it works. Its counters change all the
// time, so the wait detection ignores it.
const busy = /esc to interrupt/i
const spinner = /^\s*\S\s+\S+…/

const sleep = (milliseconds) => new Promise((done) => setTimeout(done, milliseconds))

function freePort() {
    return new Promise((done, fail) => {
        const server = createServer().listen(0, '127.0.0.1', () => {
            const { port } = server.address()
            server.close(() => done(port))
        }).on('error', fail)
    })
}

async function waitForPort(port, child) {
    for (let attempt = 0; attempt < 100; attempt++) {
        if (child.exitCode !== null) throw new Error(`ttyd stopped with exit code ${child.exitCode}.`)
        const open = await new Promise((done) => {
            const socket = connect(port, '127.0.0.1', () => { socket.end(); done(true) }).on('error', () => done(false))
        })
        if (open) return
        await sleep(100)
    }
    throw new Error(`ttyd does not listen on 127.0.0.1:${port}.`)
}

async function startTtyd(port) {
    const options = ['-t', 'fontSize=14', '-t', 'disableLeaveAlert=true', '-t', 'disableResizeOverlay=true']
    const child = spawn('setpriv', ['--pdeathsig', 'TERM', 'ttyd', '-i', 'lo', '-p', String(port), '-W', '-o',
        '-w', process.env.DEMO_STAGE ?? process.cwd(), ...options, ...terminal], {
        // Claude Code hides the account and the folder, and loads only the MCP servers of the profile, never the
        // connectors of the claude.ai account (mail, for example).
        env: { ...process.env, IS_DEMO: '1', CLAUDE_CODE_HIDE_CWD: '1', ENABLE_CLAUDEAI_MCP_SERVERS: 'false' },
        stdio: ['ignore', 'ignore', 'pipe'],
    })
    let log = ''
    child.stderr.on('data', (chunk) => { log = (log + chunk).slice(-4000) })
    try {
        await waitForPort(port, child)
    } catch (error) {
        child.kill('SIGKILL')
        throw new Error(`${error.message} Last ttyd output: ${log.trim().split('\n').at(-1) ?? ''}`)
    }
    console.log(`ttyd: pid ${child.pid}, port ${port}`)
    return child
}

async function stopTtyd(child) {
    if (!child || child.exitCode !== null || child.signalCode !== null) return
    const exited = new Promise((done) => child.once('exit', done))
    child.kill('SIGTERM')
    const timer = setTimeout(() => child.kill('SIGKILL'), 3000)
    await exited
    clearTimeout(timer)
}

async function signIn(browser) {
    const { DEMO_ACCOUNTS: accounts, DEMO_EMAIL: email } = process.env
    if (!accounts || !email) return undefined
    const context = await browser.newContext()
    const page = await context.newPage()
    await page.goto(new URL('/login', site).href)
    await page.fill('input[name=email]', email)
    await page.fill('input[name=password]', JSON.parse(readFileSync(accounts, 'utf8'))[email])
    await Promise.all([page.waitForNavigation(), page.click('#login-form button')])
    const state = await context.storageState()
    await context.close()
    return state
}

function stagePage(port) {
    const start = new URL(scenario.start ?? '/', site).href
    return `<!doctype html><title>${scenario.name}</title><style>
html, body { margin: 0; overflow: hidden; background: #1e1e1e }
#terminal { position: absolute; left: 0; top: 0; width: 640px; height: 720px; border: 0 }
#box { position: absolute; left: 640px; top: 0; width: 640px; height: 720px; overflow: hidden; background: #fff }
#site { width: 1024px; height: 1152px; border: 0; transform: scale(0.625); transform-origin: 0 0 }
</style><iframe id="terminal" src="http://127.0.0.1:${port}/"></iframe>
<div id="box"><iframe id="site" src="${start}"></iframe></div>`
}

// Reads the screen of the terminal and the text of BookStack every 250 ms.
class Sampler {
    constructor(terminalFrame, siteFrame, startedAt) {
        Object.assign(this, { terminalFrame, siteFrame, startedAt, samples: [], terminalLines: new Set(), siteTexts: new Set() })
        this.screen = ''
        this.siteText = ''
        this.changedAt = Date.now()
        this.running = this.loop()
    }

    async read() {
        const lines = await this.terminalFrame.evaluate(() => {
            const term = window.term
            const buffer = term.buffer.active
            const rows = []
            for (let row = buffer.viewportY; row < buffer.viewportY + term.rows; row++) {
                rows.push(buffer.getLine(row)?.translateToString(true) ?? '')
            }
            return rows
        })
        for (const line of lines) if (line.trim()) this.terminalLines.add(line)
        const screen = lines.filter((line) => !busy.test(line) && !spinner.test(line)).join('\n')
        if (screen !== this.screen) this.changedAt = Date.now()
        this.screen = screen
        this.busy = lines.some((line) => busy.test(line))
        const text = await this.siteFrame.evaluate(() => document.body?.innerText ?? '').catch(() => '')
        // A page that loads has no text yet: keep the previous text.
        if (text.trim()) {
            this.siteText = text
            this.siteTexts.add(`${this.siteFrame.url()}\n${text}`)
        }
        this.samples.push({ time: (Date.now() - this.startedAt) / 1000, key: `${screen}\n\0\n${this.siteText}` })
    }

    async loop() {
        while (!this.stopped) {
            await this.read().catch((error) => { this.error = error })
            await sleep(250)
        }
    }

    settled() {
        return !this.busy && this.screen.trim() !== '' && Date.now() - this.changedAt >= settle
    }

    async stop() {
        this.stopped = true
        await this.running
    }
}

async function showInSite(page, path) {
    if (!path) return
    await page.locator('#site').evaluate((frame, url) => { frame.src = url }, new URL(path, site).href)
}

async function runRequest(page, sampler, request) {
    const terminalFrame = sampler.terminalFrame
    await terminalFrame.focus('textarea')
    await page.keyboard.type(request.text, { delay: 30 })
    await page.keyboard.press('Enter')
    const started = Date.now()
    let shown = started
    await sleep(1000)
    while (!sampler.settled()) {
        if (Date.now() - started > timeout) {
            throw new Error(`The request "${request.text}" did not end in ${timeout / 1000} s.`)
        }
        if (request.show && Date.now() - shown > 5000) {
            shown = Date.now()
            await showInSite(page, request.show)
        }
        await sleep(250)
    }
    await showInSite(page, request.show)
    await sleep(request.show ? 3000 : 1000)
}

async function film(port) {
    const browser = await chromium.launch()
    try {
        const storageState = await signIn(browser)
        const context = await browser.newContext({
            viewport: { width, height }, storageState, recordVideo: { dir: join(folder, 'raw'), size: { width, height } },
            // The stage page comes from the recorder, not from a local address: Chromium asks before it loads
            // the terminal on 127.0.0.1 in it.
            permissions: ['local-network-access'],
        })
        const stage = new URL('/bsfm-demo-stage', site).href
        await context.route(stage, (route) => route.fulfill({ contentType: 'text/html', body: stagePage(port) }))
        const page = await context.newPage()
        const startedAt = Date.now()
        await page.goto(stage)
        const terminalFrame = await (await page.$('#terminal')).contentFrame()
        await terminalFrame.waitForFunction(() => window.term !== undefined, null, { timeout: 30_000 })
        const siteFrame = await (await page.$('#site')).contentFrame()
        const sampler = new Sampler(terminalFrame, siteFrame, startedAt)
        try {
            for (let waited = 0; !sampler.settled(); waited += 250) {
                if (waited > 60_000) throw new Error('The terminal did not become ready in 60 s.')
                await sleep(250)
            }
            const ready = (Date.now() - startedAt) / 1000
            for (const [index, request] of scenario.requests.entries()) {
                const started = Date.now()
                await runRequest(page, sampler, request)
                console.log(`Request ${index + 1}: ${((Date.now() - started) / 1000).toFixed(1)} s, "${request.text}".`)
            }
            await sleep(2000)
            return { sampler, ready, duration: (Date.now() - startedAt) / 1000 }
        } finally {
            await sampler.stop()
            await context.close()
            if (sampler.error && !sampler.samples.length) throw sampler.error
        }
    } finally {
        await browser.close()
    }
}

function writeCaptures(sampler) {
    writeFileSync(join(folder, 'terminal.txt'), [...sampler.terminalLines].join('\n') + '\n')
    writeFileSync(join(folder, 'bookstack.txt'), [...sampler.siteTexts].join('\n\n') + '\n')
    const check = spawnSync('python3', ['-I', join(here, 'privacy-check.py'), 'terminal.txt', 'bookstack.txt'],
        { cwd: folder, encoding: 'utf8' })
    process.stdout.write(check.stdout + check.stderr)
    return check.status === 0
}

let ttyd
async function main() {
    mkdirSync(folder, { recursive: true, mode: 0o700 })
    for (const name of ['raw', 'film.mp4', 'film.gif', 'cuts.txt']) rmSync(join(folder, name), { recursive: true, force: true })
    const port = await freePort()
    ttyd = await startTtyd(port)
    let result
    try {
        result = await film(port)
    } finally {
        await stopTtyd(ttyd)
    }
    if (!writeCaptures(result.sampler)) {
        rmSync(join(folder, 'raw'), { recursive: true, force: true })
        throw new Error('The film shows a real address or a token. The recorder removed the raw video.')
    }
    // Cut the start-up, but keep 1 s of the start screen of the terminal.
    const cuts = [{ from: 0, to: Math.max(0, result.ready - 1) }, ...findWaits(result.sampler.samples)]
        .filter((cut) => cut.to - cut.from > 0.05 && cut.from >= 0)
    const raw = join(folder, 'raw', readdirSync(join(folder, 'raw')).find((name) => name.endsWith('.webm')))
    for (const line of makeFilm(raw, result.duration, mergeCuts(cuts), folder)) console.log(line)
}

// The start-up cut and the first wait can overlap.
function mergeCuts(cuts) {
    const merged = []
    for (const cut of [...cuts].sort((a, b) => a.from - b.from)) {
        const last = merged.at(-1)
        if (last && cut.from <= last.to) last.to = Math.max(last.to, cut.to)
        else merged.push({ ...cut })
    }
    return merged
}

for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, () => stopTtyd(ttyd).finally(() => process.exit(1)))
}
main().catch((error) => {
    console.error(error.message)
    process.exitCode = 1
})
