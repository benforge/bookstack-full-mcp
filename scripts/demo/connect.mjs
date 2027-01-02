// Connects Claude Code to the module of the demonstration instance, as one
// account of the demonstration data.
//
// It starts "claude mcp login <server> --no-browser" in a pseudo-terminal,
// reads the authorization URL, then signs in to BookStack and approves the
// consent in a headless browser. The browser then opens the loopback callback
// of Claude Code. The script never prints the URL, the password, a token or
// the output of "claude mcp login": only the step and the exit code.
//
// Usage: node scripts/demo/connect.mjs <server> <accounts-file> <email>
// Environment: CLAUDE_CONFIG_DIR, the profile of the demonstrations. Required.
// The browser comes from the Playwright of site/ (npm ci, then
// npx playwright install chromium in site/).
import { spawn } from 'node:child_process'
import { createRequire } from 'node:module'
import { JsonFileError, readJsonFile } from './json-file.mjs'

const require = createRequire(new URL('../../site/package.json', import.meta.url))
const { chromium } = require('@playwright/test')

const [server, accountsFile, email] = process.argv.slice(2)
if (!server || !accountsFile || !email || !process.env.CLAUDE_CONFIG_DIR) {
    console.error('Usage: CLAUDE_CONFIG_DIR=<profile> node scripts/demo/connect.mjs <server> <accounts-file> <email>')
    process.exit(2)
}
// The message of an error gives the file and the reason only, never a part of the file.
let password
try {
    password = readJsonFile(accountsFile, 'accounts file')?.[email]
} catch (error) {
    console.error(`Connection failed at the start: ${error instanceof JsonFileError ? error.message : 'unexpected error'}.`)
    process.exit(1)
}
if (typeof password !== 'string') {
    console.error('The accounts file has no password for this account.')
    process.exit(2)
}

let step = 'the start of claude mcp login'
let login
let exited

// Reads the authorization URL: the target of an OSC 8 terminal link.
function authorizationUrl() {
    login = spawn('script', ['-qfec', `claude mcp login ${server} --no-browser`, '/dev/null'], {
        stdio: ['pipe', 'pipe', 'ignore'],
    })
    exited = new Promise((resolve) => login.on('exit', resolve))
    let output = ''
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error('no authorization URL in 60 s')), 60_000)
        login.stdout.on('data', (chunk) => {
            output += chunk
            const link = output.match(/\x1b\]8;;(https?:\/\/[^\x07\x1b]+)/)
            if (link) {
                clearTimeout(timer)
                // The rest of the output is not read: it can show a token.
                login.stdout.removeAllListeners('data')
                login.stdout.resume()
                resolve(link[1])
            }
        })
        login.on('exit', () => reject(new Error('no authorization URL')))
    })
}

async function consent(url) {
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
}

async function main() {
    const url = await authorizationUrl()
    step = 'the consent'
    await consent(url)
    step = 'the end of claude mcp login'
    const status = await Promise.race([exited, new Promise((resolve) => setTimeout(() => resolve('timeout'), 30_000).unref())])
    if (status !== 0) {
        login.kill()
        console.error(`claude mcp login did not end with 0 (${status === 'timeout' ? 'no exit in 30 s' : `exit code ${status}`}).`)
        process.exit(1)
    }
    console.log(`Connected ${server}.`)
}

main().catch((error) => {
    login?.kill()
    // The message of a browser error can show the authorization URL: print only the kind of error.
    console.error(`Connection failed at ${step}: ${error?.name ?? 'Error'}.`)
    process.exit(1)
})
