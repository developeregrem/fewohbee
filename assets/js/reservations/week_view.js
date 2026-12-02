/**
 * The plan's week view: the table Monday based, with a single header row and the rooms sharing
 * the screen height. It comes in two forms:
 *
 * - On touch screens (no fine pointer) it shows one week (body.reservations-week-focus).
 * - With a mouse it shows as many whole weeks as fit the width (body.reservations-week-fit).
 *
 * Each device remembers whether the week view was open and opens it again on the next visit.
 *
 * Both open only from the week icon next to the table and annual view icons and hide navbar and
 * filter row. With a mouse the edge arrows and the arrow keys page by the weeks shown, the close
 * button and Escape end it; on touch screens a sideways swipe pages and swiping up ends it.
 * A sideways swipe also pages the normal view on touch screens.
 *
 * Either way the normal view keeps its own start date and day count. The table is reloaded
 * through a change event on the start date, which the plan's filter listens to.
 */
import { horizontalSwipeDirection, onSwipe } from '../swipe.js';

/** The server shows at most 180 days */
const MAX_WEEKS = 25;

/** What the browser remembers (sessionStorage for OPEN_WEEK, localStorage for the others) */
const SWIPE_VIEW = 'reservations-swipe-view';
const INTERVAL_BEFORE_WEEK = 'reservations-interval-before-week';
const WEEK_FIT = 'reservations-week-fit';
const INTERVAL_BEFORE_FIT = 'reservations-interval-before-fit';
const WEEK_FIT_WEEKS = 'reservations-week-fit-weeks';
const OPEN_WEEK = 'reservations-open-week';

// ----- dates -----
// Local dates built from year, month and day: new Date('YYYY-MM-DD') is UTC midnight, which west
// of UTC falls on the previous local day.

