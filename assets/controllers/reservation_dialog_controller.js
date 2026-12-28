import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { request as requestNow, serializeData, serializeForm, serializeSelectors } from '../js/http.js';
import { saveDetails } from '../js/reservations/new_details.js';
import { enableDeletePopover, iniStartOrEndDate, setModalTitle } from '../js/utils.js';

/* stimulusFetch: 'lazy' */

/**
 * A reservation in the shared dialog: its details (Reservations/reservation_form_show.html.twig)
 * and the pages they lead to: the change of period and room, the booker and the guests of the
 * room, the remark, the prices, the confirmation and deleting it. Every page carries this
 * controller with the reservation's id and where its details come from (the macro dialog_values
 * of Reservations/_macros.html.twig); every step answers with the dialog's next content.
 *
 * The preview of a new reservation shows the same guests and prices for the id "new": the server
 * keeps them in the session then, and its details are the preview again. Its times, status, origin
 * and remark go there before every request, which may load it anew (saveDetails).
 *
 * Changes the plan shows (period, room, booker, status) are told by the event reservation-dialog:changed
 * on document, deleting by reservation-dialog:deleted with the server's message; the plan's
 * reservations controller reloads its table.
 */
export default class extends Controller {
    static values = { id: String, url: String, title: String };

    connect() {
        // The details name the dialog, also when they come back from a page of their own
        if (this.titleValue) {
            setModalTitle(this.titleValue);
        }
        const trigger = this.element.querySelector('[data-reservation-delete]');
        if (trigger) {
            enableDeletePopover({ root: trigger, onSuccess: (_trigger, data) => this.deleted(data) });
        }
    }

    disconnect() {
        clearTimeout(this.searchTimer);
    }

    get dialogContent() {
        return document.getElementById('modal-content-ajax');
    }

    get isNew() {
        return this.idValue === 'new';
    }

    // ----- moving around the dialog -----

    /** Back to the details, on the tab the link names */
    back(event) {
        event.preventDefault();
        this.showDetails(event.currentTarget.dataset.tab || null);
    }

    /** The details again, the preview for a new reservation; without the spinner they stay until replaced */
    showDetails(tab = null, loader = true) {
        const data = tab ? { tab } : null;
        request({ url: this.urlValue, method: this.isNew ? 'POST' : 'GET', data, loader, target: this.dialogContent });
    }

    /** The tab shown, by the name the details take it under (data-tab of the tab links) */
    activeTab() {
        return this.element.querySelector('.modal-tabs .nav-link.active')?.dataset.tab ?? null;
    }

    /** The change of period and room, its free rooms for the properties chosen in the plan */
    edit(event) {
        event.preventDefault();
        setModalTitle(event.currentTarget.dataset.title || '');
        request({ url: event.currentTarget.dataset.url, data: serializeSelectors(['#objects']), target: this.dialogContent });
    }

    // ----- the booker and the guests of the room -----

    /** Search for another booker or for a guest of a room (tab and room in the link) */
    changeGuest(event) {
        event.preventDefault();
        const { url, tab, appartmentId } = event.currentTarget.dataset;
        request({ url, data: { tab, appartmentId }, target: this.dialogContent });
    }

    /** The form of the booker or a guest of a room */
    editGuest(event) {
        event.preventDefault();
        const { url, customerId, tab } = event.currentTarget.dataset;
        this.post(url, { 'customer-id': customerId, 'reservation-id': this.idValue, tab });
    }

    /** Saves the booker or the guest; the server answers with the details */
    saveGuest(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const tab = form.querySelector('[name="tab"]')?.value;
        this.post(form.dataset.url, serializeForm(form), () => this.changed(tab === 'booker'));
    }

    /** Typing searches once the typing pauses */
    searchGuestsSoon() {
        clearTimeout(this.searchTimer);
        this.searchTimer = setTimeout(() => this.findGuests(1), 400);
    }

    searchGuests(event) {
        event.preventDefault();
        this.findGuests(1);
    }

    /** A page of the guests found (the paginator's links) */
    pageGuests(event) {
        event.preventDefault();
        this.findGuests(event.currentTarget.dataset.page);
    }

    findGuests(page) {
        const guests = this.element.querySelector('#customers');
        if (!guests) {
            return;
        }
        this.toggleGuestSave(false);
        const { tab, appartmentId } = this.guestPlace();
        request({
            url: guests.dataset.customersEditUrl,
            method: 'POST',
            data: [serializeForm(this.element.querySelector('#lastname')), serializeData({ tab, page, appartmentId })].join('&'),
            target: guests,
        });
    }

