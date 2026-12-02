// Selecting free days in the reservation plan (assets/js/reservations/cell_selection.js): what a
// selection of half-day cells turns into.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { groupByApartment } from '../../assets/js/reservations/cell_selection.js';

const cell = (appartment, day) => ({ dataset: { appartment, day } });

test('the cells of one room give its first and last day', () => {
    const cells = [cell('3', '2026-12-04'), cell('3', '2026-12-04'), cell('3', '2026-12-05'), cell('3', '2026-12-06')];

    assert.deepEqual(groupByApartment(cells), [{ id: '3', from: '2026-12-04', end: '2026-12-06' }]);
});

test('a rectangle over several rooms gives each room its days, in the order of the rows', () => {
    const cells = [
        cell('7', '2026-12-10'), cell('7', '2026-12-11'),
        cell('2', '2026-12-10'), cell('2', '2026-12-11'),
    ];

    assert.deepEqual(groupByApartment(cells), [
        { id: '7', from: '2026-12-10', end: '2026-12-11' },
        { id: '2', from: '2026-12-10', end: '2026-12-11' },
    ]);
});

test('cells selected backwards give the same period', () => {
    const cells = [cell('1', '2027-01-02'), cell('1', '2026-12-31'), cell('1', '2027-01-01')];

    assert.deepEqual(groupByApartment(cells), [{ id: '1', from: '2026-12-31', end: '2027-01-02' }]);
});

test('no cells, no rooms', () => {
    assert.deepEqual(groupByApartment([]), []);
});