/** The local date as 2026-12-02 */
export function formatDate(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

/** The local date of 2026-12-02, or null for anything else */
export function parseDate(iso) {
    const [year, month, day] = String(iso ?? '').split('-').map(Number);
    const date = new Date(year, month - 1, day);
    return Number.isNaN(date.getTime()) ? null : date;
}

/** The day `days` days after `iso`, before it for a negative count; null if `iso` is no date */
export function addDays(iso, days) {
    const date = parseDate(iso);
    if (!date) {
        return null;
    }
    date.setDate(date.getDate() + days);
    return formatDate(date);
}

/** The Monday of the week of `iso`; null if `iso` is no date */
export function mondayOf(iso) {
    const date = parseDate(iso);
    return date ? addDays(iso, -((date.getDay() + 6) % 7)) : null;
}

/** The ISO calendar week of a local date: the week of its Thursday */
export function isoWeek(date) {
    const thursday = new Date(date.getFullYear(), date.getMonth(), date.getDate() + 3 - ((date.getDay() + 6) % 7));
    const firstThursday = new Date(thursday.getFullYear(), 0, 4);
    return 1 + Math.round(((thursday - firstThursday) / 86400000 - 3 + ((firstThursday.getDay() + 6) % 7)) / 7);
}

/** The whole weeks of days `dayWidth` wide that fit `width`: at least one, at most what the server shows */
export function fittingWeekCount(width, dayWidth) {
    return Math.min(Math.max(Math.floor(width / (7 * dayWidth)), 1), MAX_WEEKS);
}

/**
 * The days one page moves the plan. The day count field holds the days after the first one (the
 * server counts inclusively): the week view moves by all weeks shown, the normal view by that count.
 */
export function pageDays(interval, weekLayout) {
    const value = parseInt(interval, 10);
    if (Number.isNaN(value)) {
        return weekLayout ? 7 : 1;
    }
    return weekLayout ? value + 1 : Math.max(value, 1);
}

// ----- state on the page -----

/** A mouse: the week view fits several weeks and is remembered. */
export function isDesktopWeekMode() {
    return window.matchMedia('(hover: hover) and (pointer: fine)').matches;
}

/** Either form of the week view is showing. */
export function isWeekLayout() {
    return document.body.classList.contains('reservations-week-layout');
}

/** Touch: the one-week view is open. */
export function isSwipeViewOpen() {
    return document.body.classList.contains('reservations-week-focus');
}

/** Desktop: the fitted weeks are showing. */
export function isWeekFitOn() {
    return document.body.classList.contains('reservations-week-fit');
}

/**
 * Hides the table while the view switches, so the old table does not flash up in the new layout
 * before the new one has loaded; the table request's onComplete shows it again.
 */
function startTableSwitch() {
    document.body.classList.add('reservations-table-switching');
}

/** Annual view: the table icon leads to the normal table, not to a remembered week view. */
export function forgetWeekView() {
    try {
        localStorage.removeItem(WEEK_FIT);
        localStorage.removeItem(SWIPE_VIEW);
    } catch (e) {
        // Without storage there is no remembered week view either
    }
}

/** Annual view: the week icon leads to the table view, which then opens the week view. */
export function openWeekViewOnArrival() {
    try {
        sessionStorage.setItem(OPEN_WEEK, 'true');
    } catch (e) {
        // Without storage the link still opens the table view
    }
}

/**
 * @typedef {object} WeekViewHost the plan's controller
 * @property {?HTMLFormElement} tableFilter the filter with the start date and the day count
 * @property {?HTMLElement} tableContainer holds the table, whose content every load replaces
 * @property {function(): void} handleResize fits the table into the space left for it
 * @property {function(): void} initStickyTables sets the offsets of the sticky header rows
 * @property {function(): void} hideTapPopover closes the popover a first tap on a reservation opened
 * @property {function(string): void} shiftStartDate pages the plan 'forward' or 'backward'
 */

export class WeekView {
    /** @param {WeekViewHost} host */
    constructor(host) {
        this.host = host;
        /** The page has a table with a start date and a day count to switch */
        this.enabled = false;
        this.listeners = null;
        this.intervalBeforeWeek = null;
    }

    get startInput() {
        return document.getElementById('start');
    }

    get intervalInput() {
        return this.host.tableFilter?.querySelector('input[name="interval"]') ?? null;
    }

    /** Loads the table for the start date and day count in the filter */
    reload() {
        this.startInput.dispatchEvent(new Event('change', { bubbles: true }));
    }

    /**
     * Runs before the first table load. Brings back the normal view's day count if the page was
     * left from the touch week view, and switches the remembered desktop week view on again.
     */
    restoreState() {
        const intervalInput = this.intervalInput;
        if (!intervalInput) {
            return;
        }
        const before = localStorage.getItem(INTERVAL_BEFORE_WEEK);
        if (before) {
            intervalInput.value = before;
            localStorage.removeItem(INTERVAL_BEFORE_WEEK);
        }
        const beforeFit = localStorage.getItem(INTERVAL_BEFORE_FIT);
        if (beforeFit && localStorage.getItem(WEEK_FIT) !== 'true') {
            // Week view left from the annual view (forgetWeekView)
            intervalInput.value = beforeFit;
            localStorage.removeItem(INTERVAL_BEFORE_FIT);
        }
        if (isDesktopWeekMode() && localStorage.getItem(WEEK_FIT) === 'true') {
            this.applyWeekFitClasses(true);
            // Last fitted span; the first table load corrects it if the window changed
            const weeks = parseInt(localStorage.getItem(WEEK_FIT_WEEKS) || '1', 10) || 1;
            this.snapToWeek(weeks);
        }
    }

    /** Sets up the week button, the keys and gestures, and opens a week view handed over or remembered. */
    attach() {
        const { tableFilter, tableContainer } = this.host;
        if (!this.startInput || !this.intervalInput || !tableContainer) {
            return;
        }
        this.enabled = true;
        this.listeners = new AbortController();
        const { signal } = this.listeners;

        tableFilter.querySelector('[data-reservations-week-toggle]')?.addEventListener('click', (event) => {
            event.preventDefault();
            if (isDesktopWeekMode()) {
                this.setWeekFit(!isWeekFitOn());
            } else {
                this.openSwipeView();
            }
        }, { signal });
        // The table icon means the normal table: it switches the week view off
        tableFilter.querySelector('[data-reservations-table-view-link]')?.addEventListener('click', (event) => {
            if (isWeekFitOn()) {
                event.preventDefault();
                this.setWeekFit(false);
            }
        }, { signal });
        this.updateWeekToggle();

        // Opened from the annual view (openWeekViewOnArrival)
        let openWeek = false;
        try {
            openWeek = sessionStorage.getItem(OPEN_WEEK) === 'true';
            sessionStorage.removeItem(OPEN_WEEK);
        } catch (e) {
            // No storage, nothing was handed over
        }
        // Touch: the week view was still open when the page was last left
        if (!openWeek && !isDesktopWeekMode()) {
            openWeek = localStorage.getItem(SWIPE_VIEW) === 'true';
        }
        if (openWeek) {
            if (isDesktopWeekMode()) {
                if (!isWeekFitOn()) {
                    this.setWeekFit(true);
                }
            } else {
                this.openSwipeView();
            }
        }

        // Keyboard: arrows page, Escape closes the full-screen view - not while typing or in a dialog
        document.addEventListener('keydown', (event) => {
            const typing = event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable]');
            if (!isWeekLayout() || typing || document.body.classList.contains('modal-open')) {
                return;
            }
            if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                event.preventDefault();
                this.host.shiftStartDate(event.key === 'ArrowRight' ? 'forward' : 'backward');
            } else if (event.key === 'Escape') {
                if (isWeekFitOn()) {
                    this.setWeekFit(false);
                }
                this.closeSwipeView();
            }
        }, { signal });

        if (isDesktopWeekMode()) {
            this.attachDesktopControls(signal);
        } else {
            this.attachSwipes(signal);
        }
    }

    detach() {
        this.listeners?.abort();
        this.listeners = null;
    }

    /**
     * Touch: left and right page through the days shown - in the normal view by its day count, in
     * the week view by a week - and swiping up ends the week view. Listening on the persistent
     * container keeps the gestures working across table loads, which replace its content.
     */
    attachSwipes(signal) {
        const container = this.host.tableContainer;
        onSwipe(container, signal, (dx, dy, target, edges) => {
            const direction = horizontalSwipeDirection(dx, dy);
            if (direction) {
                // A table wider than the screen scrolls sideways first; only a swipe on past its edge pages
                if (direction === 'forward' ? edges.right : edges.left) {
                    this.host.shiftStartDate(direction);
                }
            } else if (Math.abs(dy) >= 50 && Math.abs(dy) >= 1.5 * Math.abs(dx)) {
                // On the header always; elsewhere only once the rooms cannot scroll any further,
                // so a long room list can still be scrolled and swiping on past its end acts
                const up = dy < 0;
                if (!target.closest('thead') && !(up ? edges.bottom : edges.top)) {
                    return;
                }
                if (isSwipeViewOpen()) {
                    // Up leaves for the complete normal view; down steps back to where the third
                    // swipe up came from, with navbar and filter row still hidden
                    this.closeSwipeView(up);
                } else {
                    this.stepNormalViewChrome(up);
                }
            }
        }, () => {
            // Taken when the finger goes down: a swipe that scrolls to an edge must not page or close as well
            const scroller = container.querySelector('.js-fit-vh');
            if (!scroller) {
                return { left: true, right: true, top: true, bottom: true };
            }
            return {
                top: scroller.scrollTop <= 1,
                left: scroller.scrollLeft <= 1,
                right: scroller.scrollLeft + scroller.clientWidth >= scroller.scrollWidth - 1,
                bottom: scroller.scrollTop + scroller.clientHeight >= scroller.scrollHeight - 1,
            };
        });
    }

    /**
     * Touch, normal view: swiping up hides the navbar, a second swipe the filter row, so the
     * rooms get the whole screen, and a third opens the week view; swiping down brings navbar
     * and filter row back in reverse order.
     */
    stepNormalViewChrome(hide) {
        const body = document.body.classList;
        if (hide) {
            if (!body.contains('reservations-hide-nav')) {
                body.add('reservations-hide-nav');
            } else if (!body.contains('reservations-hide-filter')) {
                body.add('reservations-hide-filter');
            } else {
                this.openSwipeView();
                return;
            }
        } else if (body.contains('reservations-hide-filter')) {
            body.remove('reservations-hide-filter');
        } else {
            body.remove('reservations-hide-nav');
        }
        // The rooms take over the freed height
        this.host.handleResize();
    }

    /** Desktop: edge arrows and close button that show while the mouse moves. */
    attachDesktopControls(signal) {
        const controls = document.querySelector('[data-reservations-week-controls]');
        controls?.querySelectorAll('[data-reservations-week-page]').forEach((button) => {
            button.addEventListener('click', () => this.host.shiftStartDate(button.dataset.reservationsWeekPage), { signal });
        });
        controls?.querySelector('[data-reservations-week-close]')?.addEventListener('click', () => this.setWeekFit(false), { signal });

        let hideTimer = null;
        let lastX = null;
        let lastY = null;
        document.addEventListener('mousemove', (event) => {
            if (!isWeekFitOn()) {
                return;
            }
            // Chromium also sends mousemove without any movement whenever the page changes under
            // a resting pointer - a table load, a popover, the buttons fading in - which kept the
            // buttons from ever hiding
            if (event.screenX === lastX && event.screenY === lastY) {
                return;
            }
            lastX = event.screenX;
            lastY = event.screenY;
            document.body.classList.add('reservations-week-pointer');
            clearTimeout(hideTimer);
            // Stay visible while the pointer rests on one of the buttons
            if (!event.target.closest?.('[data-reservations-week-controls]')) {
                hideTimer = setTimeout(() => document.body.classList.remove('reservations-week-pointer'), 2000);
            }
        }, { signal });
    }

    /** Touch: opens the one-week view at the week of the start date. */
    openSwipeView() {
        if (isSwipeViewOpen()) {
            return;
        }
        this.intervalBeforeWeek = this.intervalInput.value;
        // The server keeps the last day count in the session, so leaving the page from the
        // week view would bring the normal view back with 7 days (restoreState)
        localStorage.setItem(INTERVAL_BEFORE_WEEK, this.intervalBeforeWeek);
        localStorage.setItem(SWIPE_VIEW, 'true');
        startTableSwitch();
        this.setWeekFocus(true);
        this.snapToWeek(1);
        this.reload();
    }

    /**
     * Back to the normal view at the week last shown, with its own day count; with restoreChrome
     * false, navbar and filter row stay hidden if swiping had hidden them.
     */
    closeSwipeView(restoreChrome = true) {
        if (!isSwipeViewOpen()) {
            return;
        }
        this.host.hideTapPopover();
        startTableSwitch();
        if (restoreChrome) {
            document.body.classList.remove('reservations-hide-nav', 'reservations-hide-filter');
        }
        this.setWeekFocus(false);
        localStorage.removeItem(INTERVAL_BEFORE_WEEK);
        localStorage.removeItem(SWIPE_VIEW);
        this.intervalInput.value = this.intervalBeforeWeek;
        this.reload();
    }

    setWeekFocus(enabled) {
        if (isSwipeViewOpen() === enabled) {
            return;
        }
        document.body.classList.toggle('reservations-week-focus', enabled);
        document.body.classList.toggle('reservations-week-layout', enabled || isWeekFitOn());
        // The table's height is fitted to the space below it, which just changed
        this.host.handleResize();
    }

    /** Desktop: switches the fitted multi-week view on or off and remembers it. */
    setWeekFit(enabled) {
        startTableSwitch();
        const intervalInput = this.intervalInput;
        if (enabled) {
            localStorage.setItem(INTERVAL_BEFORE_FIT, intervalInput.value);
            localStorage.setItem(WEEK_FIT, 'true');
            this.applyWeekFitClasses(true);
            this.snapToWeek(this.fittingWeeks());
        } else {
            localStorage.removeItem(WEEK_FIT);
            this.applyWeekFitClasses(false);
            document.body.classList.remove('reservations-week-pointer');
            intervalInput.value = localStorage.getItem(INTERVAL_BEFORE_FIT) || intervalInput.value;
            localStorage.removeItem(INTERVAL_BEFORE_FIT);
        }
        this.host.handleResize();
        this.reload();
    }

    applyWeekFitClasses(enabled) {
        document.body.classList.toggle('reservations-week-fit', enabled);
        document.body.classList.toggle('reservations-week-layout', enabled || isSwipeViewOpen());
        // The span follows the window width; typing a day count would be undone
        this.intervalInput.readOnly = enabled;
        this.updateWeekToggle();
    }

    /** Marks either the week or the table button of the view switch as the current view. */
    updateWeekToggle() {
        const filter = this.host.tableFilter;
        const toggle = filter?.querySelector('[data-reservations-week-toggle]');
        if (toggle) {
            const on = isWeekFitOn();
            toggle.classList.toggle('active', on);
            toggle.setAttribute('aria-pressed', on ? 'true' : 'false');
            filter.querySelector('[data-reservations-table-view-link]')?.classList.toggle('active', !on);
        }
    }

    /**
     * Desktop: how many whole weeks fit the table width with every weekday written out in full
     * above its date, measured in the header's own font.
     */
    fittingWeeks() {
        const table = document.getElementById('reservation-table');
        const scroller = table?.closest('.js-fit-vh');
        const probe = table?.querySelector('thead tr.table-days-compact th[data-day]');
        if (!scroller || !probe) {
            return 1;
        }
        const nameColumn = table.querySelector('thead tr.table-days-compact th')?.getBoundingClientRect().width
            || table.querySelector('col.reservation-name-col')?.getBoundingClientRect().width || 0;
        const style = getComputedStyle(probe);
        const context = document.createElement('canvas').getContext('2d');
        context.font = `bold ${style.fontSize} ${style.fontFamily}`;
        const labels = Array.from(table.querySelectorAll('thead tr.table-days-compact .reservations-weekday'), (span) => span.dataset.long);
        const widest = Math.max(...[...labels, '30.09.'].map((label) => context.measureText(label).width));
        // Text plus the cell's padding and a little air on both sides
        const dayWidth = widest + parseFloat(style.paddingLeft) + parseFloat(style.paddingRight) + 8;
        return fittingWeekCount(scroller.clientWidth - nameColumn, dayWidth);
    }

    /** Desktop: fits the span again after a table load or a window resize. */
    refit() {
        if (!isWeekFitOn()) {
            return;
        }
        const weeks = this.fittingWeeks();
        localStorage.setItem(WEEK_FIT_WEEKS, String(weeks));
        if (parseInt(this.intervalInput.value, 10) !== weeks * 7 - 1) {
            this.snapToWeek(weeks);
            this.reload();
        }
    }

    /** Moves the start date back to Monday and sets the span to whole weeks. */
    snapToWeek(weeks) {
        const startInput = this.startInput;
        const intervalInput = this.intervalInput;
        if (!startInput || !intervalInput) {
            return;
        }
        const monday = mondayOf(startInput.value || formatDate(new Date()));
        if (!monday) {
            return;
        }
        startInput.value = monday;
        // The server counts inclusively: 6 is Monday to Sunday
        intervalInput.value = weeks * 7 - 1;
    }

    /**
     * Adds the week view's single-row header: year and calendar week above the room names, then
     * per day the weekday written out above the date (abbreviated where the columns are too
     * narrow, see fitHeader). It is a copy of the date row, so popovers and calendar accents come
     * along; CSS shows it in place of the regular header rows only in the week view.
     */
    compactHeader() {
        const table = document.getElementById('reservation-table');
        const dayRow = table?.querySelector('thead tr.table-days');
        if (!dayRow || table.querySelector('thead tr.table-days-compact')) {
            return;
        }
        // Not .table-days: drag and drop maps days through that row's cells
        const compactRow = dayRow.cloneNode(true);
        compactRow.className = 'table-days-compact';

        // The weekday row carries the translated weekday abbreviations
        const weekdays = new Map(Array.from(
            table.querySelectorAll('#reservation-table-header-weekday th[data-day]'),
            (cell) => [cell.dataset.day, cell.textContent.trim()],
        ));
        const longWeekday = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { weekday: 'long' });
        const dayCells = compactRow.querySelectorAll('th[data-day]');
        dayCells.forEach((cell) => {
            const [, month, day] = cell.dataset.day.split('-');
            const target = cell.querySelector('a') || cell;
            target.textContent = '';
            const weekday = document.createElement('span');
            weekday.className = 'reservations-weekday';
            weekday.dataset.long = longWeekday.format(parseDate(cell.dataset.day));
            weekday.dataset.short = weekdays.get(cell.dataset.day) || '';
            weekday.textContent = weekday.dataset.long;
            target.append(weekday, `${day}.${month}.`);
        });
        if (dayCells.length > 0) {
            const first = dayCells[0].dataset.day;
            const last = dayCells[dayCells.length - 1].dataset.day;
            const firstWeek = isoWeek(parseDate(first));
            const lastWeek = isoWeek(parseDate(last));
            const week = firstWeek === lastWeek ? firstWeek : `${firstWeek}–${lastWeek}`;
            // The year above the calendar week; a span around New Year covers two
            const year = document.createElement('span');
            year.className = 'd-block';
            year.textContent = first.slice(0, 4) === last.slice(0, 4) ? first.slice(0, 4) : `${first.slice(0, 4)}–${last.slice(0, 4)}`;
            compactRow.firstElementChild.replaceChildren(year, `${table.dataset.calendarWeekLabel} ${week}`);
        }
        dayRow.after(compactRow);

        this.host.initStickyTables();
    }

    /**
     * Writes the weekdays out in full where the columns allow it and falls back to the
     * abbreviations for the whole row where they do not (a phone).
     */
    fitHeader() {
        const row = document.querySelector('#reservation-table thead tr.table-days-compact');
        if (!row || !isWeekLayout()) {
            return;
        }
        const labels = row.querySelectorAll('.reservations-weekday');
        labels.forEach((span) => { span.textContent = span.dataset.long; });
        const tooNarrow = Array.from(row.querySelectorAll('th[data-day]')).some((cell) => cell.scrollWidth > cell.clientWidth);
        if (tooNarrow) {
            labels.forEach((span) => { span.textContent = span.dataset.short; });
        }
    }
}
