import { expect, test, type Page } from '@playwright/test'
import { dateMarks, findWaits, frameKey, readPage } from '../../scripts/demo/film.mjs'

// How the recorder of the demonstration films, scripts/demo/record.mjs, reads a BookStack page.

// A book page with the markup of BookStack v26.12.1 around its dates: an element whose title has the absolute date,
// and whose text has the relative time (resources/views/entities/meta.blade.php, line 34, and
// resources/views/common/activity-item.blade.php, line 29). A hidden paragraph and a script also have the relative
// time, but the page does not show them.
function bookPage(title: string, created: string): string {
    return `<!doctype html><title>Fake BookStack</title><h1>${title}</h1>
<div class="entity-meta-item"><div>Created <span title="2027-01-02 09:43:00 UTC">${created}</span>
by <a href="/user/morgan-lee">Morgan Lee</a></div></div><div class="activity-list-item"><div>Morgan Lee created book <a href="/books/incident-report">${title}</a><br>
<span class="text-muted" title="2027-01-02 09:43:00 UTC"><small><svg width="1" height="1"></svg>${created}</small></span></div></div>
<p style="display: none">Hidden since ${created}</p>
<script>window.created = '${created}'</script>`
}

async function read(page: Page, title: string, created: string): Promise<{ text: string, key: string }> {
    await page.setContent(bookPage(title, created))
    return page.evaluate(readPage, dateMarks)
}

