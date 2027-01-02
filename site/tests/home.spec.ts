import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page } from '@playwright/test'
import { mkdirSync } from 'node:fs'
import { join } from 'node:path'
import {
    badges, demonstration, demonstrationAlt, features, featureSource, fileExists, hook, plain, repositoryFile, sourceTexts, steps, title,
} from './home-source'
import {
    backgroundBehind, captures, type Color, contrast, hasOutline, over, parseColor, ratio, schemes, settle, shownColors, widths,
} from './render'
import { base, linkedPages, read, root, route, site, title as pageTitle } from './source'

// The brand colors of the default VitePress theme, in light and dark.
const defaultBrand = ['rgb(52, 81, 178)', 'rgb(168, 177, 255)']

const sections = ['hero', 'demonstration', 'features', 'install', 'scores', 'faq']

const home = (page: Page) => page.locator('#home')
const part = (page: Page, name: string) => home(page).locator(`> section[data-section="${name}"]`)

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

// Fails when a fixed or sticky bar at the top of the window covers a part of the focused element or of its focus
// ring, or when they go past the bottom of the window (WCAG 2.4.11). The check reads the boxes after the scroll
// that the focus starts, and asks the browser which element it shows at the corners and the center of each box.
async function expectFocusShown(focused: Locator) {
    const problem = await focused.evaluate(async (node) => {
        for (let last = Number.NaN; last !== window.scrollY;) {
            last = window.scrollY
            await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)))
        }
        const style = getComputedStyle(node)
        const ring = parseFloat(style.outlineOffset) + parseFloat(style.outlineWidth)
        const bars = [...document.querySelectorAll('body *')]
            .filter((element) => ['fixed', 'sticky'].includes(getComputedStyle(element).position))
            .map((element) => element.getBoundingClientRect())
            .filter((rect) => rect.top <= 0 && rect.width > 0 && rect.height > 0)
        const end = Math.max(0, ...bars.map((rect) => rect.bottom))
        for (const rect of [...node.getClientRects()].filter((rect) => rect.width > 0)) {
            if (rect.top - ring < end || rect.bottom + ring > window.innerHeight) {
                return `box from y ${rect.top} to ${rect.bottom} with a ring of ${ring} px, bars to y ${end}, window to y ${window.innerHeight}`
            }
            // The middle of each edge and the center: a corner of a rounded element is outside its shape.
            const [x, y] = [(rect.left + rect.right) / 2, (rect.top + rect.bottom) / 2]
            const points = [[x, y], [rect.left + 1, y], [rect.right - 1, y], [x, rect.top + 1], [x, rect.bottom - 1]]
            for (const [left, top] of points) {
                const shown = document.elementFromPoint(left, top)
                if (!shown || !node.contains(shown)) return `covered at (${left}, ${top}) by ${shown?.outerHTML.slice(0, 80)}`
            }
        }
        return ''
    })
    expect(problem, `Focus of ${(await focused.textContent())?.trim()}`).toBe('')
}

// Walks the links and the questions of the home page with Tab, then back with Shift+Tab, with the questions closed,
// then open. Each element that gets the focus shows a focus ring with a contrast of 3:1, in full and clear of the bars.
async function walkTheHome(page: Page) {
    await page.goto(base, { waitUntil: 'networkidle' })
    const walk = async (key: 'Tab' | 'Shift+Tab') => {
        const expected = await home(page).locator('a[href]:visible, summary').evaluateAll((nodes) => nodes.map((node) => {
            // A link that wraps starts at its first box.
            const rect = node.getClientRects()[0]
            return { text: (node.textContent ?? '').trim(), top: Math.round(rect.top + window.scrollY), left: Math.round(rect.left) }
        }))
        // The order of the page is the visual order: from top to bottom, then from left to right on one line.
        const visual = [...expected].sort((a, b) => (Math.abs(a.top - b.top) > 8 ? a.top - b.top : a.left - b.left))
        expect(expected.map((item) => item.text)).toEqual(visual.map((item) => item.text))
        const order = expected.map((item) => item.text)
        // The walk starts from the title link of the header, the last stop before the home page, or back from
        // the first link of the footer, the first stop after it.
        if (key === 'Tab') await page.locator('.VPNavBarTitle a').focus()
        else await page.locator('footer.VPFooter a').first().focus()
        const reached: string[] = []
        for (let step = 0; step < 200 && reached.length < expected.length; step++) {
            await page.keyboard.press(key)
            const focused = page.locator('#home :focus')
            if (await focused.count() === 0) continue
            expect(await hasOutline(focused), `No focus ring on ${await focused.textContent()}`).toBe(true)
            expect(await contrast(focused, 'outline-color'), 'Contrast of the focus ring').toBeGreaterThanOrEqual(3)
            await expectFocusShown(focused)
            reached.push(((await focused.textContent()) ?? '').trim())
        }
        expect(reached).toEqual(key === 'Tab' ? order : order.reverse())
    }
    await walk('Tab')
    await walk('Shift+Tab')
    // Enter and Space open and close each question. Then the links of the answers join the walk.
    for (const question of await part(page, 'faq').locator('details').all()) {
        const summary = question.locator('summary')
        await summary.focus()
        await page.keyboard.press('Enter')
        await expect(question).toHaveAttribute('open', '')
        await page.keyboard.press('Enter')
        await expect(question).not.toHaveAttribute('open', '')
        await page.keyboard.press('Space')
        await expect(question).toHaveAttribute('open', '')
        await expect(question.locator('a[href]').first()).toBeVisible()
    }
    // The walk starts when the answers are open in full, after their transition.
    await settle(page)
    await walk('Tab')
    await walk('Shift+Tab')
}

