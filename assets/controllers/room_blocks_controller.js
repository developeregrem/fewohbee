import { Controller } from '@hotwired/stimulus';
import { request, serializeForm } from '../js/http.js';

/* stimulusFetch: 'lazy' */

/**
 * The dialogs of room blocks in the reservation plan (Reservations/roomblock_*.html.twig): the form
 * that blocks rooms, with its room picker; a block's details; and the list with its filter and the
 * deletion of several blocks at once. They open through remote-dialog#open.
 *
 * Content that changed blocks (data-blocks-changed, set by the server) announces it as
 * `room-blocks:changed` on the document, and the plan behind the dialog loads its table again.
 */
export default class extends Controller {
    connect() {
        const picker = this.element.querySelector('[data-block-room-picker]');
        if (picker) {
            syncRoomPicker(picker);
        }
        const changed = this.element.closest('[data-blocks-changed]') ?? this.element.querySelector('[data-blocks-changed]');
        if (changed) {
            delete changed.dataset.blocksChanged;
            this.dispatch('changed', { target: document });
        }
    }

    disconnect() {
        this.listRequest?.abort();
    }

    get dialogContent() {
        return document.getElementById('modal-content-ajax');
    }

    // ----- the form that blocks rooms -----

    /**
     * Blocks the rooms. The server answers with the form again (a reservation or block in the way,
     * a missing field) or with nothing once the rooms are blocked: then the plan's page loads
     * again, with the flash message and the blocks.
     */
    create(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        request({
            url: form.getAttribute('action'),
            method: 'POST',
            data: serializeForm(form),
            target: this.dialogContent,
            loader: false,
            onSuccess: (data) => {
                if (data && data.trim().length > 0) {
                    this.dialogContent.innerHTML = data;
                    return;
                }
                window.location.href = document.querySelector('[data-reservations-start-url]')?.dataset.reservationsStartUrl || '/';
            },
        });
    }

    /** Shows the rooms whose number or description contains the search; a group without any goes. */
    filterRooms(event) {
        const picker = event.target.closest('[data-block-room-picker]');
        const query = event.target.value.trim().toLowerCase();
        picker.querySelectorAll('[data-block-room-item]').forEach((item) => {
            item.classList.toggle('d-none', query !== '' && !(item.dataset.search || '').includes(query));
        });
        picker.querySelectorAll('[data-block-subsidiary-group]').forEach((group) => {
            group.classList.toggle('d-none', group.querySelector('[data-block-room-item]:not(.d-none)') === null);
        });
        syncRoomPicker(picker);
    }

    /** "All": every room the search shows */
    toggleAllRooms(event) {
        const picker = event.target.closest('[data-block-room-picker]');
        visibleRoomBoxes(picker).forEach((box) => { box.checked = event.target.checked; });
        syncRoomPicker(picker);
    }

    /** The rooms of one subsidiary the search shows */
    toggleSubsidiaryRooms(event) {
        const picker = event.target.closest('[data-block-room-picker]');
        const subsidiary = event.target.dataset.blockSubsidiaryToggle;
        visibleRoomBoxes(picker)
            .filter((box) => box.dataset.blockSubsidiary === subsidiary)
            .forEach((box) => { box.checked = event.target.checked; });
        syncRoomPicker(picker);
    }

    syncRoomSelection(event) {
        syncRoomPicker(event.target.closest('[data-block-room-picker]'));
    }

    // ----- a block's details -----

    /** Saves period, reason and note; the server answers with the list, or the details and what is wrong */
    save(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        request({
            url: form.getAttribute('action'),
            method: 'POST',
            data: serializeForm(form),
            target: this.dialogContent,
        });
    }

    // ----- the list -----

    /** The list for the year, month and subsidiary chosen; only the last choice's answer shows */
    reloadList(event) {
        const form = event.target.closest('[data-block-list-filter]');
        this.listRequest?.abort();
        this.listRequest = new AbortController();
        request({
            url: form.dataset.url,
            method: 'GET',
            data: serializeForm(form),
            target: this.dialogContent,
            loader: false,
            signal: this.listRequest.signal,
        });
    }

