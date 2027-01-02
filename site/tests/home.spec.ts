import { expect, test, type Locator, type Page } from '@playwright/test'
import { mkdirSync } from 'node:fs'
import { join } from 'node:path'
import { captures, contrast, hasOutline, schemes, widths } from './render'
import { base, read, root, route, title } from './source'

// The brand colors of the default VitePress theme, in light and dark.
const defaultBrand = ['rgb(52, 81, 178)', 'rgb(168, 177, 255)']

// Fails when the element goes past the edge of the window or hides a part of its text.
async function expectWhole(page: Page, element: Locator) {
    const box = await element.evaluate((node) => {
        const rect = node.getBoundingClientRect()
        return {
            left: rect.left,
            right: rect.right,
            clipped: node.scrollWidth > node.clientWidth + 1 || getComputedStyle(node).textOverflow === 'ellipsis',
        }
    })
    const width = page.viewportSize()!.width
    expect(box.left).toBeGreaterThanOrEqual(0)
    expect(box.right).toBeLessThanOrEqual(width)
    expect(box.clipped).toBe(false)
}

for (const width of widths) {
    for (const scheme of schemes) {
        test.describe(`home at ${width} px in ${scheme}`, () => {
            test.use({ viewport: { width, height: 844 }, colorScheme: scheme })

            test('tells what the module does, for whom, and how to try it', async ({ page }) => {
                await page.goto(base, { waitUntil: 'networkidle' })
                await expect(page.locator('html')).toHaveClass(scheme === 'dark' ? /\bdark\b/ : /^(?!.*\bdark\b)/)
                const hero = page.locator('.VPHero')
                await expect(hero.locator('h1')).toContainText('BookStack Full MCP')
                for (const part of [hero.locator('h1'), hero.locator('.text'), hero.locator('.tagline')]) {
                    await expect(part).toBeInViewport({ ratio: 1 })
                    await expectWhole(page, part)
                    expect(await contrast(part)).toBeGreaterThanOrEqual(4.5)
                }
                const actions = hero.locator('.actions a')
                await expect(actions.first()).toHaveAttribute('href', route('docs/guide/install.md'))
                await expect(actions.nth(1)).toHaveAttribute('href', route('docs/guide/connect.md'))
                for (const action of await actions.all()) {
                    await expect(action).toBeInViewport({ ratio: 1 })
                    await expectWhole(page, action)
                }
                expect(await contrast(actions.first())).toBeGreaterThanOrEqual(4.5)
                const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
                expect(overflow).toBeLessThanOrEqual(0)
                mkdirSync(captures, { recursive: true })
                await page.screenshot({ path: join(captures, `home-${width}-${scheme}.png`) })
            })

            test('opens the install guide from the main action with the keyboard', async ({ page }) => {
                await page.goto(base, { waitUntil: 'networkidle' })
                const action = page.locator('.VPHero .actions a').first()
                let focused = false
                for (let step = 0; step < 30 && !focused; step++) {
                    await page.keyboard.press('Tab')
                    focused = await action.evaluate((node) => node === document.activeElement)
                }
                expect(focused, 'The main action did not take the keyboard focus').toBe(true)
                await expect(action).toBeInViewport({ ratio: 1 })
                expect(await hasOutline(action), 'The main action shows no focus ring').toBe(true)
                const ratio = await contrast(action, 'outline-color')
                test.info().annotations.push({ type: 'focus contrast', description: `${ratio.toFixed(2)}:1` })
                expect(ratio, 'Contrast of the focus ring with the colors next to it').toBeGreaterThanOrEqual(3)
                mkdirSync(captures, { recursive: true })
                await page.screenshot({ path: join(captures, `home-focus-${width}-${scheme}.png`) })
                await page.keyboard.press('Enter')
                await expect(page).toHaveURL(route('docs/guide/install.md'))
                await expect(page.locator('.vp-doc h1')).toHaveText(title(read(join(root, 'docs/guide/install.md'))))
            })
        })
    }
}

