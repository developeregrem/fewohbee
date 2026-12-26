import assert from 'node:assert/strict';
import { uiTest } from './support/app.mjs';
import { dateIn, day, monthIn, onlineBooking, quotedTotal, showMonth, submitStep } from './support/public_booking.mjs';

const booking = onlineBooking({ width: 360, height: 800, touch: true });
const details = '[data-fhb-price-details]';

async function checkMandatoryRoomPrices(page) {
    await page.fill('#dateFrom', dateIn(35));
    await page.fill('#dateTo', dateIn(39));
    await page.fill('#adults', '3');
    await page.fill('#roomsCount', '2');
    await submitStep(page, 'availability');
    await page.waitFor(`${details} summary`);
    assert.equal(await page.count(details), 2);

    const summaries = await page.evaluate((selector) => [...document.querySelectorAll(selector)].map((el) => ({
        height: el.getBoundingClientRect().height,
        width: el.getBoundingClientRect().width,
    })), `${details} summary`);
    assert.ok(summaries.every(({ height, width }) => height >= 44 && width > 200));

    const single = '[data-fhb-price-details="1"]';
    const double = '[data-fhb-price-details="2"]';
    // The summary names what the price includes.
    assert.match(await page.text(`${single} summary`), /Inkl\. Endreinigung, Servicepauschale, Heizung/);
    await page.tap(`${single} summary`);
    const singleDetails = await page.text(`${single}[open]`);
    assert.match(singleDetails, /Heizung/);
    assert.match(singleDetails, /Endreinigung\s+Einmal pro Zimmer\s+40,00/);
    assert.match(singleDetails, /Servicepauschale\s+4 Nächte × 2,00\s*€\s+8,00/);
    assert.doesNotMatch(singleDetails, /Frühstück|Wäschepaket/);
    await page.tap(`${double} summary`);
    const doubleDetails = await page.text(`${double}[open]`);
    assert.match(doubleDetails, /2 Personen × 4 Nächte/);
    assert.match(doubleDetails, /Endreinigung\s+Einmal pro Zimmer\s+40,00/);
    assert.match(doubleDetails, /Wäschepaket/);
    assert.match(doubleDetails, /Servicepauschale/);
    assert.doesNotMatch(doubleDetails, /Heizung/);
    assert.match(await page.text('form'), /Parkplatz/);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth));

    // The sample room rates are 30/50 € per night, plus the test fixture's compulsory extras.
    const roomPrices = await page.evaluate(() => [...document.querySelectorAll('[data-fhb-room-price]')]
        .map((el) => Number(el.textContent.replace(/\D/g, ''))));
    assert.deepEqual(roomPrices, [18000, 32400]);
    assert.deepEqual(await page.evaluate(() => [...document.querySelectorAll('input[name^="occ_"]')]
        .map((el) => el.value)), ['1', '1']);

    await submitStep(page, 'preview');
    assert.match(await page.text('form'), /Endreinigung × 2\s+80,00/);
    assert.match(await page.text('form'), /Servicepauschale × 2\s+16,00/);
    // The two room cards add up to what is booked.
    assert.equal(await quotedTotal(page), 50400);
}

for (const theme of ['modern', 'classic']) {
    uiTest(`phone booking charges flat cleaning once for each room in ${theme}`, booking.page, async (page) => {
        await booking.open({ theme });
        await checkMandatoryRoomPrices(page);
    });
}

uiTest('a calendar booking shows the mandatory price for the selected room', booking.page, async (page) => {
    await booking.open({ mode: 'calendar' });
    await page.tap('[data-fhb-room][data-fhb-capacity="2"]');
    await page.fill('#adults', '2');
    const month = monthIn(65);
    await showMonth(page, month);
    await page.tap(day(month, 4, ':enabled'));
    await page.tap(day(month, 8, ':enabled'));
    await submitStep(page, 'availability');
    await page.waitFor(`${details} summary`);

    assert.equal(await page.count(details), 1);
    assert.match(await page.text('[data-fhb-room-price]'), /324,00/);
    await page.tap(`${details} summary`);
    assert.match(await page.text(`${details}[open]`), /2 Personen × 4 Nächte/);
    assert.match(await page.text(`${details}[open]`), /Endreinigung\s+Einmal pro Zimmer\s+40,00/);
    assert.match(await page.text(`${details}[open]`), /Servicepauschale/);
});
