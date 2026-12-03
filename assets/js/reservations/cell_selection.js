/**
 * Selecting free days in the reservation plan for a new reservation.
 *
 * Table: with a mouse, press and drag a rectangle of rooms × days; on a touch screen, tap the
 * first and the last day of one room, or press long and drag across rooms (a finger that moves
 * before the press is long enough scrolls as usual). Per room only a gap-free run of free days
 * counts: a reservation or block inside the range drops that room.
 *
 * Annual calendar of one room: the same gestures along the days of the year, up to the next
 * reservation.
 */

/** A press this long (ms) starts a selection on a touch screen */
const LONG_PRESS = 450;

/**
 * The selected cells per room with their first and last day, rooms in the order of the cells.
 *
 * @param {Array<{dataset: {appartment: string, day: string}}>} cells
 * @returns {Array<{id: string, from: string, end: string}>}
 */
export function groupByApartment(cells) {
    const days = new Map();
    for (const cell of cells) {
        const id = cell.dataset.appartment;
        if (!days.has(id)) {
            days.set(id, []);
        }
        days.get(id).push(cell.dataset.day);
    }

    return [...days].map(([id, list]) => {
        const sorted = [...list].sort();
        return { id, from: sorted[0], end: sorted[sorted.length - 1] };
    });
}

/**
 * Makes the cells of `container` selectable.
 *
 * @param {HTMLElement} container the plan's table, or the annual calendar
 * @param {object} options
 * @param {boolean} options.yearly the annual calendar of one room (data-reservations-apartment-id)
 * @param {boolean} [options.finePointer] a mouse rather than a finger
 * @param {function(Array<{id: string, from: string, end: string}>): void} options.onSelect called
 *   with the rooms and their days once a selection is complete
 * @returns {function(): void} removes the listeners again
 */
