import { expect, test, type Locator, type Page } from '@playwright/test'
import { mkdirSync } from 'node:fs'
import { join } from 'node:path'
import { base, read, root, route, site, title } from './source'

const widths = [390, 1440]
const schemes = ['light', 'dark'] as const
// The brand colors of the default VitePress theme, in light and dark.
const defaultBrand = ['rgb(52, 81, 178)', 'rgb(168, 177, 255)']
const captures = process.env.SITE_CAPTURES ?? join(site, 'captures')

// The WCAG contrast ratio between the text of an element and the colors behind it.
function contrast(element: Locator): Promise<number> {
    return element.evaluate((node) => {
        const parse = (value: string) => {
            const [r, g, b, a = 1] = value.match(/[\d.]+/g)!.map(Number)
            return { r, g, b, a }
        }
        const over = (top: ReturnType<typeof parse>, bottom: ReturnType<typeof parse>) => ({
            r: top.r * top.a + bottom.r * (1 - top.a),
            g: top.g * top.a + bottom.g * (1 - top.a),
            b: top.b * top.a + bottom.b * (1 - top.a),
            a: 1,
        })
        const layers: ReturnType<typeof parse>[] = []
        for (let element: Element | null = node; element; element = element.parentElement) {
            const style = getComputedStyle(element)
            if (style.backgroundImage !== 'none') throw new Error(`Image behind the text: ${style.backgroundImage}`)
            layers.push(parse(style.backgroundColor))
        }
        const background = layers.reduceRight((below, layer) => over(layer, below), { r: 255, g: 255, b: 255, a: 1 })
        const text = over(parse(getComputedStyle(node).color), background)
        const luminance = (color: typeof text) => {
            const channel = (value: number) => {
                const c = value / 255
                return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
            }
            return 0.2126 * channel(color.r) + 0.7152 * channel(color.g) + 0.0722 * channel(color.b)
        }
        const [light, dark] = [luminance(text), luminance(background)].sort((a, b) => b - a)
        return (light + 0.05) / (dark + 0.05)
    })
}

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
                const outline = await action.evaluate((node) => {
                    const style = getComputedStyle(node)
                    return { style: style.outlineStyle, width: parseFloat(style.outlineWidth), shadow: style.boxShadow }
                })
                expect(outline.style !== 'none' && outline.width > 0 || outline.shadow !== 'none', JSON.stringify(outline)).toBe(true)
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
    await expect(example.locator(`a[href^="${route('docs/guide/pages.md')}"]`).first()).toBeVisible()
})

test('links each feature to its guide page', async ({ page }) => {
    await page.goto(base)
    const features = page.locator('.VPFeature')
    expect(await features.count()).toBeGreaterThan(0)
    for (const feature of await features.all()) {
        await expect(feature).toHaveAttribute('href', new RegExp(`^${base}docs/guide/\\w+\\.html`))
    }
})

for (const scheme of schemes) {
    test.describe(`identity in ${scheme}`, () => {
        test.use({ colorScheme: scheme })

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
