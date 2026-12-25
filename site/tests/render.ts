import type { Locator } from '@playwright/test'
import { join } from 'node:path'
import { site } from './source'

// The four renderings that the checks cover: a phone and a desktop width, in light and dark.
export const widths = [390, 1440]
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

// True when the element shows an outline, such as a focus ring.
export function hasOutline(element: Locator): Promise<boolean> {
    return element.evaluate((node) => {
        const style = getComputedStyle(node)
        return style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0
    })
}
