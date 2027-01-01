import { expect, test, type Page } from '@playwright/test'
import { mkdirSync } from 'node:fs'
import { join } from 'node:path'
import { captures, contrast, hasOutline, schemes, widths } from './render'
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

test('shows the independence notice once and keeps the four guide pages in the sidebar', async ({ page }) => {
    await open(page, route('docs/guide/index.md'))
    const notice = page.locator('.vp-doc').getByText(
        'BookStack Full MCP is an independent, unofficial project. It is not affiliated with the BookStack project. '
        + 'For help with this module, see Report a problem.',
        { exact: true },
    )
    await expect(notice).toBeVisible()
    await expect(notice.getByRole('link', { name: 'BookStack project' }))
        .toHaveAttribute('href', 'https://codeberg.org/bookstack/bookstack')
    await expect(notice.getByRole('link', { name: 'Report a problem' })).toHaveAttribute('href', '#report-a-problem')
    await expect(page.locator('h2#report-a-problem')).toHaveText(/^Report a problem/)
    // The whole page, footer included, states the independence once and gives the instruction not to report
    // to the BookStack project once, in the "Report a problem" section.
    const body = await page.locator('body').innerText()
    expect(body.match(/\bindependent\b/gi)).toHaveLength(1)
    const content = await page.locator('.vp-doc').innerText()
    expect(content.match(/\b(?:to|in) the BookStack project\b/g)).toHaveLength(1)
    const instruction = page.locator('.vp-doc p')
        .filter({ hasText: 'Do not report problems with this module to the BookStack project.' })
    await expect(instruction.locator('xpath=preceding-sibling::h2[1]')).toHaveId('report-a-problem')
    await expect(page.locator('.VPSidebar .items a')).toHaveText([
        'Install the module', 'Connect a client', 'Use BookStack from your client', 'Troubleshoot',
    ])
})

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
            // A block with a tab name in the guide is in a group of tabs. All other blocks stand alone.
            const tab = await block.evaluate((node) => {
                const group = node.closest('.vp-code-group')
                if (!group) return null
                const label = group.querySelectorAll<HTMLLabelElement>('.tabs label')[[...node.parentElement!.children].indexOf(node)]
                return { text: label.textContent, id: label.htmlFor }
            })
            expect(tab?.text, `Tab of block ${index + 1}`).toBe(fence.tab)
            if (tab) await page.locator(`label[for="${tab.id}"]`).click()
            await expect(block).toBeVisible()
            await expect(block.locator('pre code')).toHaveText(fence.code, { useInnerText: true })
            await block.locator('button.copy').click()
            expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(fence.code)
        }
    })

    test(`${source} uses only Markdown that GitHub shows`, () => {
        expect(read(join(root, source))).not.toMatch(/^ *(:::|<<<)/m)
    })
}

// The groups of tabs between the "Stop access" title and the next title.
function stopAccessGroups(page: Page) {
    return page.locator('xpath=//h2[@id="stop-access"]/following-sibling::div[contains(@class, "vp-code-group")]'
        + '[preceding-sibling::h2[1][@id="stop-access"]]')
}

test('shows the commands that stop access in one tab for each client', async ({ page }) => {
    await open(page, route('docs/guide/connect.md'))
    const groups = stopAccessGroups(page)
    await expect(groups).toHaveCount(1)
    await expect(groups.locator('.tabs label')).toHaveText(['Claude Code', 'Codex CLI'])
})