// The parts of the home page that have a relief: the example of a request (or the demonstration), each feature,
// each install step, and each score. The features and the steps are also cards.
const example = (page: Page) => part(page, 'demonstration').locator('pre, picture img').first()
const featureCards = (page: Page) => part(page, 'features').locator('li')
const stepCards = (page: Page) => part(page, 'install').locator('ol > li')
const scores = (page: Page) => part(page, 'scores').locator('a')

// The layers of a box-shadow of getComputedStyle, without the transparent layers.
function shadows(value: string): { color: Color, blur: number }[] {
    if (value === 'none') return []
    return value.split(/,(?![^(]*\))/).map((layer) => {
        const color = parseColor(layer.match(/rgba?\([^)]*\)/)![0])
        const lengths = layer.replace(/rgba?\([^)]*\)/, '').match(/-?[\d.]+px/g)!.map(parseFloat)
        return { color, blur: lengths[2] ?? 0 }
    }).filter((layer) => layer.color.a > 0)
}

// Fails unless the element has a shadow, and each layer of the shadow is soft: blurred and partly transparent.
async function expectSoftShadow(element: Locator, name: string) {
    const layers = shadows(await element.evaluate((node) => getComputedStyle(node).boxShadow))
    expect(layers.length, `Shadow of ${name}`).toBeGreaterThan(0)
    for (const layer of layers) {
        expect(layer.blur, `Blur of the shadow of ${name}`).toBeGreaterThan(0)
        expect(layer.color.a, `Opacity of the shadow of ${name}`).toBeLessThan(1)
    }
}

// How much a card stands out from the page: the contrast of its surface and of its border with the page behind it.
async function cardEdges(element: Locator): Promise<{ surface: number, border: number }> {
    const page = await backgroundBehind(element)
    const style = await element.evaluate((node) => {
        const style = getComputedStyle(node)
        return {
            background: style.backgroundColor,
            widths: [style.borderTopWidth, style.borderRightWidth, style.borderBottomWidth, style.borderLeftWidth].map(parseFloat),
            colors: [style.borderTopColor, style.borderRightColor, style.borderBottomColor, style.borderLeftColor],
        }
    })
    const surface = over(parseColor(style.background), page)
    for (const width of style.widths) expect(width, 'Width of each edge of the card').toBeGreaterThan(0)
    const border = Math.min(...style.colors.map((color) => ratio(over(parseColor(color), surface), page)))
    return { surface: ratio(surface, page), border }
}

// The properties that show the reaction of an element to the pointer or to the focus.
const reaction = ['translate', 'transform', 'scale', 'box-shadow', 'background-color', 'border-color']

function look(element: Locator): Promise<Record<string, string>> {
    return element.evaluate((node, names) => {
        const style = getComputedStyle(node)
        return Object.fromEntries(names.map((name) => [name, style.getPropertyValue(name)]))
    }, reaction)
}

// The longest transition of an element, in seconds.
async function longestTransition(element: Locator): Promise<number> {
    const value = await element.evaluate((node) => getComputedStyle(node).transitionDuration)
    return Math.max(...value.split(',').map((duration) => parseFloat(duration) * (duration.trim().endsWith('ms') ? 0.001 : 1)))
}

