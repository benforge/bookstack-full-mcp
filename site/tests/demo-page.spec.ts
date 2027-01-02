import { expect, test, type Page } from '@playwright/test'
import { dateMarks, frameKey, readPage } from '../../scripts/demo/film.mjs'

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

    test('gives the privacy check the text of the page as the page shows it', async ({ page }) => {
        const { text } = await read(page, 'Last backup failed 17 hours ago', '17 hours ago')
        expect(text).toBe(await page.evaluate(() => document.body.innerText))
        expect(text).toContain('Created 17 hours ago by Morgan Lee')
        for (const mark of dateMarks) expect(text).not.toContain(mark)
    })
})
