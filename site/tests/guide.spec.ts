import { expect, test, type Page } from '@playwright/test'
import { join } from 'node:path'
import { base, fences, guidePages, linkedPages, read, root, route, title } from './source'

const pages = [base, ...[...guidePages(), ...linkedPages()].map(route)]

// Opens a page and records the files that did not load and the errors of the page.
async function open(page: Page, url: string): Promise<string[]> {
    const problems: string[] = []
    page.on('response', (response) => {
        if (response.status() >= 400) problems.push(`HTTP ${response.status()} ${response.url()}`)
    })
    page.on('requestfailed', (request) => problems.push(`${request.failure()?.errorText} ${request.url()}`))
    page.on('pageerror', (error) => problems.push(error.message))
    page.on('console', (message) => {
        if (message.type() === 'error') problems.push(message.text())
    })
    const response = await page.goto(url, { waitUntil: 'networkidle' })
    expect(response?.status(), url).toBe(200)
    return problems
}

for (const url of pages) {
    test(`${url} loads its files and its links and anchors resolve`, async ({ page, request }) => {
        const problems = await open(page, url)
        const links = await page.locator('a[href]').evaluateAll((anchors) =>
            anchors.map((anchor) => (anchor as HTMLAnchorElement).href))
        const local = [...new Set(links)].filter((link) => new URL(link).origin === new URL(page.url()).origin)
        expect(local.length).toBeGreaterThan(0)
        for (const link of local) {
            const target = new URL(link)
            expect(target.pathname.startsWith(base), link).toBe(true)
            const response = await request.get(target.pathname)
            expect(response.status(), link).toBe(200)
            const fragment = decodeURIComponent(target.hash.slice(1))
            if (fragment) expect(await response.text(), link).toContain(` id="${fragment}"`)
        }
        expect(problems).toEqual([])
    })
}

for (const source of guidePages()) {
    test(`${route(source)} shows the guide page and its commands`, async ({ context, page }) => {
        await context.grantPermissions(['clipboard-read', 'clipboard-write'])
        const markdown = read(join(root, source))
        await open(page, route(source))
        await expect(page.locator('.vp-doc h1')).toHaveText(title(markdown))
        const blocks = page.locator('.vp-doc div[class*="language-"]')
        const expected = fences(markdown)
        await expect(blocks).toHaveCount(expected.length)
        for (const [index, fence] of expected.entries()) {
            const block = blocks.nth(index)
            await expect(block.locator('pre code')).toHaveText(fence.code, { useInnerText: true })
            await block.locator('button.copy').click()
            expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(fence.code)
        }
    })
}