// The elements that react to the pointer: each card, each button, and each score. The score reacts with its image.
async function pointerTargets(page: Page): Promise<{ name: string, hover: Locator, target: Locator }[]> {
    const cards = [...await featureCards(page).all(), ...await stepCards(page).all()]
        .map((card, index) => ({ name: `card ${index + 1}`, hover: card, target: card }))
    const buttons = (await part(page, 'hero').locator('a.action').all())
        .map((button, index) => ({ name: `button ${index + 1}`, hover: button, target: button }))
    const badges = (await scores(page).all())
        .map((score, index) => ({ name: `score ${index + 1}`, hover: score, target: score.locator('img') }))
    return [...cards, ...buttons, ...badges]
}

// Clicks a question, then gives the height of the question at each frame of the next 600 ms, from the click on.
// Chrome runs the transition of ::details-content, but document.getAnimations() does not list it: the check reads
// the rendered height.
async function heightsAfterClick(question: Locator): Promise<{ before: number, frames: { time: number, height: number }[] }> {
    const before = (await question.boundingBox())!.height
    await question.evaluate((node) => {
        const record = { clicked: Number.NaN, frames: [] as { time: number, height: number }[], done: false }
        Object.assign(window, { heightRecord: record })
        node.querySelector('summary')!.addEventListener('click', () => {
            record.clicked = performance.now()
            const frame = (time: number) => {
                record.frames.push({ time: time - record.clicked, height: node.getBoundingClientRect().height })
                if (time - record.clicked < 600) requestAnimationFrame(frame)
                else record.done = true
            }
            requestAnimationFrame(frame)
        }, { once: true })
    })
    await question.locator('summary').click()
    await question.page().waitForFunction(() => (window as unknown as { heightRecord: { done: boolean } }).heightRecord.done)
    const frames = await question.evaluate(() => (window as unknown as { heightRecord: { frames: { time: number, height: number }[] } }).heightRecord.frames)
    return { before, frames }
}

// Fails unless the height of the question goes from its first to its last value through several frames, in 400 ms
// at most: a smooth change, not a jump.
function expectSmoothChange({ before, frames }: { before: number, frames: { time: number, height: number }[] }, name: string) {
    const after = frames.at(-1)!.height
    expect(Math.abs(after - before), `Change of the height of ${name}`).toBeGreaterThan(8)
    const between = frames.filter((frame) => Math.min(before, after) + 1 < frame.height && frame.height < Math.max(before, after) - 1)
    expect(between.length, `Frames between the two heights of ${name}`).toBeGreaterThanOrEqual(3)
    const end = frames.find((frame) => Math.abs(frame.height - after) < 0.5)!.time
    expect(end, `Time of the change of ${name}, in ms`).toBeLessThanOrEqual(400)
}

// The URL of a link of the README on the site: a site page, or the file on GitHub.
function siteLink(link: string): string {
    if (/^https?:/.test(link)) return link
    const [path, fragment] = link.split('#')
    const hash = fragment ? `#${fragment}` : ''
    if (path.startsWith('docs/guide/') || linkedPages().includes(path)) return route(path) + hash
    return `https://github.com/benforge/bookstack-full-mcp/blob/main/${path}${hash}`
}

// The anchors that GitHub gives to the titles of a Markdown file.
function anchors(path: string): string[] {
    return [...read(join(root, path)).matchAll(/^#+ (.+)$/gm)]
        .map(([, heading]) => plain(heading).toLowerCase().replace(/[^\w\- ]/g, '').replace(/ /g, '-'))
}

test('shows the hook, the demonstration, the features, the install steps, the scores, and the questions, in this order and nothing else', async ({ page }) => {
    await page.goto(base)
    await expect(home(page).locator('> *')).toHaveCount(sections.length)
    const names = await home(page).locator('> section').evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-section')))
    expect(names).toEqual(sections)
    const tops = await home(page).locator('> section').evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().top))
    expect(tops).toEqual([...tops].sort((a, b) => a - b))
})

test('opens with the title, the logo, and the hook of the README and the links to install and connect', async ({ page }) => {
    await page.goto(base)
    const hero = part(page, 'hero')
    await expect(hero.locator('h1')).toHaveText(title())
    await expect(hero.locator('img')).toHaveAttribute('src', `${base}logo.svg`)
    await expect(hero.locator('p').first()).toHaveText(hook())
    const actions = hero.locator('a.action')
    await expect(actions).toHaveCount(2)
    await expect(actions.nth(0)).toHaveAttribute('href', route('docs/guide/install.md'))
    await expect(actions.nth(0)).toHaveText(pageTitle(read(join(root, 'docs/guide/install.md'))))
    await expect(actions.nth(1)).toHaveAttribute('href', route('docs/guide/connect.md'))
    await expect(actions.nth(1)).toHaveText(pageTitle(read(join(root, 'docs/guide/connect.md'))))
})

