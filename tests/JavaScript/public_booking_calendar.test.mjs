// The guest sits in Berlin for every test; each test picks the server's zone.
process.env.TZ = 'Europe/Berlin';

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../public/resources/js/public-booking-calendar.js', import.meta.url), 'utf8');
const MINUTE = 60000;

/** Just enough DOM for the calendar: a tree of elements found by id, class or data attribute. */
class FakeElement {
    constructor(tagName, { id = '', className = '', data = {} } = {}) {
        this.tagName = tagName.toUpperCase();
        this.id = id;
        this.className = className;
        this.dataset = { ...data };
        this.children = [];
        this.parentNode = null;
        this.attributes = {};
        this.listeners = {};
        this.disabled = false;
        this.hidden = false;
        this.type = '';
        this.text = '';
        this.dirtyValue = null;
        this.plainValue = '';
    }

    /**
     * Inputs behave like the browser's: a hidden one's value is its value attribute,
     * any other keeps what was typed or set apart from it. Switching a field to
     * hidden therefore brings back the server-rendered value.
     */
    get value() {
        if (this.tagName !== 'INPUT') {
            return this.plainValue;
        }
        const attribute = this.getAttribute('value') ?? '';
        return this.type === 'hidden' || this.dirtyValue === null ? attribute : this.dirtyValue;
    }

    set value(value) {
        if (this.tagName !== 'INPUT') {
            this.plainValue = String(value);
        } else if (this.type === 'hidden') {
            this.setAttribute('value', value);
        } else {
            this.dirtyValue = String(value);
        }
    }

    get classList() {
        const classes = () => this.className.split(/\s+/).filter(Boolean);
        const write = (list) => { this.className = list.join(' '); };
        return {
            contains: (name) => classes().includes(name),
            add: (...names) => write([...new Set([...classes(), ...names])]),
            remove: (...names) => write(classes().filter((name) => !names.includes(name))),
            toggle: (name, force) => {
                const on = force === undefined ? !classes().includes(name) : Boolean(force);
                write(on ? [...new Set([...classes(), name])] : classes().filter((c) => c !== name));
                return on;
            },
        };
    }

    get options() {
        return this.children.filter((child) => child.tagName === 'OPTION');
    }

    get textContent() {
        return this.text + this.children.map((child) => child.textContent).join('');
    }

    set textContent(value) {
        this.children = [];
        this.text = String(value);
    }

    appendChild(child) {
        child.parentNode = this;
        this.children.push(child);
        return child;
    }

    remove() {
        if (this.parentNode) {
            this.parentNode.children = this.parentNode.children.filter((child) => child !== this);
            this.parentNode = null;
        }
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
    }

    getAttribute(name) {
        return name in this.attributes ? this.attributes[name] : null;
    }

    removeAttribute(name) {
        delete this.attributes[name];
    }

    getBoundingClientRect() {
        return { width: 800, top: 0 };
    }

    addEventListener(type, listener) {
        (this.listeners[type] ||= []).push(listener);
    }

    dispatchEvent(event) {
        for (let node = this; node; node = event.bubbles ? node.parentNode : null) {
            (node.listeners[event.type] || []).forEach((listener) => listener(event));
        }
        return true;
    }

    matches(selector) {
        if (selector.startsWith('#')) {
            return this.id === selector.slice(1);
        }
        if (selector.startsWith('.')) {
            return this.classList.contains(selector.slice(1));
        }
        const attribute = /^\[data-([a-z-]+)\]$/.exec(selector);
        if (attribute) {
            const key = attribute[1].replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());
            return key in this.dataset;
        }
        throw new Error(`Unsupported selector ${selector}`);
    }

    closest(selector) {
        for (let node = this; node; node = node.parentNode) {
            if (node.matches(selector)) {
                return node;
            }
        }
        return null;
    }

    querySelectorAll(selector) {
        const found = [];
        const walk = (node) => node.children.forEach((child) => {
            if (child.matches(selector)) {
                found.push(child);
            }
            walk(child);
        });
        walk(this);
        return found;
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] || null;
    }
}

