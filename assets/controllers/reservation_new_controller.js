import { Controller } from '@hotwired/stimulus';
import { request, serializeForm, serializeSelectors } from '../js/http.js';
import { saveDetails } from '../js/reservations/new_details.js';
import { iniStartOrEndDate } from '../js/utils.js';

/* stimulusFetch: 'lazy' */

/**
 * The steps of a new reservation in the shared dialog (Reservations/reservation_form_*.html.twig):
 * rooms and period, the guest, and the preview that creates it. The server keeps the rooms picked
 * so far in the session; every step answers with the dialog's next content.
 *
 * Each room of the lists carries its guests in a form of its own ([data-room-options] inside the
 * room's list item); a room is found from the button pressed, never by an id, because the rooms
 * picked are numbered in the session and the free rooms by their ids, and the two lists share the
 * dialog. The guests of a room picked are saved as they change, and adding or removing a room waits
 * for those saves, as it shows the rooms again from the session; the status of the booking is
 * chosen in the preview and holds for all its rooms.
 *
 * The plan opens the first step (reservations_controller: "add reservation", days selected in the
 * plan); the preview's guests and prices belong to the reservations controller, which the
 * preview carries as well.
 */
export default class extends Controller {
    static values = { previewUrl: String };

    static targets = ['statusToggle', 'createDot'];

    connect() {
        /** Picked rooms whose guests wait to be saved, with their timers */
        this.pendingRooms = new Map();
        /** Saves under way, so moving on waits for them */
        this.savingRooms = new Set();
    }

    disconnect() {
        clearTimeout(this.searchTimer);
        this.pendingRooms.forEach((timer) => clearTimeout(timer));
    }

    get dialogContent() {
        return document.getElementById('modal-content-ajax');
    }