test('shows demonstration n° 1 of the README, or a concrete example that links to the guide', async ({ page }) => {
    await page.goto(base)
    const demo = part(page, 'demonstration')
    const alt = demonstrationAlt()
    if (alt) {
        await expect(demo.locator('img')).toHaveAttribute('alt', alt)
        await expect(demo.locator('img')).toHaveAttribute('src', /demonstration-1\.[\w-]+\.gif$/)
        return
    }
    expect(fileExists(demonstration), `${demonstration} without an image in the README`).toBe(false)
    await expect(demo.locator('h2')).toHaveText('Ask in your own words')
    await expect(demo.locator('pre code')).not.toBeEmpty()
    await expect(demo.locator(`a[href^="${route('docs/guide/use.md')}"]`).first()).toBeVisible()
})

test('shows the features of their source, each with a link', async ({ page }) => {
    await page.goto(base)
    const cards = part(page, 'features').locator('li')
    const expected = features()
    expect(expected.length).toBeGreaterThanOrEqual(4)
    expect(expected.length).toBeLessThanOrEqual(6)
    await expect(cards.locator('h3')).toHaveText(expected.map((feature) => feature.title))
    for (const [index, feature] of expected.entries()) {
        await expect(cards.nth(index).locator('p')).toHaveText(feature.text)
        await expect(cards.nth(index).locator('a[href]').first()).toBeAttached()
    }
})

test('shows the install steps of the install guide and links to it', async ({ page }) => {
    await page.goto(base)
    const install = part(page, 'install')
    const items = install.locator('ol > li')
    const expected = steps()
    expect(expected.length).toBeGreaterThan(0)
    await expect(items).toHaveCount(expected.length)
    for (const [index, step] of expected.entries()) {
        await expect(items.nth(index).locator('p')).toHaveText(step.text)
        if (step.code) await expect(items.nth(index).locator('pre code')).toHaveText(step.code, { useInnerText: true })
        else await expect(items.nth(index).locator('pre')).toHaveCount(0)
    }
    await expect(install.locator(`a[href="${route('docs/guide/install.md')}"]`)).toBeVisible()
})

test('shows the badges of the README with links to pages that exist', async ({ page }) => {
    await page.goto(base)
    const links = part(page, 'scores').locator('a')
    const expected = badges()
    expect(expected.length).toBeGreaterThan(0)
    await expect(links).toHaveCount(expected.length)
    for (const [index, badge] of expected.entries()) {
        const link = links.nth(index)
        // The target size of WCAG 2.5.8: at least 24 px high, whatever the height of the image.
        const box = (await link.boundingBox())!
        expect(box.height, `Height of the link of ${badge.label}`).toBeGreaterThanOrEqual(24)
        expect(box.width, `Width of the link of ${badge.label}`).toBeGreaterThanOrEqual(24)
        await expect(link.locator('img')).toHaveAttribute('alt', badge.label)
        await expect(link.locator('img')).toHaveAttribute('src', badge.image)
        const href = siteLink(badge.link)
        await expect(link).toHaveAttribute('href', href)
        const file = repositoryFile(href)
        if (file) {
            const [path, fragment] = file.split('#')
            expect(fileExists(path), href).toBe(true)
            if (fragment) expect(anchors(path), href).toContain(fragment)
        }
    }
})

test('answers the four questions, each with a link to its proof', async ({ page }) => {
    await page.goto(base)
    const questions = part(page, 'faq').locator('details')
    await expect(questions).toHaveCount(4)
    const topics = [/\bofficial\b/i, /\bhosted\b/i, /\bAI\b/, /\bdata\b/i]
    for (const [index, topic] of topics.entries()) {
        const question = questions.nth(index)
        await expect(question.locator('summary')).toHaveText(topic)
        await question.locator('summary').click()
        await expect(question.locator('a[href]').first()).toBeVisible()
    }
})

test('repeats no text of the README or of the install guide in the home page file', () => {
    const page = plain(read(join(site, 'index.md')))
    for (const text of sourceTexts()) expect(page, text).not.toContain(text)
    expect(read(join(site, 'index.md'))).not.toMatch(/^hero:/m)
})

