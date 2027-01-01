import { expect, test } from '@playwright/test'
import { spawn } from 'node:child_process'
import { chmodSync, mkdtempSync, writeFileSync } from 'node:fs'
import { createServer, type Server } from 'node:http'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { root } from './source'

// The connection script of the demonstration films, scripts/demo/connect.mjs, with a fake "claude" command and a
// fake sign-in page. The output of the script must never show a value of the login: the URL, a token or an address.
const connect = join(root, 'scripts/demo/connect.mjs')
const email = 'morgan.lee@example.com'
const secrets = ['sk-ant-oat01-AbCdEf0123456789_xyz-Leaked', 'pat.doe@gmail.com', 'Q2x1ZGVDb2RlRGVtb1NlY3JldDEyMzQ1', 'Pw-Secret-123']

let site: Server
let siteUrl: string

test.beforeAll(async () => {
    site = createServer((request, response) => {
        response.writeHead(200, { 'Content-Type': 'text/html' })
        response.end(request.method === 'POST'
            ? '<!doctype html><title>Consent</title><button onclick="location.href=\'/callback\'">Approve</button>'
            : '<!doctype html><title>Sign in</title><form id="login-form" method="post" action="/login">' +
              '<input name="email"><input name="password" type="password"><button type="submit">Sign in</button></form>')
    })
    await new Promise<void>((resolve) => site.listen(0, '127.0.0.1', resolve))
    const address = site.address()
    if (address === null || typeof address === 'string') throw new Error('The fake sign-in page has no port.')
    siteUrl = `http://127.0.0.1:${address.port}`
})

test.afterAll(async () => {
    await new Promise((resolve) => site.close(resolve))
})

// Runs connect.mjs with a fake "claude" that gives the authorization URL, then writes its last line and exits.
async function connectWith(url: string, lastLine: string, exitCode: number, accountsText?: string): Promise<{ status: number | null, output: string }> {
    const folder = mkdtempSync(join(tmpdir(), 'bsfm-connect-'))
    const claude = join(folder, 'claude')
    writeFileSync(claude, '#!/usr/bin/env bash\n' +
        `printf 'Open \\033]8;;%s\\a%s\\033]8;;\\a\\n' '${url}' '${url}'\nsleep 2\necho '${lastLine}'\nexit ${exitCode}\n`)
    chmodSync(claude, 0o755)
    const accounts = join(folder, 'accounts.json')
    writeFileSync(accounts, accountsText ?? JSON.stringify({ [email]: 'Pw-Secret-123' }), { mode: 0o600 })
    const child = spawn('node', [connect, 'bookstack-demo', accounts, email], {
        env: { ...process.env, PATH: `${folder}:${process.env.PATH}`, CLAUDE_CONFIG_DIR: folder },
        stdio: ['ignore', 'pipe', 'pipe'],
    })
    let output = ''
    child.stdout.on('data', (chunk) => { output += chunk })
    child.stderr.on('data', (chunk) => { output += chunk })
    const status = await new Promise<number | null>((resolve) => child.on('exit', resolve))
    return { status, output }
}

function expectNoSecret(output: string) {
    for (const secret of secrets) expect(output).not.toContain(secret)
}

test.describe('demonstration connection', () => {
    test.setTimeout(120_000)

    test('does not show the last line of a login that fails', async () => {
        const result = await connectWith(`${siteUrl}/authorize?state=${secrets[2]}`, `Error: token ${secrets[0]} of ${secrets[1]}`, 1)
        expect(result.status).toBe(1)
        expect(result.output).toMatch(/^claude mcp login did not end with 0 \(exit code 1\)\.$/m)
        expectNoSecret(result.output)
    })

    test('does not show the last line of a login that succeeds', async () => {
        const result = await connectWith(`${siteUrl}/authorize?state=${secrets[2]}`, `Signed in with ${secrets[0]} as ${secrets[1]}`, 0)
        expect(result.status, result.output).toBe(0)
        expect(result.output).toMatch(/^Connected bookstack-demo\.$/m)
        expectNoSecret(result.output)
    })

    test('stops with exit code 1 on an accounts file that is not valid JSON, and shows no part of it', async () => {
        // A comma after the last value: JSON.parse refuses it, and its error message can show a part of the file.
        const result = await connectWith(`${siteUrl}/authorize`, 'Done', 0, `{"${email}": "${secrets[3]}",}`)
        expect(result.status).toBe(1)
        expect(result.output).toMatch(/^Connection failed at the start: the accounts file .+accounts\.json is not valid JSON\.$/m)
        expect(result.output).not.toContain('Pw-Secret')
        expect(result.output).not.toContain(email)
        expectNoSecret(result.output)
    })

    test('does not show the authorization URL when the browser cannot open it', async () => {
        const result = await connectWith(`http://127.0.0.1:9/authorize?state=${secrets[2]}`, 'Done', 0)
        expect(result.status).toBe(1)
        expect(result.output).toMatch(/^Connection failed at the consent: [A-Za-z]+\.$/m)
        expectNoSecret(result.output)
    })
})