    /** A guest found becomes the booker or a guest of the room; the server answers with the details */
    pickGuest(event) {
        event.preventDefault();
        const { tab, appartmentId } = this.guestPlace();
        const url = this.element.querySelector('#customer-selection')?.dataset.changeUrl;
        this.post(url, { customerId: event.currentTarget.dataset.customerId, tab, appartmentId }, () => this.changed(tab === 'booker'));
    }

    /** The form for a guest not known yet, in place of the guests found */
    newGuest(event) {
        event.preventDefault();
        const guests = this.element.querySelector('#customers');
        request({
            url: guests.dataset.customerNewFormUrl,
            method: 'POST',
            target: guests,
            onSuccess: (data) => {
                guests.innerHTML = data;
                this.toggleGuestSave(true);
            },
        });
    }

    /** Saves the new guest in their place; the server answers with what is missing, else nothing */
    createGuest(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const { tab } = this.guestPlace();
        request({
            url: form.dataset.url,
            method: 'POST',
            data: serializeForm(form),
            target: this.dialogContent,
            onSuccess: (data) => {
                const overlay = this.element.querySelector('#flash-message-overlay');
                if (data.trim() !== '' && overlay) {
                    overlay.innerHTML = data;
                    return;
                }
                this.showDetails(tab);
                this.changed(tab === 'booker');
            },
        });
    }

    /** Where the guest searched for goes: tab "booker", or "guest" and the room */
    guestPlace() {
        const form = this.element.querySelector('#customer-selection');
        return {
            tab: form?.querySelector('[name="tab"]')?.value || 'booker',
            appartmentId: form?.querySelector('[name="appartmentId"]')?.value || '0',
        };
    }

    toggleGuestSave(shown) {
        this.element.querySelectorAll('#customer-selection .btn-primary').forEach((button) => button.classList.toggle('d-none', !shown));
    }

    // ----- period and room -----

    /** Shows the free rooms of the period instead of the room booked, and back */
    toggleRooms(event) {
        event.preventDefault();
        const box = this.element.querySelector('#box-available-appartments');
        const opening = box.classList.contains('d-none');
        box.classList.toggle('d-none', !opening);
        this.element.querySelector('#selectedAppartments')?.classList.toggle('text-secondary', opening);
        this.element.querySelector('#selectedAppartments [data-room-options]')?.classList.toggle('d-none', opening);
        this.element.querySelector('#reservation-edit-save')?.classList.toggle('d-none', opening);
        if (opening) {
            this.listRooms();
        }
    }

    /** The free rooms of the period chosen, once it has a start and an end */
    listRooms(event) {
        event?.preventDefault();
        const form = this.element.querySelector('#reservation-period');
        const available = this.element.querySelector('#available-appartments');
        if (!form || !available) {
            return;
        }
        available.replaceChildren();
        iniStartOrEndDate('from', 'end', 1);
        if (form.querySelector('#from').value === '' || form.querySelector('#end').value === '') {
            return;
        }
        request({
            url: form.dataset.availableUrl,
            method: 'POST',
            data: serializeForm(form),
            target: available,
            onSuccess: (data) => {
                available.innerHTML = data;
                this.clearAlert();
            },
            onError: (message, status) => this.showAlert(message, status),
        });
    }

    /**
     * Opens a free room's guests and status; another room's close. Found from the room's list
     * item, never by an id: the room booked may be listed as free on other days.
     */
    toggleRoom(event) {
        event.preventDefault();
        const options = event.currentTarget.closest('.list-group-item')?.querySelector('[data-room-options]');
        if (!options) {
            return;
        }
        const opening = options.classList.contains('d-none');
        this.element.querySelectorAll('#available-appartments [data-room-options]').forEach((other) => other.classList.add('d-none'));
        options.classList.toggle('d-none', !opening);
    }

    /**
     * Saves period, room and guests: a free room's button saves that room, the footer's the room
     * booked. The server answers with this page again, saying so or what is wrong. The status is
     * changed at the badge of the details (changeStatus).
     */
    saveChange(event) {
        event.preventDefault();
        const button = event.currentTarget;
        const options = button.closest('[data-room-options]') ?? this.element.querySelector('#selectedAppartments [data-room-options]');
        const form = this.element.querySelector('#reservation-period');
        if (!form || !options) {
            return;
        }
        const data = {
            guestCounts: options.querySelector('input[name="guestCounts"]')?.value ?? '',
            persons: options.querySelector('input[name="persons"]')?.value ?? '',
            id: this.idValue,
            aid: button.dataset.appartmentId,
            from: form.querySelector('#from').value,
            end: form.querySelector('#end').value,
        };
        if (options.querySelector('input[name="adultRuleOverride"]')?.checked) {
            data.adultRuleOverride = '1';
        }
        this.post(form.dataset.saveUrl, data, () => this.changed(true));
    }

