// Steps of a guest on the online booking page, shared by its tests. The page needs no sign-in;
// the fixture sets up rooms, prices and extras and removes the bookings made in the end.
import { execFileSync } from 'node:child_process';
import { after, before } from 'node:test';
import { fileURLToPath } from 'node:url';
import { baseUrl } from './app.mjs';
import { launch } from './browser.mjs';
import { runSql } from './database.mjs';

const fixture = fileURLToPath(new URL('../../Fixtures/public_booking_prices.php', import.meta.url));
const projectRoot = fileURLToPath(new URL('../../../', import.meta.url));

function runFixture(...args) {
    return execFileSync(process.env.PHP_BIN || 'php', [fixture, ...args], {
        cwd: projectRoot,
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'test' },
    });
}

/** The online booking of a test file: set up before its tests and put back after them. */
export function onlineBooking(viewport) {
    let page;
    let output;
    let snapshot;
    before(async () => {
        output = runFixture();
        snapshot = JSON.parse(output);
        page = await launch(viewport);
        // Availability is cached for a minute, but a test looks again right after booking.
        await page.send('Network.enable');
        await page.send('Network.setCacheDisabled', { cacheDisabled: true });
        // Every step scrolls to its part of the page; at once, or clicks would miss their target.
        await page.send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }] });
    });
    after(async () => {
        try {
            await page?.close();
        } finally {
            if (output) {
                runFixture(output);
            }
        }
    });

    return {
        page: () => page,
        /** Ids of the rooms with that many beds; they share category and price */
        rooms: (beds) => snapshot.roomIds[beds],
        /** Opens the booking page, embedded as on the property's website. */
        async open({ theme = 'modern', mode = 'search', rooms = [snapshot.roomIds[1][0], snapshot.roomIds[2][0]] } = {}) {
            runSql(`UPDATE online_booking_config SET theme = '${theme}', mode = '${mode}',
                selected_room_ids = '[${rooms.map(Number).join(', ')}]' WHERE id = ${Number(snapshot.configId)}`);
            await page.goto(`${baseUrl}/book?embed=1&lang=de`);
        },
        /** The bookings made since the tests of this file began, oldest first */
        bookings: () => JSON.parse(runFixture(output, 'bookings')),
    };
}

export function dateIn(days) {
    const date = new Date();
    date.setUTCDate(date.getUTCDate() + days);
    return date.toISOString().slice(0, 10);
}

/** The month a stay in `days` days falls in, for days picked in the calendar */
export function monthIn(days) {
    return dateIn(days).slice(0, 7);
}

/** Sends a step with its button and waits for the page the server answers with. */
export async function submitStep(page, intent) {
    // The server refuses a form that comes back within a second.
    await page.waitFor(() => Date.now() / 1000 - Number(document.querySelector('[name="form_started_at"]').value) >= 1.1);
    await page.evaluate(() => { window.leftByStep = true; });
    await page.click(`button[name="intent"][value="${intent}"]`);
    await page.waitFor(() => !window.leftByStep && document.readyState === 'complete',
        { message: `the step "${intent}" was not sent` });
    await scrollSettled(page);
}

/** Waits until the page has stopped scrolling by itself. */
function scrollSettled(page) {
    return page.evaluate(() => new Promise((resolve) => {
        let last = null;
        let still = 0;
        (function check() {
            still = window.scrollY === last ? still + 1 : 0;
            last = window.scrollY;
            if (still >= 5) {
                resolve();
            } else {
                requestAnimationFrame(check);
            }
        })();
    }));
}

/** Clicks a button that must not send the form. */
export async function clickStaying(page, selector) {
    await page.evaluate(() => { window.stayed = true; });
    await page.click(selector);
    await new Promise((resolve) => setTimeout(resolve, 300));
    if (!(await page.evaluate(() => window.stayed === true))) {
        throw new Error(`${selector} sent the form`);
    }
    await scrollSettled(page);
}

/** Picks a stay in the calendar: the days of a month (YYYY-MM) it arrives and departs on. */
export async function pickStay(page, month, arrival, departure) {
    await showMonth(page, month);
    await page.click(day(month, arrival, ':enabled'));
    await page.click(day(month, departure, ':enabled'));
}

/** Shows a month of the calendar and waits until its availability is there. */
export async function showMonth(page, month) {
    await page.fill('[data-fhb-calendar-jump]', month);
    await page.waitFor(`[data-fhb-day^="${month}"]:enabled`);
}

export function day(month, dayOfMonth, state = '') {
    return `[data-fhb-day="${month}-${String(dayOfMonth).padStart(2, '0')}"]${state}`;
}

export async function fillBooker(page, { firstname = 'Maxi', lastname = 'Muster', comment = '' } = {}) {
    await page.evaluate(() => {
        const salutation = document.getElementById('salutation');
        salutation.value = salutation.options[1].value;
    });
    const details = {
        firstname, lastname, comment, email: 'maxi@example.com', address: 'Musterweg 1', zip: '12345', city: 'Musterstadt',
    };
    for (const [field, value] of Object.entries(details)) {
        await page.fill(`#${field}`, value);
    }
}

export function valueOf(page, selector) {
    return page.evaluate((sel) => document.querySelector(sel).value, selector);
}

export function hasClass(page, selector, name) {
    return page.evaluate((sel, cls) => document.querySelector(sel).classList.contains(cls), selector, name);
}

export function isDisabled(page, selector) {
    return page.evaluate((sel) => document.querySelector(sel).disabled, selector);
}

/** The hint that the offer ('search') or the summary ('selection') was put away */
export function changedHint(page, scope) {
    return page.text(`[data-fhb-changed-hint="${scope}"]`);
}

/** The total in the summary the guest agrees to, in cents */
export async function quotedTotal(page) {
    return Number(await valueOf(page, '[name="quotedTotal"]'));
}