function element(tagName, options, children = []) {
    const node = new FakeElement(tagName, options);
    children.forEach((child) => node.appendChild(child));
    return node;
}

/**
 * Nights the fake endpoint reports for whole months, all free unless listed as busy,
 * with the booking rules `rules(day)` returns for every night and the departure day after.
 */
function calendarResponse(url, busy, rules) {
    const params = new URL(url, 'https://booking.example.test').searchParams;
    const [year, month] = params.get('from').split('-').map(Number);
    const months = Number(params.get('months'));
    const key = (date) => date.toISOString().slice(0, 10);
    const start = new Date(Date.UTC(year, month - 1, 1));
    const end = new Date(Date.UTC(year, month - 1 + months, 1));
    const nights = {};
    for (const night = new Date(start); night < end; night.setUTCDate(night.getUTCDate() + 1)) {
        nights[key(night)] = busy.includes(key(night)) ? 0 : 1;
    }

    const restrictions = {};
    for (const day = new Date(start); day <= end; day.setUTCDate(day.getUTCDate() + 1)) {
        const values = rules(key(day), day.getUTCDay());
        if (values) {
            restrictions[key(day)] = values;
        }
    }

    return { from: key(start), toExclusive: key(end), hasMore: true, nights, restrictions };
}

/**
 * Boot the calendar on a booking page rendered at `serverNow` in `timeZone`, while
 * the guest's clock reads `guestNow`.
 */
async function bookingPage({ serverNow, timeZone, guestNow, room = '', dateFrom = '', dateTo = '', busy = [], rules = () => null }) {
    let now = Date.parse(guestNow);
    class GuestDate extends Date {
        constructor(...args) {
            super(...(args.length > 0 ? args : [now]));
        }

        static now() {
            return now;
        }
    }

    const data = {
        fhbCalendar: '/book/calendar-data',
        fhbCalendarLabels: JSON.stringify({
            pickArrival: 'pick arrival',
            pickDeparture: 'pick departure',
            pickDepartureMin: 'pick departure, at least %count% nights',
            noArrival: 'no arrival',
            noDeparture: 'no departure',
            minNights: 'at least %count% nights',
        }),
        fhbCalendarLocale: 'de',
        fhbCalendarMonths: '12',
    };
    if (serverNow !== undefined) {
        data.fhbCalendarNow = serverNow;
    }
    if (timeZone !== undefined) {
        data.fhbCalendarTimezone = timeZone;
    }

    const fromInput = element('input', { id: 'dateFrom' });
    const toInput = element('input', { id: 'dateTo' });
    fromInput.type = toInput.type = 'date';
    // As rendered by the server, like the fields after a round trip.
    fromInput.setAttribute('value', dateFrom);
    toInput.setAttribute('value', dateTo);
    const changes = [];
    [fromInput, toInput].forEach((input) => input.addEventListener('change', () => changes.push(input.id)));

    const grid = element('div', { data: { fhbCalendarGrid: '' } });
    const prev = element('button', { data: { fhbCalendarPrev: '' } });
    const status = element('span', { data: { fhbCalendarStatus: '' } });
    const rooms = ['room-1', 'room-2'].map((id) => element('button', { data: { fhbRoom: id, fhbCapacity: '2' } }));
    const root = element('div', { data }, [
        ...rooms,
        prev,
        element('select', { data: { fhbCalendarJump: '' } }),
        element('button', { data: { fhbCalendarNext: '' } }),
        grid,
        status,
    ]);
    const roomInput = element('input', { data: { fhbRoomInput: '' } });
    roomInput.type = 'hidden';
    roomInput.setAttribute('value', room);
    const body = element('body', {}, [
        element('div', { className: 'fhb-booking-root' }, [roomInput, root, fromInput, toInput]),
    ]);

    runInNewContext(script, {
        Date: GuestDate,
        Event,
        CustomEvent,
        fetch: (url) => Promise.resolve({ ok: true, json: () => Promise.resolve(calendarResponse(url, busy, rules)) }),
        document: {
            readyState: 'complete',
            createElement: (tagName) => new FakeElement(tagName),
            getElementById: (id) => body.querySelector(`#${id}`),
            querySelector: (selector) => body.querySelector(selector),
            querySelectorAll: (selector) => body.querySelectorAll(selector),
            addEventListener() {},
            dispatchEvent() {},
        },
    });

    const settle = async () => {
        for (let i = 0; i < 10; i++) {
            await new Promise((resolve) => setImmediate(resolve));
        }
    };
    await settle();

    const day = (key) => {
        const cell = grid.querySelectorAll('[data-fhb-day]').find((candidate) => candidate.dataset.fhbDay === key);
        assert.ok(cell, `${key} is not on screen`);
        return cell;
    };

    return {
        fromInput,
        toInput,
        roomInput,
        changes,
        day,
        status: () => status.textContent,
        pick(key) {
            grid.dispatchEvent({ type: 'click', target: day(key), preventDefault() {} });
        },
        async switchRoom(id) {
            const button = rooms.find((candidate) => candidate.dataset.fhbRoom === id);
            button.dispatchEvent({ type: 'click', target: button, preventDefault() {} });
            await settle();
        },
        /** Let time pass on the guest's clock, then have the calendar redraw. */
        async wait(ms) {
            now += ms;
            prev.dispatchEvent({ type: 'click', target: prev, preventDefault() {} });
            await settle();
        },
    };
}