for (const width of widths) {
    for (const scheme of schemes) {
        test.describe(`home at ${width} px in ${scheme}`, () => {
            test.use({ viewport: { width, height: 844 }, colorScheme: scheme })

            test('fits the width and gives each text a WCAG 2.2 AA contrast', async ({ page }) => {
                await page.goto(base, { waitUntil: 'networkidle' })
                await expect(page.locator('html')).toHaveClass(scheme === 'dark' ? /\bdark\b/ : /^(?!.*\bdark\b)/)
                for (const question of await part(page, 'faq').locator('details').all()) {
                    await question.evaluate((node) => (node as HTMLDetailsElement).open = true)
                }
                const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
                expect(overflow).toBeLessThanOrEqual(0)
                const hero = part(page, 'hero')
                for (const element of [hero.locator('h1'), hero.locator('p').first(), ...await hero.locator('a.action').all()]) {
                    await expect(element).toBeInViewport({ ratio: 1 })
                    await expectWhole(page, element)
                }
                const results = await new AxeBuilder({ page })
                    .include('#home')
                    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'])
                    .analyze()
                expect(results.violations.map((rule) => `${rule.id}: ${rule.nodes.map((node) => node.target).join(', ')}`)).toEqual([])
                // Axe cannot give a contrast to a text on an image or a gradient: each text must have a verdict.
                expect(results.incomplete.filter((rule) => rule.id === 'color-contrast').flatMap((rule) => rule.nodes.map((node) => node.target)))
                    .toEqual([])
                mkdirSync(captures, { recursive: true })
                await page.screenshot({ path: join(captures, `home-${width}-${scheme}.png`), fullPage: true })
            })

            test('reaches each link and question in visual order, both ways, with a visible focus', async ({ page }) => {
                await walkTheHome(page)
                mkdirSync(captures, { recursive: true })
                await part(page, 'hero').locator('a.action').first().focus()
                await page.screenshot({ path: join(captures, `home-focus-${width}-${scheme}.png`) })
            })

            test('surrounds the title and the logo with a halo of the brand colors, and keeps an AA contrast on it', async ({ page }) => {
                await page.goto(base, { waitUntil: 'networkidle' })
                await settle(page)
                const hero = part(page, 'hero')
                const brand = await page.evaluate(() => ['--vp-c-brand-1', '--vp-c-brand-2', '--bfm-teal', '--bfm-amber'].map((name) => {
                    const probe = document.body.appendChild(document.createElement('span'))
                    probe.style.color = `var(${name})`
                    const color = getComputedStyle(probe).color
                    probe.remove()
                    return color
                }))
                // Each color of the decorative layers of the top of the page, which hide from assistive technologies,
                // is a brand color, in any opacity: their background colors, gradients, and shadows.
                const paints = await hero.evaluate((node) => [...node.querySelectorAll('[aria-hidden="true"]')].flatMap((element) => {
                    const style = getComputedStyle(element)
                    return [style.backgroundColor, style.backgroundImage, style.boxShadow]
                }))
                const stops = paints.flatMap((paint) => paint.match(/rgba?\([^)]*\)/g) ?? []).map(parseColor).filter((color) => color.a > 0)
                expect(stops.length, 'Colors of the halo').toBeGreaterThan(0)
                const brandColors = brand.map(parseColor)
                for (const stop of stops) {
                    expect(brandColors.some((color) => color.r === stop.r && color.g === stop.g && color.b === stop.b), `Color ${JSON.stringify(stop)} of the halo`).toBe(true)
                }
                // The texts, their colors, and their boxes; then the colors that the page shows behind them, without them.
                const page0 = await backgroundBehind(hero.locator('h1'))
                const texts = await hero.locator('h1, p, p a').evaluateAll((nodes) => nodes.map((node) => {
                    const rect = node.getBoundingClientRect()
                    return { text: (node.textContent ?? '').trim().slice(0, 40), color: getComputedStyle(node).color, box: { x: rect.x, y: rect.y, width: rect.width, height: rect.height } }
                }))
                const logo = await hero.locator('img').evaluate((node) => {
                    const rect = node.getBoundingClientRect()
                    return { x: rect.x - 24, y: rect.y - 24, width: rect.width + 48, height: rect.height + 48 }
                })
                await page.addStyleTag({ content: '#home [data-section="hero"] :is(h1, p, a, img) { visibility: hidden !important }' })
                const differs = (colors: Color[]) => colors.some((color) => ratio(color, page0) > 1.02 || Math.abs(color.r - page0.r) + Math.abs(color.g - page0.g) + Math.abs(color.b - page0.b) > 12)
                expect(differs(await shownColors(page, texts[0].box)), 'Halo behind the title').toBe(true)
                expect(differs(await shownColors(page, logo)), 'Halo around the logo').toBe(true)
                for (const { text, color, box } of texts) {
                    const behind = await shownColors(page, box)
                    const worst = Math.min(...behind.map((background) => ratio(over(parseColor(color), background), background)))
                    expect(worst, `Contrast of "${text}" on the least favorable color behind it`).toBeGreaterThanOrEqual(4.5)
                }
            })

            test('brings in the top of the page once, in a short animation, without a layout shift', async ({ page }) => {
                await page.goto(base, { waitUntil: 'networkidle' })
                const entries = await part(page, 'hero').evaluate((node) => [node, ...node.querySelectorAll('*')].flatMap((element) => {
                    const style = getComputedStyle(element)
                    return style.animationName === 'none' ? [] : [{
                        holdsTitle: element.contains(node.querySelector('h1')),
                        iterations: style.animationIterationCount,
                        seconds: Math.max(...style.animationDuration.split(',').map(parseFloat)) + Math.max(...style.animationDelay.split(',').map(parseFloat)),
                    }]
                }))
                expect(entries.some((entry) => entry.holdsTitle), 'An animation that brings in the title').toBe(true)
                for (const entry of entries) {
                    expect(entry.iterations).toBe('1')
                    expect(entry.seconds).toBeGreaterThan(0)
                    expect(entry.seconds).toBeLessThanOrEqual(1)
                }
                await settle(page)
                // The web fonts replace the fallback fonts after the first paint: the navigation bar and the sections
                // below the top of the page can move then. The entry moves no element of the top of the page.
                const moved = await page.evaluate(() => new Promise<string[]>((done) => {
                    const hero = document.querySelector('#home > section[data-section="hero"]')!
                    type Shift = PerformanceEntry & { sources: { node?: Node }[] }
                    new PerformanceObserver((list) => done((list.getEntries() as Shift[])
                        .flatMap((entry) => entry.sources.map((source) => source.node))
                        .filter((node): node is Element => node instanceof Element && (hero.contains(node) || node.contains(hero)))
                        .map((node) => node.outerHTML.slice(0, 80))))
                        .observe({ type: 'layout-shift', buffered: true })
                    setTimeout(() => done([]), 500)
                }))
                expect(moved, 'Elements of the top of the page that a layout shift moves').toEqual([])
            })

            test('makes each card, button, and score react to the pointer in a short transition, and each button to the focus', async ({ page }) => {
                await page.goto(base, { waitUntil: 'networkidle' })
                await settle(page)
                for (const { name, hover, target } of await pointerTargets(page)) {
                    const before = await look(target)
                    await hover.hover()
                    const seconds = await longestTransition(target)
                    expect(seconds, `Transition of ${name}`).toBeGreaterThan(0)
                    expect(seconds, `Transition of ${name}`).toBeLessThanOrEqual(0.3)
                    await settle(page)
                    const hovered = await look(target)
                    expect(hovered, `Reaction of ${name} to the pointer`).not.toEqual(before)
                    await page.mouse.move(0, page.viewportSize()!.height - 1)
                    await settle(page)
                    expect(await look(target), `${name} after the pointer goes`).toEqual(before)
                    if (!name.startsWith('button')) continue
                    await target.focus()
                    expect(await target.evaluate((node) => node.matches(':focus-visible'))).toBe(true)
                    await settle(page)
                    expect(await look(target), `Reaction of ${name} to the focus`).toEqual(hovered)
                    await target.blur()
                }
            })

            test('opens and closes each question in a short, smooth change of its height', async ({ page }) => {
                await page.goto(base, { waitUntil: 'networkidle' })
                for (const question of await part(page, 'faq').locator('details').all()) {
                    const summary = question.locator('summary')
                    for (const opens of [true, false]) {
                        expectSmoothChange(await heightsAfterClick(question), `${await summary.textContent()}`)
                        await settle(page)
                        if (opens) {
                            await expect(question).toHaveAttribute('open', '')
                            await expect(question.locator('p').first()).toBeVisible()
                        } else {
                            await expect(question).not.toHaveAttribute('open', '')
                            await expect(question.locator('p').first()).toBeHidden()
                        }
                    }
                }
            })
        })
    }
}

