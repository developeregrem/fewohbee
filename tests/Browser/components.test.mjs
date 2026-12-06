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

/** Moves the mouse onto `selector` (from a point beside it, so the element sees it come in) */
async function hover(page, selector) {
    const { x, y } = await page.centreOf(selector);
    await page.mouse('mouseMoved', 5, 5);
    await page.mouse('mouseMoved', x, y);
}

const shownTooltip = (page) => page.evaluate(() => document.querySelector('.tooltip.show')?.textContent ?? null);

uiTest('a tooltip works in content added later and goes with its element', page, async (page) => {
    await page.goto(`${baseUrl}/customers/`);
    await page.evaluate(() => {
        document.querySelector('.app-main').insertAdjacentHTML('afterbegin', `
            <div id="tooltip-test" class="p-5">
                <button type="button" id="with-tooltip" class="btn btn-secondary" data-bs-toggle="tooltip" title="Added later">Hover</button>
                <div id="elsewhere" class="p-5"></div>
            </div>`);
    });

    await hover(page, '#with-tooltip');
    await page.waitFor(() => document.querySelector('.tooltip.show')?.textContent === 'Added later', { message: 'no tooltip on content added later' });

    // Moved within the page, the tooltip goes off the screen and shows again on the next hover
    await page.evaluate(() => document.getElementById('elsewhere').append(document.getElementById('with-tooltip')));
    assert.equal(await shownTooltip(page), null, 'the tooltip stays after its element moved');
    await new Promise((resolve) => setTimeout(resolve, 400));
    await hover(page, '#with-tooltip');
    await page.waitFor(() => document.querySelector('.tooltip.show')?.textContent === 'Added later', { message: 'no tooltip after the element moved' });

    // Removed (content replaced while the mouse is on it): the tooltip goes with it, no error after
    await page.evaluate(() => document.getElementById('tooltip-test').remove());
    assert.equal(await page.count('.tooltip'), 0, 'the tooltip stays after its element went');
    await new Promise((resolve) => setTimeout(resolve, 400));
});