function assertBookable(page, key) {
    const cell = page.day(key);
    assert.equal(cell.disabled, false, `${key} should be bookable`);
    assert.equal(cell.classList.contains('is-outside'), false, `${key} should not be greyed out`);
}

function assertPast(page, key) {
    const cell = page.day(key);
    assert.equal(cell.disabled, true, `${key} should not be bookable`);
    assert.equal(cell.classList.contains('is-outside'), true, `${key} should be greyed out`);
}

test('a guest whose day has already ended can still arrive on the server\'s today', async () => {
    // 22:00 in New York is already 04:00 the next day in Berlin, across a month boundary.
    const page = await bookingPage({
        serverNow: '2026-11-30T22:00:00-05:00',
        timeZone: 'America/New_York',
        guestNow: '2026-12-01T03:00:00Z',
    });

    assertPast(page, '2026-11-29');
    assertBookable(page, '2026-11-30');
    assert.equal(page.day('2026-11-30').getAttribute('aria-current'), 'date');

    page.pick('2026-11-30');
    page.pick('2026-12-02');
    assert.equal(page.fromInput.value, '2026-11-30');
    assert.equal(page.toInput.value, '2026-12-02');
});

test('a guest still on the server\'s yesterday cannot arrive on it', async () => {
    // 13:00 in Berlin is already 01:00 the next day in Auckland.
    const page = await bookingPage({
        serverNow: '2026-11-30T01:00:00+13:00',
        timeZone: 'Pacific/Auckland',
        guestNow: '2026-11-29T12:00:00Z',
    });

    assertPast(page, '2026-11-29');
    assertBookable(page, '2026-11-30');
});

test('a wrong clock on the guest\'s device does not move today', async () => {
    const page = await bookingPage({
        serverNow: '2026-11-29T10:00:00+01:00',
        timeZone: 'Europe/Berlin',
        guestNow: '2026-12-02T10:00:00+01:00',
    });

    assertPast(page, '2026-11-28');
    assertBookable(page, '2026-11-29');
});

test('an open page moves on at the server\'s midnight and drops the passed arrival', async () => {
    // The guest's clock runs five hours behind: only the elapsed time may count.
    const page = await bookingPage({
        serverNow: '2026-11-29T23:50:00+01:00',
        timeZone: 'Europe/Berlin',
        guestNow: '2026-11-29T17:50:00Z',
    });
    page.pick('2026-11-29');
    page.pick('2026-12-01');
    assert.equal(page.fromInput.value, '2026-11-29');

    await page.wait(5 * MINUTE);
    assertBookable(page, '2026-11-29');
    assert.equal(page.fromInput.value, '2026-11-29');

    await page.wait(15 * MINUTE);
    assertPast(page, '2026-11-29');
    assertBookable(page, '2026-11-30');
    assert.equal(page.fromInput.value, '');
    assert.equal(page.toInput.value, '');
    assert.equal(page.status(), 'pick arrival');
});

