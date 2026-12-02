// Small Stimulus controllers that pages put together, tried on markup added to a page of the app
// where the data for a real case is missing (e.g. a guest with more than ten stays).
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, signedInPage, uiTest } from './support/app.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1280, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

function visibleRows(page) {
    return page.evaluate(() => [...document.querySelectorAll('#paged tbody tr')].filter((row) => !row.hidden).map((row) => row.textContent));
}

uiTest('paged-rows shows ten rows at a time with a pager', page, async (page) => {
    await page.goto(`${baseUrl}/customers/`);
    await page.evaluate(() => {
        const rows = Array.from({ length: 25 }, (_, index) => `<tr><td>Row ${index + 1}</td></tr>`).join('');
        document.querySelector('.app-main').insertAdjacentHTML('afterbegin', `
            <div id="paged" data-controller="paged-rows" data-paged-rows-per-page-value="10">
                <table class="table"><tbody data-paged-rows-target="rows">${rows}</tbody></table>
                <nav data-paged-rows-target="pager"></nav>
            </div>`);
    });
    await page.waitFor('#paged .pagination');

    assert.deepEqual(await visibleRows(page), Array.from({ length: 10 }, (_, index) => `Row ${index + 1}`));
    // « 1 2 3 »
    assert.equal(await page.count('#paged .page-item'), 5);

    await page.click('#paged .page-link[data-page="3"]');
    assert.deepEqual(await visibleRows(page), ['Row 21', 'Row 22', 'Row 23', 'Row 24', 'Row 25']);
    assert.equal(await page.attribute('#paged .page-item.active .page-link', 'data-page'), '3');
    assert.equal(await page.count('#paged .page-item.disabled'), 1, 'only "next" is disabled on the last page');
});