test.describe('BookStack page of the demonstration recorder', () => {
    test('keeps a relative time of a title in the image, and masks a date of BookStack that changes alone', async ({ page }) => {
        const key = async (title: string, created: string) => frameKey(['Ready'], (await read(page, title, created)).key)
        const before = await key('Last backup failed 17 hours ago', '17 hours ago')
        expect(await key('Last backup failed 22 hours ago', '22 hours ago')).not.toBe(before)
        expect(await key('Last backup failed 17 hours ago', '22 hours ago')).toBe(before)
    })

    // The other dates of the BookStack views: an entity without a user (entities/meta.blade.php, lines 42 and 59),
    // and a book card of a shelf (entities/grid-item.blade.php, lines 13 and 14).
    test('masks a date of the other BookStack views that changes alone', async ({ page }) => {
        const key = async (created: string) => {
            await page.setContent(`<h1>Operations</h1><div class="entity-meta"><div class="entity-meta-item"><svg width="1" height="1"></svg>
<span title="2027-01-02 09:43:00 UTC">Created ${created}</span></div></div>
<a href="/books/disaster-recovery" class="grid-card"><div class="grid-card-content"><h2>Disaster recovery</h2></div>
<div class="grid-card-footer text-muted"><p><svg width="1" height="1"></svg><span title="2027-01-02 09:43:00 UTC">Updated ${created}</span></p></div></a>`)
            return frameKey(['Ready'], (await page.evaluate(readPage, dateMarks)).key)
        }
        expect(await key('22 hours ago')).toBe(await key('17 hours ago'))
    })

    // A relative time in a text of the page is content, even when its element has a date in its title.
    const contents = [
        `<p><a href="/report" title="2027-01-02 09:43:00 UTC">Last backup failed N hours ago</a></p>`,
        `<p>Created <span title="2027-01-02 09:43:00 UTC">N hours ago</span> by Morgan Lee</p>`,
    ]
    for (const content of contents) {
        test(`keeps a relative time of a content in the image: ${content}`, async ({ page }) => {
            const key = async (hours: number, created: string) => {
                await page.setContent(bookPage('Incident report', created).replace('<h1>', `${content.replace('N hours', `${hours} hours`)}<h1>`))
                return frameKey(['Ready'], (await page.evaluate(readPage, dateMarks)).key)
            }
            const before = await key(17, '17 hours ago')
            expect(await key(22, '17 hours ago')).not.toBe(before)
            expect(await key(17, '22 hours ago')).toBe(before)
        })
    }

    // Pages that the key must tell apart, as body.innerText does: a text in an element without a box of its own, and
    // words in separate elements with or without a space between them.
    const versions = [
        ['<h1>Incident report</h1><p style="display: contents">Last backup failed 17 hours ago</p>',
            '<h1>Incident report</h1><p style="display: contents">Last backup failed 22 hours ago</p>'],
        ['<p>Type <code>git</code> <code>status</code></p>', '<p>Type <code>git</code><code>status</code></p>'],
    ]
    for (const [first, second] of versions) {
        test(`keeps the rendered text of the page in the image: ${second}`, async ({ page }) => {
            const read = async (html: string) => {
                await page.setContent(html)
                return { ...await page.evaluate(readPage, dateMarks), shown: await page.evaluate(() => document.body.innerText) }
            }
            const [before, after] = [await read(first), await read(second)]
            expect(frameKey(['Ready'], after.key)).not.toBe(frameKey(['Ready'], before.key))
            for (const { key, shown } of [before, after]) expect(key).toBe(shown)
        })
    }

    // Pages whose texts have the characters of the marks, or the text that a date becomes in the image. Only the
    // rendered text tells them apart.
    const marked = [
        ['<p>&#xE000;Backup 17&#xE001;</p>', '<p>&#xE000;Backup 22&#xE001;</p>'],
        ['<p>&#xE002;0</p>', '<p>&#xE000;</p>'],
        ['<div class="entity-meta-item"><div>Created <span title="2027-01-02 09:43:00 UTC">17 hours ago</span></div></div>',
            '<div class="entity-meta-item"><div>Created <span>some time ago</span></div></div>'],
    ]
    for (const [first, second] of marked) {
        test(`keeps a text like the marks of a date in the image: ${second}`, async ({ page }) => {
            const read = async (html: string) => {
                await page.setContent(html)
                const { text, key } = await page.evaluate(readPage, dateMarks)
                expect(text).toBe(await page.evaluate(() => document.body.innerText))
                return frameKey(['Ready'], key)
            }
            const keys = [await read(first), await read(second)]
            expect(keys[1]).not.toBe(keys[0])
            const samples = Array.from({ length: 16 }, (_, index) => ({ time: index / 4, key: keys[+(index >= 4 && index < 12)] }))
            expect(findWaits(samples)).toEqual([])
        })
    }

    test('masks a date of BookStack that changes alone in a page with the characters of the marks', async ({ page }) => {
        const key = async (created: string) => {
            await page.setContent(bookPage('Incident report', created).replace('<h1>', '<p>&#xE000;Backup&#xE001; &#xE002;</p><h1>'))
            return frameKey(['Ready'], (await page.evaluate(readPage, dateMarks)).key)
        }
        expect(await key('22 hours ago')).toBe(await key('17 hours ago'))
    })

    test('gives the rendered text of a BookStack page as its key, with the marks around its dates only', async ({ page }) => {
        const { text, key } = await read(page, 'Incident report', '17 hours ago')
        const [open, close] = dateMarks
        expect(key.replaceAll(`${open}17 hours ago${close}`, '17 hours ago')).toBe(text)
        expect(key.split(open)).toHaveLength(3)
    })

    test('leaves the page as it was after the read', async ({ page }) => {
        await page.setContent(bookPage('Incident report', '17 hours ago'))
        const html = await page.evaluate(() => document.body.innerHTML)
        await page.evaluate(readPage, dateMarks)
        expect(await page.evaluate(() => document.body.innerHTML)).toBe(html)
    })

    test('gives the privacy check the text of the page as the page shows it', async ({ page }) => {
        const { text } = await read(page, 'Last backup failed 17 hours ago', '17 hours ago')
        expect(text).toBe(await page.evaluate(() => document.body.innerText))
        expect(text).toContain('Created 17 hours ago by Morgan Lee')
        for (const mark of dateMarks) expect(text).not.toContain(mark)
    })
})
