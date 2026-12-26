// Online booking in calendar mode: the guest picks an accommodation and its free days.
import assert from 'node:assert/strict';
import { uiTest } from './support/app.mjs';
import {
    changedHint, day, fillBooker, hasClass, isDisabled, monthIn, onlineBooking, pickStay, quotedTotal, showMonth, submitStep, valueOf,
} from './support/public_booking.mjs';

const booking = onlineBooking({ width: 900, height: 1000 });
const month = monthIn(65);
const room = (beds) => `[data-fhb-room][data-fhb-capacity="${beds}"]`;
const status = '[data-fhb-calendar-status]';
const next = 'button[value="availability"]';

uiTest('days are picked, changed and let go of in the calendar', booking.page, async (page) => {
    await booking.open({ mode: 'calendar' });
    // The calendar takes over the date fields and starts with the first accommodation.
    assert.equal(await page.evaluate(() => document.getElementById('dateFrom').type), 'hidden');
    assert.equal(await page.count('[data-fhb-room][aria-pressed="true"]'), 1);
    assert.match(await page.text(status), /Anreisetag/);

    await showMonth(page, month);
    await page.click(day(month, 10));
    assert.ok(await hasClass(page, day(month, 10), 'is-start'));
    assert.match(await page.text(status), /Abreisetag/);
    assert.equal(await valueOf(page, '#dateFrom'), '', 'half a stay must not be sent');

    await page.click(day(month, 13));
    assert.ok(await hasClass(page, day(month, 11), 'is-between'));
    assert.ok(await hasClass(page, day(month, 13), 'is-end'));
    assert.match(await page.text(status), /3 Nächte/);
    assert.equal(await valueOf(page, '#dateFrom'), `${month}-10`);
    assert.equal(await valueOf(page, '#dateTo'), `${month}-13`);

    // A further day starts a new stay, a second click on it lets go again.
    await page.click(day(month, 20));
    assert.ok(await hasClass(page, day(month, 20), 'is-start'));
    assert.equal(await hasClass(page, day(month, 10), 'is-start'), false);
    assert.equal(await valueOf(page, '#dateFrom'), '');
    await page.click(day(month, 20));
    assert.match(await page.text(status), /Anreisetag/);
});

uiTest('the party has to fit the accommodation picked', booking.page, async (page) => {
    await booking.open({ mode: 'calendar' });
    await page.click(room(2));
    await page.fill('#adults', '2');
    assert.match(await page.text('[data-pgc-target="summary"]'), /2 von 2 Betten/);
    assert.equal(await isDisabled(page, next), false);

    await page.click(room(1));
    assert.equal(await page.attribute(room(1), 'aria-pressed'), 'true');
    assert.equal(await page.attribute(room(2), 'aria-pressed'), 'false');
    await page.waitFor('[data-pgc-target="capacityWarning"]');
    assert.equal(await isDisabled(page, next), true);

    await page.click('[data-fhb-step-btn="adults"][data-fhb-step-delta="-1"]');
    await page.waitForHidden('[data-pgc-target="capacityWarning"]');
    assert.equal(await isDisabled(page, next), false);
});

uiTest('the stay picked is booked, and its nights are then taken in that room only', booking.page, async (page) => {
    await booking.open({ mode: 'calendar' });
    await page.click(room(2));
    await page.fill('#adults', '2');
    await pickStay(page, month, 4, 8);
    await submitStep(page, 'availability');

    // The offer is for the room picked, and the calendar still shows the stay.
    assert.equal(await page.count('.fhb-room-card'), 1);
    assert.match(await page.text('.fhb-room-title'), /Doppelzimmer/);
    assert.equal(await page.attribute(room(2), 'aria-pressed'), 'true');
    await page.waitFor(`${day(month, 4)}.is-start`);
    await page.waitFor(`${day(month, 8)}.is-end`);

    // 4 nights at 50 €, plus the fixture's compulsory extras; parking is the guest's choice.
    await submitStep(page, 'preview');
    assert.equal(await quotedTotal(page), 32400);
    await page.click('[name^="extra_"]');
    await submitStep(page, 'preview');
    assert.equal(await quotedTotal(page), 32900);
    assert.match(await page.text('[data-fhb-details]'), /Parkplatz/);

    await fillBooker(page, { comment: 'Späte Anreise' });
    await submitStep(page, 'submit');
    await page.waitFor('#fhb-success');
    const made = booking.bookings();
    assert.equal(made.length, 1);
    assert.deepEqual({ ...made[0], extras: made[0].extras.includes('Parkplatz') }, {
        roomId: booking.rooms(2)[0], from: `${month}-04`, to: `${month}-08`, persons: 2,
        booker: 'Maxi Muster', remark: 'Späte Anreise', extras: true,
    });

    await booking.open({ mode: 'calendar' });
    await page.click(room(2));
    await showMonth(page, month);
    await page.waitFor(`${day(month, 5)}.is-busy:disabled`);
    assert.equal(await isDisabled(page, day(month, 4)), true);
    assert.equal(await isDisabled(page, day(month, 8)), false, 'the next guest can arrive on the day of departure');
    // And a stay before it can end on the day of its arrival, but not reach beyond.
    await page.click(day(month, 2));
    assert.equal(await isDisabled(page, day(month, 4)), false);
    assert.ok(await hasClass(page, day(month, 9), 'is-muted'));
    await page.click(day(month, 4));
    assert.equal(await valueOf(page, '#dateTo'), `${month}-04`);

    await page.click(room(1));
    await page.waitFor(day(month, 5, ':enabled'));
    assert.equal(await valueOf(page, '#dateTo'), '', 'the other room starts without a stay');
});

