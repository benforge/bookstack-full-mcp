import type { Locator, Page } from '@playwright/test'
import { join } from 'node:path'
import { site } from './source'

// The four renderings that the checks cover: a phone and a desktop width, in light and dark.
export const widths = [375, 1440]
export const schemes = ['light', 'dark'] as const

export const captures = process.env.SITE_CAPTURES ?? join(site, 'captures')

// The WCAG contrast ratio between a color of an element and the colors behind it.
// The text of an element is on the background of the element. An outline is on the background of the element
// only when it is inside the element, with a negative offset. Else it is on the backgrounds of its ancestors.
export function contrast(element: Locator, property: 'color' | 'outline-color' = 'color'): Promise<number> {
    return element.evaluate((node, property) => {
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
        const style = getComputedStyle(node)
        const inside = property === 'color' || parseFloat(style.outlineOffset) < 0
        const layers: ReturnType<typeof parse>[] = []
        for (let element: Element | null = inside ? node : node.parentElement; element; element = element.parentElement) {
            const style = getComputedStyle(element)
            if (style.backgroundImage !== 'none') throw new Error(`Image behind the ${property}: ${style.backgroundImage}`)
            layers.push(parse(style.backgroundColor))
        }
        const background = layers.reduceRight((below, layer) => over(layer, below), { r: 255, g: 255, b: 255, a: 1 })
        const foreground = over(parse(style.getPropertyValue(property)), background)
        const luminance = (color: typeof foreground) => {
            const channel = (value: number) => {
                const c = value / 255
                return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
            }
            return 0.2126 * channel(color.r) + 0.7152 * channel(color.g) + 0.0722 * channel(color.b)
        }
        const [light, dark] = [luminance(foreground), luminance(background)].sort((a, b) => b - a)
        return (light + 0.05) / (dark + 0.05)
    }, property)
}

export interface Color {
    r: number
    g: number
    b: number
    a: number
}

// A color of getComputedStyle, such as rgb(1, 2, 3) or rgba(1, 2, 3, 0.5).
export function parseColor(value: string): Color {
    const [r, g, b, a = 1] = value.match(/[\d.]+/g)!.map(Number)
    return { r, g, b, a }
}

// The color that a color with an alpha channel gives on an opaque color.
export function over(top: Color, bottom: Color): Color {
    const mix = (up: number, down: number) => up * top.a + down * (1 - top.a)
    return { r: mix(top.r, bottom.r), g: mix(top.g, bottom.g), b: mix(top.b, bottom.b), a: 1 }
}

// The WCAG contrast ratio of two opaque colors.
export function ratio(one: Color, other: Color): number {
    const luminance = (color: Color) => {
        const channel = (value: number) => {
            const c = value / 255
            return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
        }
        return 0.2126 * channel(color.r) + 0.7152 * channel(color.g) + 0.0722 * channel(color.b)
    }
    const [light, dark] = [luminance(one), luminance(other)].sort((a, b) => b - a)
    return (light + 0.05) / (dark + 0.05)
}

// The colors that the window shows in a box, once each: a screenshot of the box, read back by a canvas of the page.
export async function shownColors(page: Page, box: { x: number, y: number, width: number, height: number }): Promise<Color[]> {
    const width = page.viewportSize()!.width
    const x = Math.max(0, Math.floor(box.x))
    const clip = { x, y: Math.max(0, Math.floor(box.y)), width: Math.min(width, Math.ceil(box.x + box.width)) - x, height: Math.ceil(box.height) }
    const png = await page.screenshot({ clip, scale: 'css', animations: 'disabled' })
    return page.evaluate(async (data) => {
        const image = new Image()
        image.src = `data:image/png;base64,${data}`
        await image.decode()
        const canvas = document.createElement('canvas')
        canvas.width = image.width
        canvas.height = image.height
        const context = canvas.getContext('2d')!
        context.drawImage(image, 0, 0)
        const bytes = context.getImageData(0, 0, image.width, image.height).data
        const seen = new Set<number>()
        for (let index = 0; index < bytes.length; index += 4) seen.add((bytes[index] << 16) | (bytes[index + 1] << 8) | bytes[index + 2])
        return [...seen].map((value) => ({ r: value >> 16, g: (value >> 8) & 255, b: value & 255, a: 1 }))
    }, png.toString('base64'))
}

// The opaque color behind an element: the backgrounds of its ancestors, on the white of the canvas.
export function backgroundBehind(element: Locator): Promise<Color> {
    return element.evaluate((node) => {
        const layers: string[] = []
        for (let parent = node.parentElement; parent; parent = parent.parentElement) layers.push(getComputedStyle(parent).backgroundColor)
        return layers
    }).then((layers) => layers.map(parseColor).reduceRight((below, layer) => over(layer, below), { r: 255, g: 255, b: 255, a: 1 }))
}

// Waits until each CSS animation and transition of the page that has an end is over. document.getAnimations() does
// not list the transition of ::details-content in Chrome: the wait also lasts until the height of each question stays
// the same for two frames.
export async function settle(page: Page) {
    await page.evaluate(async () => {
        await Promise.all(document.getAnimations()
            .filter((animation) => animation.effect?.getComputedTiming().endTime !== Infinity)
            .map((animation) => animation.finished))
        const heights = () => [...document.querySelectorAll('details')].map((node) => node.getBoundingClientRect().height).join()
        const frame = () => new Promise((done) => requestAnimationFrame(done))
        for (let last = '', step = 0; step < 120; step++) {
            await frame()
            await frame()
            const now = heights()
            if (now === last) break
            last = now
        }
    })
}

// True when the element shows an outline, such as a focus ring.
export function hasOutline(element: Locator): Promise<boolean> {
    return element.evaluate((node) => {
        const style = getComputedStyle(node)
        return style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0
    })
}
