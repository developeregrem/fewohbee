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
 * (data-select-to: last day, last room).
 *
 * @returns {Promise<?{rooms: string[], from: string, to: string}>}
 */
export function markFreeBlock(page, { days = 4, rooms = 1 } = {}) {
    return page.evaluate((days, rooms) => {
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
            const candidates = [...new Set([...block[0].querySelectorAll('.td-empty')].map((td) => td.dataset.day))];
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
    }, days, rooms);
}