    toggleSelect() {
        this.syncBulkBar();
    }

    toggleAllSelect(event) {
        this.element.querySelectorAll('[data-block-select]').forEach((box) => { box.checked = event.target.checked; });
        this.syncBulkBar();
    }

    /** Deleting asks first, in place of the button */
    askBulkDelete(event) {
        const bar = event.target.closest('[data-block-bulk-bar]');
        bar.querySelector('[data-block-bulk-delete]')?.classList.add('d-none');
        const confirm = bar.querySelector('[data-block-bulk-confirm]');
        confirm?.classList.remove('d-none');
        confirm?.classList.add('d-inline-flex');
    }

    cancelBulkDelete(event) {
        resetBulkConfirm(event.target.closest('[data-block-bulk-bar]'));
    }

    /** Deletes the blocks checked; the server answers with the list */
    bulkDelete(event) {
        const bar = event.target.closest('[data-block-bulk-bar]');
        const ids = [...this.element.querySelectorAll('[data-block-select]:checked')].map((box) => box.value);
        if (!bar.dataset.url || ids.length === 0) {
            resetBulkConfirm(bar);
            return;
        }
        const params = new URLSearchParams();
        params.append('_token', bar.querySelector('[data-block-bulk-token]')?.value || '');
        ids.forEach((id) => params.append('ids[]', id));
        request({
            url: bar.dataset.url,
            method: 'POST',
            data: params.toString(),
            target: this.dialogContent,
            loader: false,
        });
    }

    /** The number checked, the delete button, and "all" (partly checked when only some are) */
    syncBulkBar() {
        const boxes = [...this.element.querySelectorAll('[data-block-select]')];
        const selected = boxes.filter((box) => box.checked).length;
        const bar = this.element.querySelector('[data-block-bulk-bar]');
        if (bar) {
            const count = bar.querySelector('[data-block-bulk-count]');
            if (count) {
                count.textContent = String(selected);
            }
            const button = bar.querySelector('[data-block-bulk-delete]');
            if (button) {
                button.disabled = selected === 0;
            }
            if (selected === 0) {
                resetBulkConfirm(bar);
            }
        }
        const all = this.element.querySelector('[data-block-select-all]');
        if (all) {
            all.checked = boxes.length > 0 && selected === boxes.length;
            all.indeterminate = selected > 0 && selected < boxes.length;
        }
    }
}

/** The room checkboxes the search shows */
function visibleRoomBoxes(picker) {
    return [...picker.querySelectorAll('[data-block-room-checkbox]')]
        .filter((box) => !box.closest('[data-block-room-item]').classList.contains('d-none'));
}

/** The number of rooms checked, "all" and the subsidiaries' boxes (partly checked when only some are) */
function syncRoomPicker(picker) {
    const boxes = [...picker.querySelectorAll('[data-block-room-checkbox]')];
    const count = picker.querySelector('[data-block-selected-count]');
    if (count) {
        count.textContent = String(boxes.filter((box) => box.checked).length);
    }
    const partly = (toggle, group) => {
        const checked = group.filter((box) => box.checked).length;
        toggle.checked = group.length > 0 && checked === group.length;
        toggle.indeterminate = checked > 0 && checked < group.length;
    };
    const all = picker.querySelector('[data-block-room-all]');
    if (all) {
        partly(all, visibleRoomBoxes(picker));
    }
    picker.querySelectorAll('[data-block-subsidiary-toggle]').forEach((toggle) => {
        partly(toggle, boxes.filter((box) => box.dataset.blockSubsidiary === toggle.dataset.blockSubsidiaryToggle));
    });
}

function resetBulkConfirm(bar) {
    if (!bar) {
        return;
    }
    const confirm = bar.querySelector('[data-block-bulk-confirm]');
    confirm?.classList.add('d-none');
    confirm?.classList.remove('d-inline-flex');
    bar.querySelector('[data-block-bulk-delete]')?.classList.remove('d-none');
}
