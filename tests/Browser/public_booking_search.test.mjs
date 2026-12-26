// Online booking in search mode: the guest states period and party and chooses among the rooms.
import assert from 'node:assert/strict';
import { uiTest } from './support/app.mjs';
import {
    changedHint, clickStaying, dateIn, fillBooker, hasClass, isDisabled, onlineBooking, quotedTotal, submitStep, valueOf,
} from './support/public_booking.mjs';

const booking = onlineBooking({ width: 900, height: 1000 });
const offer = '[data-fhb-offer]';
const details = '[data-fhb-details]';
const next = 'button[value="availability"]';
const quantity = (persons) => `[name^="occ_"][name$="_p${persons}"]`;

async function search(page, { from, to, adults = 1, rooms = 1 }) {
    await page.fill('#dateFrom', dateIn(from));
    await page.fill('#dateTo', dateIn(to));
    await page.fill('#adults', String(adults));
    await page.fill('#roomsCount', String(rooms));
    await submitStep(page, 'availability');
    await page.waitFor(offer);
}

/** Plus or minus beside the quantity of rooms for that many persons */
async function step(page, persons, delta) {
    const id = await page.attribute(quantity(persons), 'id');
    await page.click(`[data-fhb-step-btn="${id}"][data-fhb-step-delta="${delta}"]`);
}

uiTest('the search keeps period and party in order while they are entered', booking.page, async (page) => {
    await booking.open();
    await page.fill('#dateFrom', dateIn(35));
    assert.equal(await page.attribute('#dateTo', 'min'), dateIn(36));
    await page.fill('#dateTo', dateIn(39));
    await page.fill('#dateFrom', dateIn(40));
    assert.equal(await valueOf(page, '#dateTo'), '', 'a departure before the arrival is dropped');

    const minus = '[data-fhb-step-btn="adults"][data-fhb-step-delta="-1"]';
    assert.equal(await isDisabled(page, minus), true, 'one adult has to come along');
    await page.click('[data-fhb-step-btn="adults"][data-fhb-step-delta="1"]');
    assert.equal(await valueOf(page, '#adults'), '2');
    assert.equal(await isDisabled(page, minus), false);

    // Each child brings a field for its age, and only children with a bed count as occupancy.
    await page.click('.fhb-children-toggle');
    await page.waitFor('#publicChildren.show');
    const addChild = '[data-fhb-step-btn="children"][data-fhb-step-delta="1"]';
    await page.click(addChild);
    await page.click(addChild);
    assert.equal(await page.count('[name="childAges[]"]'), 2);
    await page.evaluate(() => {
        [8, 2].forEach((age, i) => {
            const field = document.querySelectorAll('select[name="childAges[]"]')[i];
            field.value = String(age);
            field.dispatchEvent(new Event('change', { bubbles: true }));
        });
    });
    assert.equal(await valueOf(page, '[name="persons"]'), '3');
    assert.match(await page.text('[data-pgc-target="summary"]'), /2 × Erwachsene, 1 × Kind 6–17, 1 × Kleinkind/);
    await page.click('[data-fhb-step-btn="children"][data-fhb-step-delta="-1"]');
    assert.equal(await page.count('[name="childAges[]"]'), 1);
    assert.equal(await valueOf(page, '[name="persons"]'), '3');
});

uiTest('the rooms chosen have to add up before the guest can go on', booking.page, async (page) => {
    const goOn = '[data-fhb-selection-submit]';
    const status = '[data-fhb-selection-status]';
    await booking.open();
    await search(page, { from: 35, to: 39, adults: 3, rooms: 2 });

    // Only one combination fits three guests in two rooms, so it is filled in.
    assert.equal(await valueOf(page, quantity(1)), '1');
    assert.equal(await valueOf(page, quantity(2)), '1');
    assert.equal(await page.text(status), '');

    await step(page, 1, -1);
    assert.match(await page.text(status), /übrigen Zimmer/);
    await clickStaying(page, goOn);
    assert.ok(await hasClass(page, status, 'is-attention'));
    await step(page, 2, -1);
    await clickStaying(page, goOn);
    assert.match(await page.text(status), /ein Zimmer aus/);

    await step(page, 1, 1);
    await step(page, 2, 1);
    assert.equal(await page.text(status), '');
    assert.equal(await isDisabled(page, `[data-fhb-step-btn="${await page.attribute(quantity(2), 'id')}"][data-fhb-step-delta="1"]`), true,
        'no more rooms than are free');
    await submitStep(page, 'preview');
    await page.waitFor(details);
    assert.match(await page.text('.fhb-summary-selection'), /1× Doppelzimmer \(2 Gäste\)/);
    assert.match(await page.text('.fhb-summary-selection'), /1× Einzelzimmer \(1 Gast\)/);
});

for (const [index, theme] of ['modern', 'classic'].entries()) {
    const from = 45 + index * 10;

    uiTest(`the rooms chosen in ${theme} are booked for the period searched`, booking.page, async (page) => {
        await booking.open({ theme });
        const before = booking.bookings().length;
        await search(page, { from, to: from + 2, adults: 3, rooms: 2 });
        await page.fill(quantity(1), '1');
        await page.fill(quantity(2), '1');
        await submitStep(page, 'preview');
        await page.waitFor(details);

        // Required guest details still missing: the browser keeps the form here.
        await clickStaying(page, 'button[value="submit"]');
        await fillBooker(page);
        await submitStep(page, 'submit');
        await page.waitFor('.alert-success');

        const made = booking.bookings().slice(before);
        assert.deepEqual(made.map(({ roomId, persons }) => [roomId, persons]).sort(), [
            [booking.rooms(1)[0], 1], [booking.rooms(2)[0], 2],
        ].sort());
        for (const stay of made) {
            assert.equal(stay.from, dateIn(from));
            assert.equal(stay.to, dateIn(from + 2));
            assert.equal(stay.booker, 'Maxi Muster');
        }

        // Both rooms are taken now, so the same search has nothing left to offer.
        await booking.open({ theme });
        await page.fill('#dateFrom', dateIn(from));
        await page.fill('#dateTo', dateIn(from + 2));
        await submitStep(page, 'availability');
        assert.equal(await page.count(offer), 0);
        await page.waitFor('.alert-info');
    });

    uiTest(`changing the search in ${theme} puts away the offer it no longer matches`, booking.page, async (page) => {
        await booking.open({ theme });
        await search(page, { from: 35, to: 39, adults: 2 });
        await page.fill(quantity(2), '1');
        await submitStep(page, 'preview');
        await page.waitFor(details);
        const total = await quotedTotal(page);
        await page.fill('#lastname', 'Muster');

        // Taken back, the change leaves everything as it was.
        await page.fill('#dateTo', dateIn(40));
        await page.waitForHidden(offer);
        assert.match(await changedHint(page, 'search'), /Suche geändert/);
        assert.ok(await hasClass(page, next, 'btn-primary'));
        await page.fill('#dateTo', dateIn(39));
        await page.waitFor(details);
        assert.equal(await changedHint(page, 'search'), '');
        assert.equal(await hasClass(page, next, 'btn-primary'), false);
        assert.equal(await valueOf(page, '#lastname'), 'Muster');

        await page.fill('#dateTo', dateIn(40));
        await submitStep(page, 'availability');
        await page.waitFor(offer);
        assert.equal(await page.count(details), 0);
        await page.fill(quantity(2), '1');
        await submitStep(page, 'preview');
        await page.waitFor(details);
        assert.equal(await valueOf(page, '#lastname'), 'Muster');
        assert.ok(await quotedTotal(page) > total);
    });
}
