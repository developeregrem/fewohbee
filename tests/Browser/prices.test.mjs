// The price dialog: a room price needs its number of persons only where the amount depends on the
// party (per person, per room with a surcharge). A flat price or one per room without surcharge
// may leave it empty and then serves every party (prices_controller.js, price_occupancy_controller.js).
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { controllersLoaded, deleteListEntry, openAddDialog, signedInPage, uiTest } from './support/app.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1280, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const dialog = '#modal-content-ajax';
const persons = `${dialog} [name="number-of-persons-new"]`;

/** How the form presents the number of persons right now; the texts compared with their markup */
const personsField = (page) => page.evaluate(() => {
    const field = document.querySelector('#modal-content-ajax [name="number-of-persons-new"]');
    const scope = document.getElementById('number-of-persons-scope-new');
    const help = document.getElementById('number-of-persons-help-new');
    const label = document.querySelector('#modal-content-ajax [data-price-occupancy-target="personsRequired"]');
    const helpIs = Object.entries(help.dataset).find(([, text]) => text === help.textContent)?.[0] ?? null;

    return {
        required: field.required,
        valid: field.checkValidity(),
        placeholderAny: field.placeholder !== '' && field.placeholder === field.dataset.placeholderAny,
        star: label.classList.contains('required'),
        scope: scope.classList.contains('d-none') ? null : (scope.textContent === scope.dataset.upTo ? 'upTo' : 'exact'),
        help: helpIs,
    };
});

/**
 * Selects options of a multiple select in the dialog and reports the change: every option, or
 * only the first one that is no event space.
 */
const select = (page, selector, which) => page.evaluate((selector, which) => {
    const field = document.querySelector(selector);
    const first = [...field.options].find((option) => !option.dataset.eventSpace);
    [...field.options].forEach((option) => {
        option.selected = 'all' === which || option === first;
    });
    field.dispatchEvent(new Event('change', { bubbles: true }));
}, selector, which);

/** The number of persons the list shows for the price `name`, without the label for phones */
const listedPersons = (page, name) => page.evaluate((name) => {
    const cell = [...document.querySelectorAll('tbody tr')].find((tr) => tr.textContent.includes(name))?.querySelector('td.cell-meta');
    if (!cell) {
        return null;
    }

    return cell.textContent.replace(cell.querySelector('.cell-narrow')?.textContent ?? '', '').trim();
}, name);

uiTest('a room price leaves the number of persons open only where the amount does not depend on the party', page, async (page) => {
    await openAddDialog(page, '/settings/prices/');
    await controllersLoaded(page, 'prices', 'ajax-form', 'price-occupancy');

    // A new room price starts per room, without surcharge
    await page.fill(`${dialog} #type-new`, '2');
    await page.waitFor(() => document.getElementById('calc-per-room-new').checked, { message: 'a room price does not start per room' });
    assert.deepEqual(await personsField(page), { required: false, valid: true, placeholderAny: true, star: false, scope: null, help: 'optional' },
        'per room without surcharge the number of persons is not optional');

    await page.click('#calc-per-person-new');
    assert.deepEqual(await personsField(page), { required: true, valid: false, placeholderAny: false, star: true, scope: 'exact', help: 'exact' },
        'per person the number of persons is not required');

    await page.click('#calc-per-room-new');
    await page.fill(`${dialog} #extra-person-surcharge-new`, '10');
    assert.deepEqual(await personsField(page), { required: true, valid: false, placeholderAny: false, star: true, scope: 'upTo', help: 'upTo' },
        'with a surcharge the number of persons is not required "up to"');

    await page.fill(`${dialog} #extra-person-surcharge-new`, '');
    await page.click('#calc-flat-new');
    assert.deepEqual(await personsField(page), { required: false, valid: true, placeholderAny: true, star: false, scope: null, help: 'optional' },
        'a flat price does not leave the number of persons open');

    await page.fill(persons, '1');
    assert.equal((await personsField(page)).scope, 'exact', 'a number of persons does not say "exactly"');
    await page.fill(persons, '');
    assert.equal((await personsField(page)).scope, null, 'an empty field still says "exactly"');
});

uiTest('a flat price without a number of persons saves and the list shows it for every party', page, async (page) => {
    const name = `Browser test flat ${Date.now()}`;

    await openAddDialog(page, '/settings/prices/');
    await controllersLoaded(page, 'prices', 'ajax-form', 'price-occupancy');
    await page.fill(`${dialog} #description-new`, name);
    await page.fill(`${dialog} #price-new`, '80,00');
    await page.fill(`${dialog} [name="vat-new"]`, '7');
    await select(page, `${dialog} #origin-new`, 'all');
    await page.fill(`${dialog} #type-new`, '2');
    await page.waitFor(() => document.getElementById('calc-per-room-new').checked);
    // One accommodation category; a stay this long matches none of the other tests' prices
    await select(page, `${dialog} #category-new`, 'first accommodation');
    await page.click('#calc-flat-new');
    await page.fill(`${dialog} [name="min-stay-new"]`, '29');
    assert.equal(await page.evaluate(() => document.querySelector('#modal-content-ajax [name="number-of-persons-new"]').value), '');

    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.click(`${dialog} [type="submit"]`);
    await reloaded;
    const shown = await listedPersons(page, name);
    assert.notEqual(shown, null, 'the price was not saved');
    // "-" stands for no number of persons at all, as for an extra
    assert.ok(shown !== '' && shown !== '-', `the list shows "${shown}" instead of every party`);

    await deleteListEntry(page, { list: '/settings/prices/', text: name });
});