    // ----- rooms and period -----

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
            onError: (message, status) => this.showAlert(message, status !== null && status >= 500 ? 'danger' : 'warning'),
        });
    }

    /** Opens a room's guests; another room's close */
    toggleRoom(event) {
        event.preventDefault();
        const options = roomOptions(event.currentTarget);
        if (!options) {
            return;
        }
        const opening = options.classList.contains('d-none');
        this.element.querySelectorAll('[data-room-options]').forEach((other) => other.classList.add('d-none'));
        options.classList.toggle('d-none', !opening);
        this.element.querySelectorAll('.room-options-toggle').forEach((toggle) => {
            toggle.setAttribute('aria-expanded', String(!roomOptions(toggle)?.classList.contains('d-none')));
        });
    }

    /** Adds a free room with its guests for the period */
    async addRoom(event) {
        event.preventDefault();
        const form = this.element.querySelector('#reservation-period');
        const id = event.currentTarget.dataset.appartmentId;
        const guests = serializeForm(roomOptions(event.currentTarget)?.querySelector('form'));
        // Guests of a picked room changed a moment ago stay
        await this.roomsSaved();
        this.load(form.dataset.addAppartmentUrl, [
            `appartmentid=${encodeURIComponent(id)}`,
            serializeForm(form),
            guests,
            'createNewReservation=false',
        ]);
    }

    /** A picked room's guests changed (guest-counts:change): saved once the tapping pauses */
    saveRoomSoon(event) {
        const room = event.target.closest('[data-selected-room]');
        if (!room) {
            return;
        }
        clearTimeout(this.pendingRooms.get(room));
        this.pendingRooms.set(room, setTimeout(() => this.saveRoom(room), 400));
    }

    /**
     * Saves a picked room's guests in the background. The server answers with the whole step; only
     * the room's summary is taken from it, so the open counters keep their place and focus.
     */
    saveRoom(room) {
        clearTimeout(this.pendingRooms.get(room));
        this.pendingRooms.delete(room);
        const form = this.element.querySelector('#reservation-period');
        const key = room.dataset.selectedRoom;
        const saved = new Promise((resolve) => {
            request({
                url: form.dataset.modifyAppartmentOptionsUrl,
                method: 'POST',
                loader: false,
                data: [
                    serializeSelectors(['#from', '#end']),
                    serializeForm(room.querySelector('[data-room-options] form')),
                    `appartmentid=${encodeURIComponent(key)}`,
                    'createNewReservation=false',
                ].join('&'),
                onSuccess: (html) => {
                    const answer = new DOMParser().parseFromString(html, 'text/html');
                    const summary = [...answer.querySelectorAll('[data-selected-room]')]
                        .find((item) => item.dataset.selectedRoom === key)?.querySelector('[data-room-summary]');
                    if (summary) {
                        room.querySelector('[data-room-summary]')?.replaceChildren(...summary.childNodes);
                    }
                },
                onError: (message, status) => this.showAlert(message, status !== null && status >= 500 ? 'danger' : 'warning'),
                onComplete: resolve,
            });
        });
        this.savingRooms.add(saved);
        saved.then(() => this.savingRooms.delete(saved));

        return saved;
    }

    /** Saves what still waits and resolves once every save is done */
    async roomsSaved() {
        [...this.pendingRooms.keys()].forEach((room) => this.saveRoom(room));
        await Promise.all([...this.savingRooms]);
    }

    async removeRoom(event) {
        event.preventDefault();
        const form = this.element.querySelector('#reservation-period');
        const id = event.currentTarget.dataset.appartmentId;
        // Guests of another room changed a moment ago stay
        await this.roomsSaved();
        this.load(form.dataset.removeAppartmentUrl, [
            serializeSelectors(['#from', '#end']),
            `appartmentid=${encodeURIComponent(id)}`,
            'createNewReservation=false',
        ]);
    }

    /**
     * On to the guest: from the rooms, which need one picked at least, and back from the preview.
     */
    async toGuest(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const form = this.element.querySelector('#reservation-period');
        if (form && !this.element.querySelector('#selectedAppartments [data-selected-room]')) {
            this.showAlert(form.dataset.noRooms, 'danger');
            return;
        }
        // Guests changed a moment ago go along, as do the preview's details
        await this.roomsSaved();
        await saveDetails(this.element);
        this.load(url || form?.dataset.selectCustomerUrl, [serializeForm(form)]);
    }

    // ----- the guest -----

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
        request({
            url: guests.dataset.customersUrl,
            method: 'POST',
            data: [serializeForm(this.element.querySelector('#lastname')), `page=${encodeURIComponent(page)}`].join('&'),
            target: guests,
        });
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

    /** Saves the new guest; the server answers with the preview */
    createGuest(event) {
        event.preventDefault();
        const form = event.currentTarget;
        this.load(form.dataset.url, [serializeForm(form)]);
    }

    /** The preview of the reservation with the guest chosen */
    toPreview(event) {
        event.preventDefault();
        this.load(this.previewUrlValue, [`customerid=${encodeURIComponent(event.currentTarget.dataset.customerId || '')}`]);
    }

    backToRooms(event) {
        event.preventDefault();
        request({
            url: event.currentTarget.dataset.url,
            method: 'GET',
            data: 'createNewReservation=false',
            target: this.dialogContent,
        });
    }

    toggleGuestSave(shown) {
        this.element.querySelectorAll('#customer-selection .btn-primary').forEach((button) => button.classList.toggle('d-none', !shown));
    }

    // ----- the preview -----

    /**
     * A status picked at the badge: the hidden field takes it, the badge and the tick move to it, and
     * the dot of the create button takes its colour
     */
    pickStatus(event) {
        event.preventDefault();
        const option = event.currentTarget;
        const field = this.element.querySelector('#reservation-status');
        if (!field || !this.hasStatusToggleTarget) {
            return;
        }
        field.value = event.params.status;
        option.closest('.dropdown-menu').querySelectorAll('.reservation-status-option').forEach((item) => {
            item.classList.toggle('active', item === option);
            item.setAttribute('aria-current', item === option ? 'true' : 'false');
        });
        const badge = option.querySelector('template')?.content.firstElementChild?.cloneNode(true);
        const shown = this.statusToggleTarget.querySelector('.status-badge');
        if (badge && shown) {
            shown.replaceWith(badge);
        }
        if (this.hasCreateDotTarget && /^#[0-9a-f]{3,8}$/i.test(option.dataset.color || '')) {
            this.createDotTarget.style.setProperty('--dot-color', option.dataset.color);
        }
    }

    /**
     * Creates the reservation. The server answers with nothing once it is made, and the plan's
     * page loads again with it, or with what is wrong.
     */
    create(event) {
        event.preventDefault();
        const button = event.currentTarget;
        button.disabled = true;
        request({
            url: button.dataset.url,
            method: 'POST',
            data: serializeSelectors(['#_csrf_token', '#reservation-remark', '#reservation-status', '#reservation-origin', '#reservation-arrivalTime', '#reservation-departureTime']),
            target: this.dialogContent,
            onSuccess: (data) => {
                if (data && data.trim().length > 0) {
                    const overlay = this.element.querySelector('#flash-message-overlay');
                    if (overlay) {
                        overlay.innerHTML = data;
                        button.disabled = false;
                        return;
                    }
                }
                window.location.href = document.querySelector('[data-reservations-start-url]')?.dataset.reservationsStartUrl || '/';
            },
            onError: () => { button.disabled = false; },
        });
    }

    // ----- helpers -----

    /** Posts the parts given and shows the answer as the dialog's content */
    load(url, parts) {
        if (!url) {
            return;
        }
        request({
            url,
            method: 'POST',
            data: parts.filter((part) => part).join('&'),
            target: this.dialogContent,
        });
    }

    showAlert(message, type) {
        const overlay = this.element.querySelector('#flash-message-overlay');
        if (!overlay || !message) {
            return;
        }
        const alert = document.createElement('div');
        alert.className = `alert alert-${type} alert-dismissible fade show`;
        alert.setAttribute('role', 'alert');
        alert.dataset.reservationNewAlert = '';
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn-close';
        close.dataset.bsDismiss = 'alert';
        close.setAttribute('aria-label', 'Close');
        alert.append(document.createTextNode(message), close);
        overlay.replaceChildren(alert);
    }

    clearAlert() {
        this.element.querySelector('[data-reservation-new-alert]')?.remove();
    }
}

/** The guests of the room whose list item holds `element` */
function roomOptions(element) {
    return element.closest('.list-group-item')?.querySelector('[data-room-options]') ?? null;
}