export function attachCellSelection(container, { yearly, finePointer = window.matchMedia('(pointer: fine)').matches, onSelect }) {
    const listeners = new AbortController();
    const { signal } = listeners;
    const table = yearly ? null : container;
    const cellSelector = yearly ? '.reservation-yearly-parent' : '.td-empty';

    let startCell = null;
    let endCell = null;
    let dragging = false;
    let selectableCells = [];

    const isBlocked = (cell) => {
        if (yearly) {
            const res = cell.querySelector('.reservation-yearly');
            return res && !res.classList.contains('month-reservationstartend');
        }
        return false;
    };

    // In the annual calendar an arrival or departure day stays selectable on its free half; the
    // half with the reservation or block opens it instead of starting a selection
    const onBar = (target) => yearly && target instanceof Element && target.closest('.reservation-yearly') !== null;

    // Get all <tr> rows that contain selectable cells
    const getAllRows = () => Array.from(container.querySelectorAll('tr')).filter(
        (tr) => tr.querySelector(cellSelector)
    );

    const buildCellList = (cell, singleRowOnly = false) => {
        if (!yearly && !singleRowOnly) {
            // Multi-row: collect cells from all rows
            selectableCells = Array.from(container.querySelectorAll('tbody ' + cellSelector));
        } else if (!yearly && singleRowOnly) {
            // Single row only (touch mode)
            const tr = cell.closest('tr');
            selectableCells = Array.from(tr.querySelectorAll(cellSelector));
        } else {
            selectableCells = Array.from(container.querySelectorAll(cellSelector));
        }
    };

    // Get valid date range within a single row, respecting blocked/reserved cells
    const getValidRangeForRow = (tr, fromDate, toDate) => {
        const cells = Array.from(tr.querySelectorAll(cellSelector));
        const startDate = fromDate <= toDate ? fromDate : toDate;
        const endDate = fromDate <= toDate ? toDate : fromDate;
        const inRange = cells.filter((c) => c.dataset.day >= startDate && c.dataset.day <= endDate);

        if (inRange.length === 0) return [];

        // Every <td> between the first and the last free cell of the range has to be free as
        // well: otherwise a reservation or block lies in between and the row does not count.
        const allTds = Array.from(tr.querySelectorAll('td'));
        const firstIdx = allTds.indexOf(inRange[0]);
        const lastIdx = allTds.indexOf(inRange[inRange.length - 1]);
        if (firstIdx === -1 || lastIdx === -1) return inRange;

        for (let i = firstIdx; i <= lastIdx; i++) {
            if (!allTds[i].matches(cellSelector)) {
                return [];
            }
        }

        // Walk from start to end, stop at blocked (for yearly view compatibility)
        const valid = [];
        for (const cell of inRange) {
            if (isBlocked(cell)) break;
            valid.push(cell);
        }
        return valid;
    };

    // 2D rectangular selection: rows × date range
    const getValidRect = (from, to) => {
        if (!from) return [];
        const target = to || from;

        if (yearly) {
            // Annual calendar: along the days, up to the next reservation
            const fromIdx = selectableCells.indexOf(from);
            const toIdx = selectableCells.indexOf(target);
            if (fromIdx === -1 || toIdx === -1) return [];
            const start = Math.min(fromIdx, toIdx);
            const end = Math.max(fromIdx, toIdx);
            const cells = selectableCells.slice(start, end + 1);
            const forward = toIdx >= fromIdx;
            const valid = [];
            for (let i = 0; i < cells.length; i++) {
                const cell = forward ? cells[i] : cells[cells.length - 1 - i];
                if (isBlocked(cell)) break;
                valid.push(cell);
            }
            return forward ? valid : valid.reverse();
        }

        // Multi-row rectangle selection
        const allRows = getAllRows();
        const fromRowIdx = allRows.indexOf(from.closest('tr'));
        const toRowIdx = allRows.indexOf(target.closest('tr'));
        if (fromRowIdx === -1 || toRowIdx === -1) return [];

        const allValid = [];
        for (let i = Math.min(fromRowIdx, toRowIdx); i <= Math.max(fromRowIdx, toRowIdx); i++) {
            allValid.push(...getValidRangeForRow(allRows[i], from.dataset.day, target.dataset.day));
        }
        return allValid;
    };

    const clearHighlights = () => {
        container.querySelectorAll('.ui-selecting').forEach(
            (el) => el.classList.remove('ui-selecting')
        );
    };

    const highlightRange = (from, to) => {
        clearHighlights();
        const valid = getValidRect(from, to);
        valid.forEach((cell) => cell.classList.add('ui-selecting'));
        return valid;
    };

    const getCellFromPoint = (x, y) => {
        const el = document.elementFromPoint(x, y);
        return el ? el.closest(cellSelector) : null;
    };

    const startAt = (cell) => {
        startCell = cell;
        cell.classList.add('ui-selecting');
        // No row hover while selecting
        table?.classList.remove('table-hover');
    };

    const resetSelection = () => {
        startCell = null;
        endCell = null;
        dragging = false;
        clearHighlights();
        table?.classList.add('table-hover');
    };

    const finishSelection = () => {
        const valid = getValidRect(startCell, endCell || startCell);
        resetSelection();

        if (valid.length === 0) return;

        if (yearly) {
            const id = container.dataset.reservationsApartmentId;
            const from = valid[0].dataset.day;
            if (id && from) {
                onSelect([{ id, from, end: valid[valid.length - 1].dataset.day || from }]);
            }
            return;
        }

        const apartments = groupByApartment(valid);
        if (apartments.length > 0) {
            onSelect(apartments);
        }
    };

    if (!finePointer) {
        // --- Touch: two taps in one row, or a long press and a drag across rows ---
        let pressTimer = null;
        let pressStart = null;
        let suppressClickUntil = 0;
        const cancelPress = () => {
            clearTimeout(pressTimer);
            pressTimer = null;
        };
        container.addEventListener('touchstart', (e) => {
            cancelPress();
            if (e.touches.length !== 1) return;
            const touch = e.touches[0];
            const cell = getCellFromPoint(touch.clientX, touch.clientY);
            if (!cell || isBlocked(cell) || onBar(e.target)) return;
            pressStart = { x: touch.clientX, y: touch.clientY };
            pressTimer = setTimeout(() => {
                pressTimer = null;
                resetSelection();
                buildCellList(cell);
                dragging = true;
                endCell = cell;
                startAt(cell);
                navigator.vibrate?.(15);
            }, LONG_PRESS);
        }, { passive: true, signal });
        container.addEventListener('touchmove', (e) => {
            const touch = e.touches[0];
            if (pressTimer && pressStart && touch
                && Math.hypot(touch.clientX - pressStart.x, touch.clientY - pressStart.y) > 10) {
                cancelPress();
            }
            if (!dragging || !touch) return;
            // Selecting, not scrolling
            e.preventDefault();
            const cell = getCellFromPoint(touch.clientX, touch.clientY);
            if (!cell || !cell.matches(cellSelector)) return;
            endCell = cell;
            highlightRange(startCell, endCell);
        }, { passive: false, signal });
        container.addEventListener('touchend', (e) => {
            cancelPress();
            if (!dragging) return;
            // A selection is no swipe: keep it from paging or closing the week view
            e.stopPropagation();
            // Some browsers still send a click after the long press; it
            // must not start a two-tap selection
            suppressClickUntil = Date.now() + 600;
            finishSelection();
        }, { signal });
        container.addEventListener('touchcancel', () => {
            cancelPress();
            if (dragging) {
                resetSelection();
            }
        }, { signal });

        container.addEventListener('click', (e) => {
            if (Date.now() < suppressClickUntil) return;
            const cell = getCellFromPoint(e.clientX, e.clientY);
            if (!cell || isBlocked(cell) || onBar(e.target)) return;

            if (startCell && selectableCells.includes(cell)) {
                // Second tap: set end and finish
                endCell = cell;
                highlightRange(startCell, endCell);
                finishSelection();
                return;
            }
            // First tap, or a tap outside the row of the first one: start here
            resetSelection();
            buildCellList(cell, true);
            startAt(cell);
        }, { signal });

        return () => listeners.abort();
    }

    // --- Mouse: press and drag ---
    container.addEventListener('pointerdown', (e) => {
        const cell = getCellFromPoint(e.clientX, e.clientY);
        if (!cell || isBlocked(cell) || onBar(e.target)) return;

        buildCellList(cell);
        dragging = true;
        endCell = cell;
        startAt(cell);
        container.setPointerCapture(e.pointerId);
        e.preventDefault();
    }, { signal });
    container.addEventListener('pointermove', (e) => {
        if (!dragging) return;
        const cell = getCellFromPoint(e.clientX, e.clientY);
        if (!cell || !cell.matches(cellSelector)) return;
        endCell = cell;
        highlightRange(startCell, endCell);
    }, { signal });
    container.addEventListener('pointerup', (e) => {
        if (!dragging) return;
        try { container.releasePointerCapture(e.pointerId); } catch (_) { /* */ }
        finishSelection();
    }, { signal });
    container.addEventListener('pointercancel', (e) => {
        if (!dragging) return;
        try { container.releasePointerCapture(e.pointerId); } catch (_) { /* */ }
        resetSelection();
    }, { signal });
    container.style.touchAction = 'none';
    container.addEventListener('selectstart', (e) => { if (dragging) e.preventDefault(); }, { signal });

    return () => listeners.abort();
}