uiTest('changing the accommodation puts away the summary it no longer matches', booking.page, async (page) => {
    const offer = '[data-fhb-offer]';
    const details = '[data-fhb-details]';
    const parking = '[name^="extra_"]';
    const currentStep = '.fhb-step[aria-current="step"] .fhb-step-number';
    await booking.open({ mode: 'calendar' });
    await page.click(room(2));
    await page.fill('#adults', '2');
    await pickStay(page, month, 14, 18);
    await submitStep(page, 'availability');
    await submitStep(page, 'preview');
    const firstTotal = await quotedTotal(page);
    await page.fill('#firstname', 'Maxi');

    // An extra changes the total: only the summary goes, and is back with the change undone.
    await page.click(parking);
    await page.waitForHidden(details);
    assert.equal(await page.text(currentStep), '2');
    assert.match(await changedHint(page, 'selection'), /Weiter/);
    assert.equal(await changedHint(page, 'search'), '');
    await page.click(parking);
    await page.waitFor(details);
    assert.equal(await page.text(currentStep), '3');
    assert.equal(await changedHint(page, 'selection'), '');

    // Another accommodation: nothing of the old offer stays, least of all the booking button.
    await page.click(parking);
    await page.click(room(1));
    await page.waitForHidden(offer);
    await page.waitForHidden('button[value="submit"]');
    assert.equal(await page.text(currentStep), '1');
    assert.match(await changedHint(page, 'search'), /Preise anzeigen/);
    assert.ok(await hasClass(page, next, 'btn-primary'));
    assert.equal(await valueOf(page, '#dateFrom'), '');

    // The guest details, hidden and still incomplete, do not hold up the way on.
    await page.fill('#adults', '1');
    await pickStay(page, month, 21, 23);
    await submitStep(page, 'availability');
    await page.waitFor(offer);
    assert.match(await page.text('.fhb-room-title'), /Einzelzimmer/);
    assert.equal(await page.count(details), 0);
    assert.equal(await page.evaluate((selector) => document.querySelector(selector).checked, parking), true);
    await submitStep(page, 'preview');
    await page.waitFor(details);
    assert.equal(await valueOf(page, '#firstname'), 'Maxi');
    assert.notEqual(await quotedTotal(page), firstTotal);
    assert.match(await page.text('.fhb-summary-facts'), /21\.\s?0?\d+\.(20)?\d\d/);
});

uiTest('a stay that costs the same as the one in the summary is not booked in its place', booking.page, async (page) => {
    // Two rooms of one category: the summary names them alike and the total does not differ.
    const [first, second] = booking.rooms(2).slice(1, 3);
    await booking.open({ mode: 'calendar', rooms: [first, second] });
    const before = booking.bookings().length;
    await page.fill('#adults', '2');
    await pickStay(page, month, 4, 8);
    await submitStep(page, 'availability');
    await submitStep(page, 'preview');
    const total = await quotedTotal(page);
    await fillBooker(page);

    // Past the script that puts the summary away, as an older or broken browser would.
    await page.evaluate(() => {
        const input = document.querySelector('[data-fhb-room-input]');
        input.value = [...document.querySelectorAll('[data-fhb-room]')].map((el) => el.dataset.fhbRoom).find((uuid) => uuid !== input.value);
    });
    await submitStep(page, 'submit');
    await page.waitFor('#fhb-form-error');
    assert.match(await page.text('#fhb-form-error'), /passte nicht mehr/);
    assert.equal(booking.bookings().length, before);

    // The page now shows the summary of the other room, which the guest can agree to.
    assert.equal(await quotedTotal(page), total);
    await submitStep(page, 'submit');
    await page.waitFor('#fhb-success');
    assert.equal(booking.bookings().length, before + 1);
});