for (const width of widths) {
    test(`gives a soft shadow to the example, the features, the steps, and the scores, and makes the features and the steps cards, as distinct in dark as in light, at ${width} px`, async ({ page }) => {
        await page.setViewportSize({ width, height: 844 })
        const edges: Record<string, { surface: number, border: number }> = {}
        for (const scheme of schemes) {
            await page.emulateMedia({ colorScheme: scheme })
            await page.goto(base, { waitUntil: 'networkidle' })
            await expect(page.locator('html')).toHaveClass(scheme === 'dark' ? /\bdark\b/ : /^(?!.*\bdark\b)/)
            await settle(page)
            await expectSoftShadow(example(page), `the example in ${scheme}`)
            for (const [index, score] of (await scores(page).all()).entries()) await expectSoftShadow(score.locator('img'), `score ${index + 1} in ${scheme}`)
            const cards = [...await featureCards(page).all(), ...await stepCards(page).all()]
            expect(cards.length).toBeGreaterThan(0)
            const measures = []
            for (const [index, card] of cards.entries()) {
                await expectSoftShadow(card, `card ${index + 1} in ${scheme}`)
                measures.push(await cardEdges(card))
            }
            edges[scheme] = {
                surface: Math.min(...measures.map((measure) => measure.surface)),
                border: Math.min(...measures.map((measure) => measure.border)),
            }
        }
        // The surface differs from the page, and the border stands out more: the levels of the default light theme.
        expect(edges.light.surface, 'Contrast of the surface of the cards with the page, in light').toBeGreaterThanOrEqual(1.05)
        expect(edges.light.border, 'Contrast of the border of the cards with the page, in light').toBeGreaterThanOrEqual(1.2)
        expect(edges.dark.surface, 'Surface of the cards in dark, against light').toBeGreaterThanOrEqual(edges.light.surface)
        expect(edges.dark.border, 'Border of the cards in dark, against light').toBeGreaterThanOrEqual(edges.light.border)
    })

    for (const scheme of schemes) {
        test.describe(`home on a touch screen at ${width} px in ${scheme}`, () => {
            test.use({ viewport: { width, height: 844 }, colorScheme: scheme, hasTouch: true, isMobile: true })

            test('keeps no hover state after a touch', async ({ page }) => {
                // A touch on a link would open its page: the check keeps the home page. Its listener comes before the
                // one of the VitePress router, which also listens on the window in the capture phase.
                await page.addInitScript(() => window.addEventListener('click', (event) => event.preventDefault(), { capture: true }))
                await page.goto(base, { waitUntil: 'networkidle' })
                expect(await page.evaluate(() => matchMedia('(hover: hover)').matches), 'A screen without hover').toBe(false)
                await settle(page)
                for (const { name, hover, target } of await pointerTargets(page)) {
                    const before = await look(target)
                    await hover.tap()
                    await settle(page)
                    expect(await look(target), `${name} after a touch`).toEqual(before)
                }
            })
        })
    }
}