    /**
     * A status picked at the badge of the details: saved at once, then the details again and the
     * plan told, whose bar takes the status's colour.
     */
    changeStatus(event) {
        event.preventDefault();
        const option = event.currentTarget;
        const picker = option.closest('[data-status-url]');
        if (!picker || option.getAttribute('aria-current') === 'true') {
            return;
        }
        request({
            url: picker.dataset.statusUrl,
            method: 'POST',
            loader: false,
            data: { status: event.params.status, _token: picker.dataset.statusToken },
            onSuccess: () => {
                this.showDetails(this.activeTab(), false);
                this.changed(true);
            },
            onError: (message, status) => this.showAlert(message, status),
        });
    }

    // ----- remark, prices and confirmation -----

    /** The remark, origin and times; the server answers with the details or what is wrong */
    saveRemark(event) {
        event.preventDefault();
        const form = event.currentTarget;
        this.post(form.dataset.url, serializeForm(form));
    }

    /** The origin of a new booking decides its prices: the preview loads anew with them, on the same tab */
    changeOrigin() {
        this.showDetails(this.activeTab(), false);
    }

    /** An extra price or waiving the tourist tax: saved at once, the prices shown again */
    togglePrice(event) {
        const checkbox = event.currentTarget;
        const form = checkbox.closest('form');
        checkbox.disabled = true;
        request({
            url: form.action,
            method: 'POST',
            loader: false,
            data: serializeForm(form),
            onSuccess: () => this.showDetails('prices', false),
            onError: (message, status) => {
                checkbox.checked = !checkbox.checked;
                checkbox.disabled = false;
                this.showAlert(message, status);
            },
        });
    }

    /** "Apply today's prices": the server answers with the details */
    reprice(event) {
        event.preventDefault();
        const form = event.currentTarget;
        this.post(form.action, serializeForm(form));
    }

    /**
     * The booking confirmation: the server answers with the mail editor, or sends it right away
     * and answers with the details. A button of the address menu carries the address picked. An
     * automation may change the status once it is sent, so the plan is told then: not when the
     * editor opens (it tells itself, correspondence:sent), nor when the mail could not be sent.
     */
    sendConfirmation(event) {
        event.preventDefault();
        const trigger = event.currentTarget;
        // Sending right away takes a moment (PDFs and mail); a second click would send a second mail
        trigger.disabled = true;
        setModalTitle(trigger.dataset.title || '');
        this.post(trigger.dataset.url, { _token: trigger.dataset.token, email: trigger.dataset.email || '' }, () => {
            if (this.dialogContent.querySelector('#flash-message-overlay [data-flash="success"]')) {
                this.changed(true);
            }
        });
    }

    // ----- helpers -----

    /** Deleted from the details' popover: the dialog closes, the plan shows the server's message */
    deleted(data) {
        let result = {};
        try { result = JSON.parse(data); } catch (_) { /* no message to show */ }
        Modal.getOrCreateInstance(document.getElementById('modalCenter')).hide();
        this.dispatch('deleted', { target: document, detail: { message: result.message || null, type: result.type || 'info' } });
    }

    /** Tells the plan the reservation changed what it shows */
    changed(shownInPlan) {
        if (shownInPlan && !this.isNew) {
            this.dispatch('changed', { target: document, detail: { id: this.idValue } });
        }
    }

    /** Posts `data` (fields or a query string) and shows the answer as the dialog's content */
    post(url, data, afterwards = null) {
        if (!url) {
            return;
        }
        request({
            url,
            method: 'POST',
            data,
            target: this.dialogContent,
            onSuccess: afterwards ? (html) => {
                this.dialogContent.innerHTML = html;
                afterwards();
            } : null,
        });
    }

    showAlert(message, status) {
        const overlay = this.dialogContent?.querySelector('#flash-message-overlay');
        if (!overlay || !message) {
            return;
        }
        const alert = document.createElement('div');
        alert.className = `alert alert-${status !== null && status >= 500 ? 'danger' : 'warning'} alert-dismissible fade show`;
        alert.setAttribute('role', 'alert');
        alert.dataset.reservationDialogAlert = '';
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn-close';
        close.dataset.bsDismiss = 'alert';
        close.setAttribute('aria-label', 'Close');
        alert.append(document.createTextNode(message), close);
        overlay.replaceChildren(alert);
    }

    clearAlert() {
        this.element.querySelector('[data-reservation-dialog-alert]')?.remove();
    }
}

/**
 * Every request of the dialog: first the details of a new booking's preview, if it shows, to the
 * session (new_details.js), as the request may load the preview anew or leave it.
 */
function request(options) {
    saveDetails(document.getElementById('modal-content-ajax')).then(() => requestNow(options));
}
