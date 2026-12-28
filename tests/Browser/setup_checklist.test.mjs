// The setup checklist above the reservation plan: what a step adds is saved in the dialog without
// leaving the start page, a recommendation is skipped in place, it stays folded or open as the
// operator left it, and the plan takes the height it leaves. The setup is begun in the database and put back as app:first-run leaves it.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, controllersLoaded, deleteListEntry, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { runSql } from './support/database.mjs';

const checklist = '[data-test="setup-checklist"]';
const category = `Browser test category ${Date.now()}`;

let browserPage;
before(async () => {
    runSql("UPDATE app_settings SET setup_skipped_steps = '[]'");
    browserPage = await signedInPage({ width: 1280, height: 900 });
});
after(async () => {
    runSql("UPDATE app_settings SET setup_skipped_steps = '[]'");
    await browserPage?.close();
});
const page = () => browserPage;

/** The start page with the checklist open */
async function unfolded(page) {
    await page.goto(`${baseUrl}/reservation/`);
    await page.waitFor(checklist);
    await controllersLoaded(page, 'setup-checklist', 'remote-dialog');
    if (!(await page.evaluate((selector) => document.querySelector(selector).open, checklist))) {
        await page.click(`${checklist} > summary`);
    }
    await settled(page);
    await page.evaluate(() => { window.notReloaded = true; });
}

/** Unfolding has come to rest, so a click hits what it aims at */
function settled(page) {
    return page.waitFor(() => document.querySelector('[data-test="setup-checklist"]').getAnimations({ subtree: true })
        .every((animation) => animation.playState === 'finished'));
}

uiTest('what a step adds is saved without leaving the start page', page, async (page) => {
    await unfolded(page);

    await page.click('[data-setup-step="category"] button');
    await waitForDialog(page);
    await page.fill('#modal-content-ajax [name="room_category[name]"]', category);
    await page.fill('#modal-content-ajax [name="room_category[acronym]"]', 'BT');
    await page.click('#modal-content-ajax [type="submit"]');
    await page.waitFor(() => window.notReloaded === undefined && document.querySelector('[data-test="setup-checklist"]')?.open === true);
    assert.equal(await page.evaluate(() => location.pathname), '/reservation/');
    // Requests still running would overwrite the session of the next page: tests do not lock it
    await page.waitFor(() => document.querySelector('.js-fit-vh')?.style.maxHeight);

    await deleteListEntry(page, { list: '/settings/category/', text: category });
});

uiTest('a dialog closed without saving lets other dialogs of the page save as usual', page, async (page) => {
    await unfolded(page);

    await page.click('[data-setup-step="category"] button');
    await waitForDialog(page);
    await page.click('#modalCenter.show .btn-close');
    // Bootstrap reports the dialog closed once its backdrop is gone, too
    await page.waitFor(() => !document.body.classList.contains('modal-open'));

    assert.equal(await page.evaluate(() => document.dispatchEvent(new CustomEvent('ajax-form:saved', { cancelable: true }))), true);
    assert.equal(await page.evaluate(() => window.notReloaded), true);
});

uiTest('the invoice details refresh the checklist once their dialog closes', page, async (page) => {
    await unfolded(page);

    await page.click('[data-setup-step="invoice_issuer"] a');
    await waitForDialog(page);
    assert.equal(await page.evaluate(() => document.getElementById('nav-einvoice-tab').getAttribute('aria-selected')), 'true');

    await page.click('#modalCenter.show .btn-close');
    await page.waitFor(() => window.notReloaded === undefined && document.querySelector('[data-setup-step="invoice_issuer"]') !== null);
});

uiTest('a recommendation is skipped and taken up again in place', page, async (page) => {
    const button = '[data-setup-step="online_booking"] button';
    await unfolded(page);

    await page.click(button);
    await page.waitFor(() => document.querySelector('[data-setup-step="online_booking"]')?.dataset.setupState === 'skipped');
    await settled(page);
    await page.click(button);
    await page.waitFor(() => document.querySelector('[data-setup-step="online_booking"]')?.dataset.setupState === 'open');

    assert.equal(await page.evaluate(() => window.notReloaded), true);
});

uiTest('greeting and steps fold in one movement', page, async (page) => {
    await unfolded(page);

    const { open, animated, timings } = await page.evaluate((selector) => {
        const card = document.querySelector(selector);
        card.querySelector('summary').click();
        const animations = [card, ...card.querySelectorAll('summary *, summary')]
            .flatMap((element) => element.getAnimations()).filter((animation) => !(animation instanceof CSSTransition));
        const timing = (animation) => JSON.stringify([animation.effect.getTiming().duration, animation.effect.getTiming().easing]);

        return { open: card.open, animated: animations.some(({ effect }) => effect.target === card), timings: new Set(animations.map(timing)).size };
    }, checklist);

    assert.equal(open, true, 'The steps stay until they are folded away.');
    assert.equal(animated, true, 'The card itself moves.');
    assert.equal(timings, 1, 'Everything moves at the same pace.');
    await page.waitFor(() => !document.querySelector('[data-test="setup-checklist"]').open);
});

uiTest('folding it is remembered', page, async (page) => {
    await unfolded(page);
    await page.click(`${checklist} > summary`);
    await page.waitFor(() => !document.querySelector('[data-test="setup-checklist"]').open);

    await page.goto(`${baseUrl}/reservation/`);

    assert.equal(await page.evaluate((selector) => document.querySelector(selector).open, checklist), false);
});

uiTest('folded, it leaves its height to the plan at once', page, async (page) => {
    const height = () => page.evaluate(() => parseFloat(document.querySelector('.js-fit-vh').style.maxHeight));
    // The same height as after loading the page with the checklist folded
    await unfolded(page);
    await page.waitFor(() => document.querySelector('.js-fit-vh')?.style.maxHeight);
    const beside = await height();

    await page.click(`${checklist} > summary`);
    await page.waitFor(() => !document.querySelector('[data-test="setup-checklist"]').open);
    await settled(page);
    await page.waitFor(`() => parseFloat(document.querySelector('.js-fit-vh').style.maxHeight) > ${beside + 100}`);
    // One more frame: the plan follows the checklist frame by frame
    await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    const folded = await height();

    await page.goto(`${baseUrl}/reservation/`);
    await page.waitFor(() => document.querySelector('.js-fit-vh')?.style.maxHeight);
    assert.ok(Math.abs(await height() - folded) <= 1, `${folded}px after folding, ${await height()}px after loading`);
});

uiTest('folded on a phone, its title has the width to itself', page, async (page) => {
    await page.setViewport({ width: 360, height: 760, touch: true });
    try {
        await page.goto(`${baseUrl}/reservation/`);
        await page.waitFor(`${checklist}:not([open])`);

        const { title, hero } = await page.evaluate(() => ({
            title: document.querySelector('.setup-hero-text').getBoundingClientRect().width,
            hero: document.querySelector('.setup-hero').getBoundingClientRect().width,
        }));
        assert.ok(title > hero * 0.55, `the title has ${title}px of ${hero}px`);
    } finally {
        await page.setViewport({ width: 1280, height: 900 });
    }
});
