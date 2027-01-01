// Connects Claude Code to the module of the demonstration instance, as one
// account of the demonstration data.
//
// It starts "claude mcp login <server> --no-browser" in a pseudo-terminal,
// reads the authorization URL, then signs in to BookStack and approves the
// consent in a headless browser. The browser then opens the loopback callback
// of Claude Code. The script never prints the URL, the password or a token.
//
// Usage: node scripts/demo/connect.mjs <server> <accounts-file> <email>
// Environment: CLAUDE_CONFIG_DIR, the profile of the demonstrations. Required.
// The browser comes from the Playwright of site/ (npm ci, then
// npx playwright install chromium in site/).
import { spawn } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'

const require = createRequire(new URL('../../site/package.json', import.meta.url))
const { chromium } = require('@playwright/test')

const [server, accountsFile, email] = process.argv.slice(2)
if (!server || !accountsFile || !email || !process.env.CLAUDE_CONFIG_DIR) {
    console.error('Usage: CLAUDE_CONFIG_DIR=<profile> node scripts/demo/connect.mjs <server> <accounts-file> <email>')
    process.exit(2)
}
const password = JSON.parse(readFileSync(accountsFile, 'utf8'))[email]
if (typeof password !== 'string') {
    console.error(`The accounts file has no password for ${email}.`)
    process.exit(2)
}

const login = spawn('script', ['-qfec', `claude mcp login ${server} --no-browser`, '/dev/null'], {
    stdio: ['pipe', 'pipe', 'pipe'],
})
let output = ''
const exited = new Promise((resolve) => login.on('exit', resolve))
const url = await new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('claude mcp login gave no authorization URL in 60 s.')), 60_000)
    login.stdout.on('data', (chunk) => {
        output += chunk
        // The URL is the target of an OSC 8 terminal link.
        const link = output.match(/\x1b\]8;;(https?:\/\/[^\x07\x1b]+)/)
        if (link) {
            clearTimeout(timer)
            resolve(link[1])
        }
    })
    login.on('exit', () => reject(new Error('claude mcp login stopped before it gave an authorization URL.')))
})

const browser = await chromium.launch()
try {
    const page = await browser.newPage()
    await page.goto(url)
    await page.fill('input[name=email]', email)
    await page.fill('input[name=password]', password)
    await Promise.all([page.waitForNavigation(), page.click('form[action$="/login"] button[type=submit], #login-form button')])
    await page.getByRole('button', { name: 'Approve' }).click()
    await page.waitForURL(/^http:\/\/(localhost|127\.0\.0\.1):\d+\//, { timeout: 30_000 })
} finally {
    await browser.close()
}

const status = await Promise.race([exited, new Promise((resolve) => setTimeout(() => resolve('timeout'), 30_000))])
const text = output.replace(/\x1b\][^\x07]*\x07|\x1b\[[0-9;?]*[A-Za-z]/g, '')
const lastLine = text.trim().split(/\r?\n/).pop()
if (status !== 0) {
    login.kill()
    console.error(`claude mcp login did not end with 0 (${status}). Last line: ${lastLine}`)
    process.exit(1)
}
console.log(`Connected ${server} as ${email}. ${lastLine}`)