// A zoom of 200 % on a window of 1440 x 844 px: half the CSS pixels, each on two device pixels.
for (const scheme of schemes) {
    test.describe(`home at 200 % zoom in ${scheme}`, () => {
        test.use({ viewport: { width: 720, height: 422 }, deviceScaleFactor: 2, colorScheme: scheme })

        test('reaches each link and question in visual order, both ways, with a visible focus', async ({ page }) => {
            await walkTheHome(page)
        })
    })
}

test('opens the install guide from the main action with the keyboard', async ({ page }) => {
    await page.goto(base, { waitUntil: 'networkidle' })
    await part(page, 'hero').locator('a.action').first().focus()
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL(route('docs/guide/install.md'))
    await expect(page.locator('.vp-doc h1')).toHaveText(pageTitle(read(join(root, 'docs/guide/install.md'))))
})

test.describe('home with reduced motion', () => {
    test.use({ reducedMotion: 'reduce' })

    test('plays no animation and no transition', async ({ page }) => {
        await page.goto(base, { waitUntil: 'networkidle' })
        await expect(home(page).locator('> section')).toHaveCount(sections.length)
        for (const element of await home(page).locator('a[href]:visible, summary').all()) {
            await element.hover()
            await element.focus()
        }
        for (const card of [...await featureCards(page).all(), ...await stepCards(page).all()]) await card.hover()
        // Each question opens at once: no frame shows a height between the closed and the open question.
        for (const question of await part(page, 'faq').locator('details').all()) {
            const { before, frames } = await heightsAfterClick(question)
            const after = frames.at(-1)!.height
            expect(after, 'Height of the open question').toBeGreaterThan(before)
            expect(frames.filter((frame) => before + 1 < frame.height && frame.height < after - 1), 'Frames of an opening').toEqual([])
        }
        // Each element and each of its parts that can move: its ::before and ::after, and the content of a question.
        const moving = await page.evaluate(() => [...document.querySelectorAll('#home, #home *')].flatMap((node) => {
            const parts = [null, '::before', '::after', ...(node.tagName === 'DETAILS' ? ['::details-content'] : [])]
            return parts.flatMap((pseudo) => {
                const style = getComputedStyle(node, pseudo)
                const transitions = style.transitionDuration.split(',').map((value) => parseFloat(value))
                const animated = Boolean(style.animationName) && style.animationName !== 'none'
                return animated || transitions.some((value) => value > 0) ? [`${pseudo ?? ''} ${node.outerHTML.slice(0, 80)}`] : []
            })
        }))
        expect(moving).toEqual([])
        expect(await page.evaluate(() => document.getAnimations().length)).toBe(0)
    })
})

