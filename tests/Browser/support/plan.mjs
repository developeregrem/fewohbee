// The reservation plan for the browser tests: opening it as on a first visit and finding free
// days to select.
import { baseUrl } from './app.mjs';

/**
 * The plan as on a first visit: views and settings the plan remembers in the browser are reset.
 * The period shown is remembered by the server, so a test that changes it changes it back.
 */
export async function openPlan(page) {
    await page.evaluate(() => localStorage.clear());
    await page.goto(`${baseUrl}/reservation/`);
    await page.waitFor('.table-reservation tbody tr[data-appartment] .td-empty');
}

/** The first day of the table shown, as page expression: the old table holds the new start day as its last day */
export const firstDay = `document.querySelector('.table-reservation thead th[data-day]')?.dataset.day`;

/** The days the table shows, each once */
export function shownDays(page) {
    return page.evaluate(() => [...new Set([...document.querySelectorAll('.table-reservation thead tr.table-days th[data-day]')].map((th) => th.dataset.day))]);
}

/**
 * The table of a switch between normal and week view has arrived: the old one stays hidden
 * until then, and a swipe or click on it gets lost
 */
export function tableSwitched(page) {
    return page.waitFor(() => !document.body.classList.contains('reservations-table-switching'), { message: 'the new table did not arrive' });
}

/** 2026-12-03 as the German interface prints it */
export function germanDate(isoDay) {
    const [year, month, day] = isoDay.split('-');

    return `${day}.${month}.${year}`;
}

/**
 * Finds `days` free days, the same in `rooms` neighbouring rooms, and marks the cell to start
 * a selection on (data-select-from: first day, first room) and the one to end it on
 * (data-select-to: last day, last room). With `earliest` (YYYY-MM-DD) the block starts on that
 * day or later, e.g. today for a stay that has not ended.
 *
 * @returns {Promise<?{rooms: string[], from: string, to: string}>}
 */
export function markFreeBlock(page, { days = 4, rooms = 1, earliest = null } = {}) {
    return page.evaluate((days, rooms, earliest) => {
        document.querySelectorAll('[data-select-from], [data-select-to]').forEach((cell) => {
            delete cell.dataset.selectFrom;
            delete cell.dataset.selectTo;
        });
        const addDays = (iso, count) => {
            const date = new Date(`${iso}T12:00:00Z`);
            date.setUTCDate(date.getUTCDate() + count);
            return date.toISOString().slice(0, 10);
        };
        // Free from `from` to `to` in a row: both half days of every day are empty cells, side by side
        const freeCells = (row, from, to) => {
            const cells = [...row.querySelectorAll('td')].filter((td) => td.dataset.day >= from && td.dataset.day <= to);
            const expected = (Math.round((Date.parse(to) - Date.parse(from)) / 86400000) + 1) * 2;
            const allEmpty = cells.length === expected && cells.every((td) => td.classList.contains('td-empty'));
            return allEmpty && cells.every((td, index) => index === 0 || td.previousElementSibling === cells[index - 1]) ? cells : null;
        };
        const rows = [...document.querySelectorAll('.table-reservation tbody tr[data-appartment]')];
        for (let first = 0; first + rooms <= rows.length; first++) {
            const block = rows.slice(first, first + rooms);
            const candidates = [...new Set([...block[0].querySelectorAll('.td-empty')].map((td) => td.dataset.day))]
                .filter((day) => earliest === null || day >= earliest);
            for (const from of candidates) {
                const to = addDays(from, days - 1);
                const cells = block.map((row) => freeCells(row, from, to));
                if (cells.every(Boolean)) {
                    // The second half of the first day, the first half of the last one
                    cells[0][1].dataset.selectFrom = '';
                    cells[cells.length - 1][cells[0].length - 2].dataset.selectTo = '';
                    return { rooms: block.map((row) => row.dataset.appartment), from, to };
                }
            }
        }
        return null;
    }, days, rooms, earliest);
}

/**
 * Marks the table shown; the returned function waits for the table that replaces it (a table
 * loaded again looks the same). The annual calendar is `#calendar`.
 */
export async function nextTable(page, selector = '#reservation-table') {
    await page.evaluate((sel) => { document.querySelector(sel).dataset.browserTestOld = ''; }, selector);
    return () => page.waitFor(`() => {
        const table = document.querySelector(${JSON.stringify(selector)});
        return table !== null && table.dataset.browserTestOld === undefined;
    }`, { message: 'the table was not loaded again' });
}

/** The ids of the reservations the plan shows */
export function reservationIds(page) {
    return page.evaluate(() => [...new Set([...document.querySelectorAll('.table-reservation [data-reservation-id]')].map((bar) => bar.dataset.reservationId))]);
}

/**
 * In the annual calendar, an arrival day nobody leaves on: one half is the stay, the other free.
 * The halves meet on a diagonal, so the points come from what the browser finds there. Resolves
 * with `{ date, stay, free }` (viewport points), or null.
 */
export function arrivalDayHalves(page) {
    return page.evaluate(() => {
        const cell = [...document.querySelectorAll('[data-reservations-yearly="true"] .reservation-yearly-parent')]
            .find((td) => td.querySelectorAll('.reservation-yearly').length === 1
                && td.querySelector('.reservation-yearly.month-reservation-onlystart:not(.month-reservation-blocked)')
                && td.querySelector('.dummy-day'));
        if (!cell) {
            return null;
        }
        cell.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
        const rect = cell.getBoundingClientRect();
        const found = {};
        for (let fx = 0.1; fx < 1; fx += 0.1) {
            for (let fy = 0.1; fy < 1; fy += 0.1) {
                const point = { x: rect.x + rect.width * fx, y: rect.y + rect.height * fy };
                const element = document.elementFromPoint(point.x, point.y);
                if (element?.closest('.reservation-yearly')) {
                    found.stay ??= point;
                } else if (element?.closest('.dummy-day')) {
                    found.free ??= point;
                }
            }
        }
        return found.stay && found.free ? { ...found, date: cell.dataset.day } : null;
    });
}

/**
 * A point of the page with nothing to click on, clear all around as well: a touch screen moves a
 * tap near a button onto it. A click or tap there is one "elsewhere".
 */
export async function neutralPoint(page) {
    const point = await page.evaluate(() => {
        const interactive = 'a, button, input, select, textarea, label, table, .popover, [data-action], [data-bs-toggle], [role="button"], [tabindex]';
        const free = (x, y) => {
            const element = document.elementFromPoint(x, y);
            return element !== null && !element.closest(interactive);
        };
        const margin = 24;
        for (let y = margin; y < window.innerHeight - margin; y += 20) {
            for (let x = margin; x < window.innerWidth - margin; x += 20) {
                if ([-margin, 0, margin].every((dx) => [-margin, 0, margin].every((dy) => free(x + dx, y + dy)))) {
                    return { x, y };
                }
            }
        }
        return null;
    });
    if (!point) {
        throw new Error('no spot without anything to click on');
    }
    return point;
}
