/**
 * Moving a reservation in the plan's table by dragging it with the mouse (HTML drag and drop on
 * the bars marked draggable="true"); its length stays the same.
 *
 * The table uses merged cells (colspan) for reservation bars. Therefore a drop target cannot be
 * derived from empty half-day cells alone: the room comes from the row under the pointer and the
 * date from the matching day header. This also permits dropping onto a day covered by the
 * dragged reservation itself, for example to move a long stay by only one day.
 */
import { Popover } from 'bootstrap';

/**
 * @param {HTMLTableElement} table
 * @param {object} options
 * @param {function({reservation: HTMLElement, apartmentId: string, startDate: string}): Promise<boolean>} options.onMove
 *   moves the reservation; resolves true when it moved (the table is then about to be replaced)
 * @param {function(): void} [options.onDragEnd] after every drag, moved or not
 * @returns {function(): void} removes the listeners again
 */
export function attachReservationMove(table, { onMove, onDragEnd = () => {} }) {
    const listeners = new AbortController();
    const { signal } = listeners;
    let draggedReservation = null;
    let dropTarget = null;
    let keepPopoversDisabled = false;

    // A hovered popover can cover rows above the source reservation. Hide
    // and disable all reservation popovers until the drag has finished.
    const setReservationPopoversEnabled = (enabled) => {
        table.querySelectorAll('.reservation-inner').forEach((bar) => {
            const popover = Popover.getInstance(bar);
            if (!popover) {
                return;
            }
            if (enabled) {
                popover.enable();
            } else {
                popover.hide();
                popover.disable();
            }
        });
    };

    // Called after a successful drop, a rejected drop, and drag cancel.
    // Keeping cleanup in one place prevents stale highlights/popover state.
    const clearDragState = () => {
        draggedReservation?.classList.remove('reservation-dragging');
        dropTarget?.classList.remove('reservation-drop-target');
        table.querySelectorAll('.reservation-drop-target').forEach((cell) => {
            cell.classList.remove('reservation-drop-target');
        });
        draggedReservation = null;
        dropTarget = null;
        if (!keepPopoversDisabled) {
            setReservationPopoversEnabled(true);
        }
    };

    table.querySelectorAll('.reservation-inner[draggable="true"]').forEach((reservation) => {
        reservation.addEventListener('dragstart', (event) => {
            draggedReservation = reservation;
            setReservationPopoversEnabled(false);
            reservation.blur();
            reservation.classList.add('reservation-dragging');
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', reservation.dataset.reservationId || '');
        }, { signal });

        reservation.addEventListener('dragend', () => {
            onDragEnd();
            clearDragState();
        }, { signal });
    });

    const tbody = table.tBodies[0];
    const dayHeaders = Array.from(table.querySelectorAll('.table-days th[data-day]'));

    // Resolve the logical target independently from the actual <td> below
    // the pointer. Reservation and block cells may span several days, while
    // every day header always represents exactly one calendar day.
    const getDropInfo = (event) => {
        const row = event.target.closest('tbody tr[data-appartment]');
        const cell = event.target.closest('td');
        // cellIndex 0 is the sticky room-name column, never a date target.
        if (!row || !cell || cell.cellIndex === 0) {
            return null;
        }
        // A booking stays with its kind of room: no event space row for a stay and vice versa.
        if (draggedReservation && row.dataset.eventSpace !== draggedReservation.closest('tr')?.dataset.eventSpace) {
            return null;
        }

        const dayHeader = dayHeaders.find((header) => {
            const rect = header.getBoundingClientRect();
            return event.clientX >= rect.left && event.clientX < rect.right;
        });
        if (!dayHeader) {
            return null;
        }

        return {
            apartmentId: row.dataset.appartment,
            startDate: dayHeader.dataset.day,
            cell,
        };
    };

    tbody.addEventListener('dragover', (event) => {
        if (!draggedReservation) {
            return;
        }
        const dropInfo = getDropInfo(event);
        if (!dropInfo) {
            return;
        }

        // HTML drag-and-drop only fires "drop" when dragover is cancelled.
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        if (dropTarget !== dropInfo.cell) {
            dropTarget?.classList.remove('reservation-drop-target');
            dropTarget = dropInfo.cell;
            dropTarget.classList.add('reservation-drop-target');
        }
    }, { signal });

    tbody.addEventListener('dragleave', (event) => {
        if (!tbody.contains(event.relatedTarget)) {
            dropTarget?.classList.remove('reservation-drop-target');
            dropTarget = null;
        }
    }, { signal });

    tbody.addEventListener('drop', (event) => {
        const dropInfo = getDropInfo(event);
        if (!draggedReservation || !dropInfo) {
            return;
        }

        event.preventDefault();
        // Do not re-enable the old table's popovers in dragend while the
        // successful move is already scheduling a table replacement.
        keepPopoversDisabled = true;
        // Keep a stable reference: dragend may clear draggedReservation
        // before the asynchronous request has completed.
        const movingReservation = draggedReservation;
        movingReservation.classList.add('reservation-moving');

        Promise.resolve(onMove({ reservation: movingReservation, apartmentId: dropInfo.apartmentId, startDate: dropInfo.startDate }))
            .catch(() => false)
            .then((moved) => {
                keepPopoversDisabled = moved;
            })
            .finally(() => {
                movingReservation.classList.remove('reservation-moving');
                clearDragState();
            });
    }, { signal });

    return () => listeners.abort();
}