test('a time zone the browser does not know falls back to the server\'s UTC offset', async () => {
    const page = await bookingPage({
        serverNow: '2026-11-29T23:50:00-10:00',
        timeZone: 'Nowhere/Unknown',
        guestNow: '2026-11-30T09:50:00Z',
    });
    assertBookable(page, '2026-11-29');

    await page.wait(20 * MINUTE);
    assertPast(page, '2026-11-29');
    assertBookable(page, '2026-11-30');
});

test('without the server\'s time the guest\'s own date is used', async () => {
    const page = await bookingPage({ guestNow: '2026-11-29T10:00:00+01:00' });

    assertPast(page, '2026-11-28');
    assertBookable(page, '2026-11-29');
});

test('restored dates whose arrival has passed are cleared, not submitted unseen', async () => {
    const page = await bookingPage({
        serverNow: '2026-11-29T10:00:00+01:00',
        timeZone: 'Europe/Berlin',
        guestNow: '2026-11-29T09:00:00Z',
        dateFrom: '2026-11-28',
        dateTo: '2026-12-01',
    });

    assert.equal(page.fromInput.type, 'hidden');
    assert.equal(page.fromInput.value, '');
    assert.equal(page.toInput.value, '');
    assert.deepEqual(page.changes, ['dateFrom', 'dateTo']);
    assert.equal(page.status(), 'pick arrival');
});

test('a restored incomplete period is cleared as well', async () => {
    const page = await bookingPage({
        serverNow: '2026-11-29T10:00:00+01:00',
        timeZone: 'Europe/Berlin',
        guestNow: '2026-11-29T09:00:00Z',
        dateFrom: '2026-12-03',
    });

    assert.equal(page.fromInput.value, '');
    assert.equal(page.toInput.value, '');
});

test('a restored stay still ahead is kept and shown', async () => {
    const page = await bookingPage({
        serverNow: '2026-11-29T10:00:00+01:00',
        timeZone: 'Europe/Berlin',
        guestNow: '2026-11-29T09:00:00Z',
        dateFrom: '2026-12-03',
        dateTo: '2026-12-05',
    });

    assert.equal(page.fromInput.value, '2026-12-03');
    assert.equal(page.toInput.value, '2026-12-05');
    assert.deepEqual(page.changes, []);
    assert.equal(page.day('2026-12-03').classList.contains('is-start'), true);
    assert.equal(page.day('2026-12-05').classList.contains('is-end'), true);
});

/** Saturday to Saturday for at least a week, as holiday flats often rent. */
function saturdayToSaturday(day, weekday) {
    return weekday === 6 ? { min_stay_arrival: 7 } : { closed_to_arrival: 1, closed_to_departure: 1 };
}

const SUNDAY = { serverNow: '2026-11-29T10:00:00+01:00', timeZone: 'Europe/Berlin', guestNow: '2026-11-29T09:00:00Z' };

function isMuted(page, key) {
    return page.day(key).classList.contains('is-muted');
}

test('switching the accommodation empties the period the calendar no longer shows', async () => {
    const page = await bookingPage({ ...SUNDAY, room: 'room-2', dateFrom: '2026-12-03', dateTo: '2026-12-05' });
    // Coming back to the page is no switch: the second room keeps its period.
    assert.equal(page.roomInput.value, 'room-2');
    assert.equal(page.fromInput.value, '2026-12-03');

    await page.switchRoom('room-1');

    assert.equal(page.roomInput.value, 'room-1');
    assert.equal(page.fromInput.value, '');
    assert.equal(page.toInput.value, '');
    assert.deepEqual(page.changes, ['dateFrom', 'dateTo']);
    assert.equal(page.status(), 'pick arrival');
    assert.equal(page.day('2026-12-03').classList.contains('is-start'), false);
});