test('moves on hover when the visitor allows motion', async ({ page }) => {
    await page.goto(base, { waitUntil: 'networkidle' })
    const durations = await home(page).locator('a.action').evaluateAll((nodes) => nodes.map((node) => parseFloat(getComputedStyle(node).transitionDuration)))
    expect(durations.length).toBeGreaterThan(0)
    for (const duration of durations) expect(duration).toBeGreaterThan(0)
})

// The texts that the features of site/index.md must give, while they are the features of the home page.
// The features of the README are its own: the test of the features above checks them against the README.
const homeFeatureTexts = [
    {
        fact: 'says that the user approves the access that the client asks for',
        title: 'Keep your permissions',
        text: 'Each call uses the BookStack account that signs in, with its roles and permissions. '
            + 'You approve the access that the client asks for.',
    },
    {
        fact: 'names the audit log, the accounts, and the roles that an administrator can manage',
        title: 'Administer BookStack',
        text: 'Read the audit log, and manage accounts and roles: list, read, create, change, and delete them. '
            + 'These actions need administrative access that you approve, and BookStack still checks your permissions. '
            + 'To choose an owner or a role for content permissions, write access can list account and role names, '
            + 'if your BookStack permissions allow it.',
        link: new RegExp(`^${base}docs/guide/use\\.html#manage-accounts$`),
    },
]

for (const { fact, title, text, link } of homeFeatureTexts) {
    test(`${fact}, while the features come from the home page`, async ({ page }) => {
        await page.goto(base)
        const feature = part(page, 'features').locator('li').filter({ has: page.getByRole('heading', { name: title }) })
        if (featureSource() === 'README.md') {
            expect(read(join(site, 'index.md')), 'features: in site/index.md with a "## Features" section in README.md').not.toMatch(/^features:/m)
            return
        }
        await expect(feature.locator('p')).toHaveText(text)
        if (link) await expect(feature.locator('a')).toHaveAttribute('href', link)
    })
}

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

        test('uses its own name, logo, colors, and fonts on the home page and on a guide page', async ({ page }) => {
            const looks: { brand: string, heading: string, body: string }[] = []
            for (const [url, heading] of [[base, '#home h1'], [route('docs/guide/install.md'), '.vp-doc h1']]) {
                await page.goto(url)
                await expect(page.locator('.VPNavBarTitle')).toContainText('BookStack Full MCP')
                await expect(page.locator('.VPNavBarTitle img.logo')).toBeVisible()
                const look = await page.evaluate((heading) => {
                    const probe = document.body.appendChild(document.createElement('span'))
                    probe.style.color = 'var(--vp-c-brand-1)'
                    const brand = getComputedStyle(probe).color
                    probe.remove()
                    return { brand, heading: getComputedStyle(document.querySelector(heading)!).fontFamily, body: getComputedStyle(document.body).fontFamily }
                }, heading)
                expect(look.brand).toMatch(/^rgb\(/)
                expect(defaultBrand).not.toContain(look.brand)
                expect(look.heading).toContain('Fraunces Variable')
                expect(look.body).toContain('Source Sans 3 Variable')
                looks.push(look)
                const loaded = await page.evaluate(async () => {
                    await document.fonts.ready
                    return [...document.fonts].filter((font) => font.status === 'loaded').map((font) => font.family)
                })
                expect(loaded).toEqual(expect.arrayContaining(['Fraunces Variable', 'Source Sans 3 Variable']))
            }
            expect(looks[1]).toEqual(looks[0])
        })
    })
}