test('gives a concrete example that links to the guide', async ({ page }) => {
    await page.goto(base)
    const example = page.locator('.vp-doc').filter({ has: page.locator('h2') })
    await expect(example.locator('h2').first()).toBeVisible()
    await expect(example.locator('pre code').first()).not.toBeEmpty()
    await expect(example.locator(`a[href^="${route('docs/guide/use.md')}"]`).first()).toBeVisible()
})

test('links each feature to its guide page', async ({ page }) => {
    await page.goto(base)
    const features = page.locator('.VPFeature')
    expect(await features.count()).toBeGreaterThan(0)
    for (const feature of await features.all()) {
        await expect(feature).toHaveAttribute('href', new RegExp(`^${base}docs/guide/\\w+\\.html`))
    }
})

test('says that the user approves the access that the client asks for', async ({ page }) => {
    await page.goto(base)
    const feature = page.locator('.VPFeature').filter({ has: page.getByRole('heading', { name: 'Keep your permissions' }) })
    await expect(feature.locator('.details')).toHaveText(
        'Each call uses the BookStack account that signs in, with its roles and permissions. '
        + 'You approve the access that the client asks for.',
    )
})

test('names the audit log, the accounts, and the roles that an administrator can manage', async ({ page }) => {
    await page.goto(base)
    const feature = page.locator('.VPFeature').filter({ has: page.getByRole('heading', { name: 'Administer BookStack' }) })
    await expect(feature.locator('.details')).toHaveText(
        'Read the audit log, and manage accounts and roles: list, read, create, change, and delete them. '
        + 'These actions need administrative access that you approve, and BookStack still checks your permissions. '
        + 'To choose an owner or a role for content permissions, write access can list account and role names, '
        + 'if your BookStack permissions allow it.',
    )
    await expect(feature).toHaveAttribute('href', new RegExp(`^${base}docs/guide/use\\.html#manage-accounts$`))
})

for (const scheme of schemes) {
    test.describe(`identity in ${scheme}`, () => {
        test.use({ colorScheme: scheme })

        test('shows the independence and AI notices and their links in the footer', async ({ page }) => {
            await page.goto(base)
            await expect(page.locator('html')).toHaveClass(scheme === 'dark' ? /\bdark\b/ : /^(?!.*\bdark\b)/)
            const footer = page.locator('footer.VPFooter')
            const independence = footer.getByText(
                'Independent project, not affiliated with the BookStack project. BookStack® is a registered trade mark of Daniel Brown.',
                { exact: true },
            )
            const license = footer.getByText(
                'Released under the AGPL-3.0-only license. Written with AI coding agents.',
                { exact: true },
            )
            await expect(independence).toBeVisible()
            await expect(license).toBeVisible()
            await expect(independence.getByRole('link', { name: 'BookStack project' }))
                .toHaveAttribute('href', 'https://codeberg.org/bookstack/bookstack')
            await expect(license.getByRole('link', { name: 'AGPL-3.0-only' }))
                .toHaveAttribute('href', 'https://github.com/benforge/bookstack-full-mcp/blob/main/LICENSE')
        })

        test('uses its own name, logo, colors, and fonts', async ({ page }) => {
            await page.goto(base)
            await expect(page.locator('.VPNavBarTitle')).toContainText('BookStack Full MCP')
            await expect(page.locator('.VPNavBarTitle img.logo')).toBeVisible()
            const brand = await page.evaluate(() => {
                const probe = document.body.appendChild(document.createElement('span'))
                probe.style.color = 'var(--vp-c-brand-1)'
                const color = getComputedStyle(probe).color
                probe.remove()
                return color
            })
            expect(brand).toMatch(/^rgb\(/)
            expect(defaultBrand).not.toContain(brand)
            const fonts = await page.evaluate(() => ({
                heading: getComputedStyle(document.querySelector('.VPHero h1')!).fontFamily,
                body: getComputedStyle(document.body).fontFamily,
            }))
            expect(fonts.heading).toContain('Fraunces Variable')
            expect(fonts.body).toContain('Source Sans 3 Variable')
            const loaded = await page.evaluate(async () => {
                await document.fonts.ready
                return [...document.fonts].filter((font) => font.status === 'loaded').map((font) => font.family)
            })
            expect(loaded).toEqual(expect.arrayContaining(['Fraunces Variable', 'Source Sans 3 Variable']))
        })
    })
}
