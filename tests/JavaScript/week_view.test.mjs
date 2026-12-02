// The week view of the reservation plan (assets/js/reservations/week_view.js): its date arithmetic,
// how many weeks fit, and how far a page moves the plan.
//
// West of UTC, where new Date('2026-12-02') is the evening before, and with a switch to summer time
// inside the dates below: the helpers count in local days.
process.env.TZ = 'America/New_York';

import assert from 'node:assert/strict';
import { test } from 'node:test';

const { addDays, fittingWeekCount, formatDate, isoWeek, mondayOf, pageDays, parseDate } = await import('../../assets/js/reservations/week_view.js');

test('a day of the date field is the same local day and back', () => {
    assert.equal(formatDate(parseDate('2026-12-02')), '2026-12-02');
    assert.equal(parseDate('2026-12-02').getDate(), 2);
    assert.equal(parseDate(''), null);
    assert.equal(parseDate('soon'), null);
    assert.equal(parseDate(undefined), null);
});

test('adding days crosses months, years and the switch to summer time', () => {
    assert.equal(addDays('2026-11-30', 7), '2026-12-07');
    assert.equal(addDays('2026-12-28', 7), '2027-01-04');
    assert.equal(addDays('2027-01-04', -7), '2026-12-28');
    assert.equal(addDays('2026-03-07', 1), '2026-03-08');
    assert.equal(addDays('2026-03-08', 1), '2026-03-09');
    assert.equal(addDays('', 1), null);
});

test('the week starts on Monday', () => {
    assert.equal(mondayOf('2026-12-02'), '2026-11-30');
    assert.equal(mondayOf('2026-11-30'), '2026-11-30');
    assert.equal(mondayOf('2026-12-06'), '2026-11-30');
    assert.equal(mondayOf('2027-01-01'), '2026-12-28');
    assert.equal(mondayOf('2026-03-11'), '2026-03-09');
    assert.equal(mondayOf(''), null);
});

test('the calendar week is the ISO week', () => {
    assert.equal(isoWeek(parseDate('2026-12-02')), 49);
    assert.equal(isoWeek(parseDate('2026-01-01')), 1);
    // 2026 has 53 weeks: New Year 2027 still belongs to its last one
    assert.equal(isoWeek(parseDate('2027-01-01')), 53);
    assert.equal(isoWeek(parseDate('2027-01-04')), 1);
    assert.equal(isoWeek(parseDate('2025-12-29')), 1);
    assert.equal(isoWeek(parseDate('2021-01-03')), 53);
});

test('whole weeks fit the width, at least one and at most what the server shows', () => {
    assert.equal(fittingWeekCount(1216, 100), 1);
    assert.equal(fittingWeekCount(1400, 100), 2);
    assert.equal(fittingWeekCount(1399, 100), 1);
    assert.equal(fittingWeekCount(300, 100), 1);
    assert.equal(fittingWeekCount(100000, 10), 25);
});

test('a page moves the normal view by its day count and the week view by the weeks shown', () => {
    assert.equal(pageDays('30', false), 30);
    assert.equal(pageDays('6', true), 7);
    assert.equal(pageDays('13', true), 14);
    assert.equal(pageDays('0', false), 1);
    assert.equal(pageDays('', false), 1);
    assert.equal(pageDays('', true), 7);
});