for (const width of widths) {
    for (const scheme of schemes) {
        test.describe(`stop access tabs at ${width} px in ${scheme}`, () => {
            test.use({ viewport: { width, height: 844 }, colorScheme: scheme })

            test('shows the keyboard focus on the tab labels and copies each command', async ({ context, page }) => {
                await context.grantPermissions(['clipboard-read', 'clipboard-write'])
                const markdown = read(join(root, 'docs/guide/connect.md'))
                const commands = fences(markdown.split(/^## Stop access$/m)[1].split(/^## /m)[0])
                await open(page, route('docs/guide/connect.md'))
                const group = stopAccessGroups(page)
                const radios = group.locator('.tabs input')
                const labels = group.locator('.tabs label')
                await expect(labels).toHaveText(commands.map((command) => command.tab!))
                // The selection alone shows no focus ring.
                await expect(radios.first()).toBeChecked()
                expect(await hasOutline(labels.first()), 'Focus ring on the selected tab without focus').toBe(false)
                // The title link of the section is the last stop before the group: Tab enters the group from it.
                await page.locator('h2#stop-access a.header-anchor').focus()
                mkdirSync(captures, { recursive: true })
                for (const [index, command] of commands.entries()) {
                    await page.keyboard.press(index === 0 ? 'Tab' : 'ArrowRight')
                    await expect(radios.nth(index)).toBeFocused()
                    await expect(radios.nth(index)).toBeChecked()
                    for (const [other, label] of (await labels.all()).entries()) {
                        expect(await hasOutline(label), `Focus ring on tab ${other + 1} when tab ${index + 1} has the focus`)
                            .toBe(other === index)
                    }
                    const ratio = await contrast(labels.nth(index), 'outline-color')
                    test.info().annotations.push({ type: `focus contrast of ${command.tab}`, description: `${ratio.toFixed(2)}:1` })
                    expect(ratio, 'Contrast of the focus ring with the colors next to it').toBeGreaterThanOrEqual(3)
                    await group.locator('.tabs').screenshot({ path: join(captures, `stop-access-focus-${index + 1}-${width}-${scheme}.png`) })
                    // Tab goes to the copy button of the shown command. The selected tab then shows no focus ring.
                    await page.keyboard.press('Tab')
                    const block = group.locator('div[class*="language-"].active')
                    await expect(block.locator('button.copy')).toBeFocused()
                    await expect(block.locator('pre code')).toHaveText(command.code, { useInnerText: true })
                    expect(await hasOutline(labels.nth(index)), 'Focus ring on the selected tab without focus').toBe(false)
                    await page.keyboard.press('Enter')
                    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(command.code)
                    await page.keyboard.press('Shift+Tab')
                    await expect(radios.nth(index)).toBeFocused()
                }
                await page.keyboard.press('ArrowLeft')
                await expect(radios.first()).toBeFocused()
                await expect(radios.first()).toBeChecked()
            })
        })
    }
}

test('explains the recycle bin permissions and warns about permanent deletion', async ({ page }) => {
    await open(page, route('docs/guide/use.md'))
    const guide = page.locator('.vp-doc')
    await expect(guide).toContainText('Manage app settings')
    await expect(guide).toContainText('Manage all book, chapter & page permissions')
    await expect(guide.locator('strong')).toContainText(['A purge permanently deletes the item and its contents.'])
})

test('explains how to check permissions before changing access', async ({ page }) => {
    await open(page, route('docs/guide/use.md'))
    const guide = page.locator('.vp-doc')
    await expect(guide).toContainText('Read the permissions before you change them.')
    await expect(guide).toContainText('Manage permissions on own book, chapter & pages')
    await expect(guide).toContainText('The Admin role keeps its access.')
})

test('explains how to change roles and keep the permissions that members need', async ({ page }) => {
    await open(page, route('docs/guide/use.md'))
    await expect(page.getByRole('heading', { name: /^Manage roles/ })).toBeVisible()
    const article = page.locator('#manage-roles ~ p')
    await expect(article).toContainText(['Manage roles & role permissions', 'mcp:admin', 'Read the role before you change it'])
})

// The cascade layers of Tailwind CSS. The home page takes its styles from them: they must not change a guide page.
const tailwindLayers = ['theme', 'base', 'components', 'utilities', 'properties']

for (const url of pages.slice(1)) {
    test(`${url} keeps the styles of the VitePress theme, without a style of Tailwind CSS`, async ({ page }) => {
        await open(page, url)
        const result = await page.evaluate((layers) => {
            // The computed styles of each element and of its ::before and ::after boxes, except the variables of Tailwind.
            const styles = () => [...document.querySelectorAll('*')].flatMap((node) => [null, '::before', '::after'].map((box) => {
                const style = getComputedStyle(node, box)
                const values = new Map<string, string>()
                for (let index = 0; index < style.length; index++) {
                    const name = style.item(index)
                    if (!name.startsWith('--tw-')) values.set(name, style.getPropertyValue(name))
                }
                return { box: `${node.tagName}${box ?? ''}`, values }
            }))
            const before = styles()
            let removed = 0
            for (const sheet of [...document.styleSheets]) {
                for (let index = sheet.cssRules.length - 1; index >= 0; index--) {
                    const rule = sheet.cssRules[index]
                    const tailwind = (rule instanceof CSSLayerBlockRule && layers.includes(rule.name))
                        || (rule instanceof CSSPropertyRule && rule.name.startsWith('--tw-'))
                    if (tailwind) {
                        sheet.deleteRule(index)
                        removed++
                    }
                }
            }
            const after = styles()
            const changed = before.flatMap(({ box, values }, index) => [...new Set([...values.keys(), ...after[index].values.keys()])]
                .filter((name) => values.get(name) !== after[index].values.get(name))
                .map((name) => `${box} ${name}: ${values.get(name)} -> ${after[index].values.get(name)}`))
            return { removed, changed: [...new Set(changed)].slice(0, 20) }
        }, tailwindLayers)
        expect(result.removed, 'The site has no Tailwind CSS layer').toBeGreaterThan(0)
        expect(result.changed).toEqual([])
    })
}
