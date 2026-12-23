// The bars of the frame on a phone: swiping up slides them away only where the page still scrolls
// without them, so there is always a way to bring them back. The page's own content is hidden and
// replaced by a block of a set height for each case; nothing is saved.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, controllersLoaded, signedInPage, uiTest } from './support/app.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 390, height: 844, touch: true });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const hidden = () => document.documentElement.classList.contains('app-bars-hidden');

/** Opens a page whose main area holds only a block of the given size (see setSize) */
async function pageOfSize(page, size) {
    await page.goto(`${baseUrl}/customers/`);
    await controllersLoaded(page, 'hide-nav');

    return setSize(page, size);
}

/**
 * Sizes the block: 'empty', 'tight' (the page scrolls by half the bottom bar's room, so it fits
 * once the bar is away) or 'long' (three screens)
 */
function setSize(page, size) {
    return page.evaluate((size) => {
        const main = document.querySelector('.app-main');
        let block = document.getElementById('browser-test-block');
        if (!block) {
            const style = document.createElement('style');
            style.textContent = '.app-main > :not(#browser-test-block) { display: none !important; }';
            document.head.append(style);
            block = document.createElement('div');
            block.id = 'browser-test-block';
            main.append(block);
        }
        const room = parseFloat(getComputedStyle(main).paddingBottom) || 0;
        const top = block.getBoundingClientRect().top + window.scrollY;
        const heights = { empty: 0, tight: window.innerHeight - top - room / 2, long: window.innerHeight * 3 };
        block.style.height = `${heights[size]}px`;

        return { room, overflow: document.documentElement.scrollHeight - window.innerHeight };
    }, size);
}

/** The page has stopped moving: a swipe leaves it gliding on for a while */
function scrollSettled(page) {
    return page.evaluate(() => new Promise((resolve) => {
        let last = null;
        let still = 0;
        const step = () => {
            still = window.scrollY === last ? still + 1 : 0;
            last = window.scrollY;
            if (still >= 10) {
                resolve();
            } else {
                requestAnimationFrame(step);
            }
        };
        requestAnimationFrame(step);
    }));
}

uiTest('a page that fits the screen without the bars keeps them on a swipe up', page, async (page) => {
    // Scrolls a little with the bars, fits without them: hidden, nothing would bring them back
    const { room, overflow } = await pageOfSize(page, 'tight');
    assert.ok(room > 0, 'the main area keeps no room for the bottom bar');
    assert.ok(overflow > 0 && overflow < room, `the page should scroll by less than the bottom bar, scrolls by ${overflow}`);

    await page.swipe('.app-main', { dy: -250 });
    assert.equal(await page.evaluate(hidden), false, 'the bars went away on a page that fits without them');
});

uiTest('on a longer page the bars slide away, come back at the top and after the page got short', page, async (page) => {
    await pageOfSize(page, 'long');
    await page.swipe('.app-main', { dy: -250 });
    await page.waitFor(hidden, { message: 'a swipe up keeps the bars' });
    await scrollSettled(page);
    assert.ok(await page.evaluate(() => window.scrollY > 0), 'the swipe did not scroll the page');

    await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
    await page.waitFor(() => !document.documentElement.classList.contains('app-bars-hidden'), { message: 'the bars stay away at the top' });

    // The content gets short while the bars are away: the page moves to its top, they come back
    await page.swipe('.app-main', { dy: -250 });
    await page.waitFor(hidden, { message: 'a second swipe up keeps the bars' });
    await scrollSettled(page);
    await setSize(page, 'empty');
    await page.waitFor(() => !document.documentElement.classList.contains('app-bars-hidden'), { message: 'the bars stay away on a page that got short' });
});