test('only days the booking rules allow can start a stay', async () => {
    const page = await bookingPage({ ...SUNDAY, rules: saturdayToSaturday });

    assertBookable(page, '2026-12-05');
    assert.equal(isMuted(page, '2026-12-05'), false);
    // Free, but no arrival: quieter, and a click says why instead of selecting it.
    assert.equal(isMuted(page, '2026-12-09'), true);
    assert.equal(page.day('2026-12-09').disabled, false);

    page.pick('2026-12-09');
    assert.equal(page.status(), 'no arrival');
    assert.equal(page.day('2026-12-09').classList.contains('is-start'), false);
});

test('the guest is told the minimum stay and kept from departing too early', async () => {
    const page = await bookingPage({ ...SUNDAY, rules: saturdayToSaturday });

    page.pick('2026-12-05');
    assert.equal(page.status(), 'pick departure, at least 7 nights');
    assert.equal(isMuted(page, '2026-12-09'), true);
    assert.equal(isMuted(page, '2026-12-12'), false);

    // A refused departure keeps the arrival rather than starting over from there.
    page.pick('2026-12-09');
    assert.equal(page.status(), 'no departure');
    assert.equal(page.day('2026-12-05').classList.contains('is-start'), true);
    assert.equal(page.fromInput.value, '');

    page.pick('2026-12-12');
    assert.equal(page.fromInput.value, '2026-12-05');
    assert.equal(page.toInput.value, '2026-12-12');
});

test('a departure before the minimum stay names the minimum', async () => {
    const page = await bookingPage({ ...SUNDAY, rules: () => ({ min_stay_arrival: 3 }) });

    page.pick('2026-12-01');
    page.pick('2026-12-02');
    assert.equal(page.status(), 'at least 3 nights');
    assert.equal(page.toInput.value, '');

    page.pick('2026-12-04');
    assert.equal(page.toInput.value, '2026-12-04');
});

test('a night rule raises the minimum of a longer stay that reaches it', async () => {
    // Stays touching the night of 3 December must last four nights; shorter ones before it may not reach it.
    const page = await bookingPage({ ...SUNDAY, rules: (day) => (day === '2026-12-03' ? { min_stay_through: 4 } : null) });

    page.pick('2026-12-01');
    assert.equal(page.status(), 'pick departure');
    assert.equal(isMuted(page, '2026-12-03'), false);
    assert.equal(isMuted(page, '2026-12-04'), true);

    page.pick('2026-12-04');
    assert.equal(page.status(), 'at least 4 nights');
    page.pick('2026-12-05');
    assert.equal(page.toInput.value, '2026-12-05');
});

test('an arrival whose minimum stay does not fit before the next booking is not offered', async () => {
    const page = await bookingPage({ ...SUNDAY, rules: saturdayToSaturday, busy: ['2026-12-09'] });

    assert.equal(isMuted(page, '2026-12-05'), true);
    page.pick('2026-12-05');
    assert.equal(page.status(), 'no arrival');
    assert.equal(isMuted(page, '2026-12-12'), false);
});

test('nights not loaded yet do not keep an arrival from being offered', async () => {
    // Two months are on screen; the week from 26 December reaches into January.
    const page = await bookingPage({ ...SUNDAY, rules: saturdayToSaturday });

    assert.equal(isMuted(page, '2026-12-26'), false);
    page.pick('2026-12-26');
    assert.equal(page.day('2026-12-26').classList.contains('is-start'), true);
});

test('a second click on the open arrival lets go of it', async () => {
    const page = await bookingPage({ ...SUNDAY, rules: saturdayToSaturday });

    page.pick('2026-12-05');
    page.pick('2026-12-05');
    assert.equal(page.day('2026-12-05').classList.contains('is-start'), false);
    assert.equal(page.status(), 'pick arrival');
});

test('without booking rules every free day stays an arrival and a departure', async () => {
    const page = await bookingPage(SUNDAY);

    assert.equal(isMuted(page, '2026-12-09'), false);
    page.pick('2026-12-09');
    assert.equal(page.status(), 'pick departure');
    page.pick('2026-12-10');
    assert.equal(page.toInput.value, '2026-12-10');
});
