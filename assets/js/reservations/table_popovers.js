/**
 * The popovers of the reservation plan and of the annual calendar:
 *
 * - A reservation's summary (.reservation-inner in the table, .reservation-popover in the annual
 *   calendar). With a mouse it shows on hover and stays while the pointer is on it, so its links
 *   can be clicked; on a touch screen a first tap shows it, a second one opens the reservation and
 *   a tap elsewhere closes it. Its invoice number, times and remarks open their dialogs, the
 *   payment status icon a menu that changes the status.
 * - A day's holidays (on hover) and calendar entries (on a click): an entry's title opens it, its
 *   trash button deletes it after confirming in a second popover, "new entry" opens the form.
 * - A room's details (on hover).
 *
 * Bootstrap appends the popovers to <body>, outside the table and outside every controller, and
 * its sanitizer keeps only href, class and title on their links: the links are handled by
 * listeners on the document, which attach() adds and detach() removes again.
 */
import { Modal, Popover } from 'bootstrap';
import { request } from '../http.js';
import { enableDeletePopover, setModalTitle } from '../utils.js';

/** Reservations in the table and days of a reservation in the annual calendar */
const BARS = '.reservation-inner, .reservation-popover';
/** Day headers with holidays or calendar entries */
const DAYS = '.holiday-info, .calendar-info';
/** Every element of the plan that carries a popover */
const TRIGGERS = ['[data-bs-toggle="popover"]', BARS, '.room-info', DAYS].join(',');

/** The tip of a popover trigger, while it is shown */
function tipOf(trigger) {
    return trigger instanceof Element ? document.getElementById(trigger.getAttribute('aria-describedby') || '') : null;
}

/**
 * Disposes the popover of `trigger`. One that is fading out goes once it is hidden: Bootstrap ends
 * the fade on the disposed instance otherwise and fails (TypeError in _isWithActiveTrigger).
 */
export function disposePopover(trigger) {
    const popover = Popover.getInstance(trigger);
    if (!popover) {
        return;
    }
    const tip = tipOf(trigger);
    if (tip && !tip.classList.contains('show')) {
        trigger.addEventListener('hidden.bs.popover', () => popover.dispose(), { once: true });
        return;
    }
    popover.dispose();
}

/** The shared dialog of base.html.twig, with the content of `url` */
function openInDialog(url, title) {
    const modalContent = document.getElementById('modal-content-ajax');
    if (!modalContent) {
        return;
    }
    setModalTitle(title);
    request({ url, method: 'GET', target: modalContent });
    Modal.getOrCreateInstance(document.getElementById('modalCenter')).show();
}

export class TablePopovers {
    /**
     * @param {object} options
     * @param {?HTMLElement} options.container holds the table or the annual calendar
     * @param {function(): boolean} options.hover whether summaries show on hover (a mouse)
     * @param {function(string): string} options.translate the page's translations
     * @param {function(): void} options.reloadTable loads the table again
     */
    constructor({ container, hover, translate, reloadTable }) {
        this.container = container;
        this.hover = hover;
        this.translate = translate;
        this.reloadTable = reloadTable;
        this.listeners = null;
        /** Touch: the reservation whose summary a first tap showed */
        this.tapBar = null;
        this.tapReservationId = null;
        /** Mouse: the reservation whose summary shows, and the timer that closes it */
        this.hoverBar = null;
        this.hoverTimer = null;
    }

    triggers() {
        return this.container?.querySelectorAll(TRIGGERS) ?? [];
    }

    /** Sets up the popovers of a table just loaded. */
    init() {
        if (!this.container) {
            return;
        }
        // The width follows the longest line, see "Reservation popover" in styles/views/reservations.css
        const bars = this.container.querySelectorAll(BARS);
        bars.forEach((bar) => Popover.getOrCreateInstance(bar, {
            placement: 'top', html: true, trigger: 'manual', customClass: 'reservation-bar-popover',
        }));
        if (this.hover()) {
            this.initHover(bars);
        }
        this.container.querySelectorAll('.room-info').forEach((info) => Popover.getOrCreateInstance(info, { html: true }));
        this.container.querySelectorAll(DAYS).forEach((info) => Popover.getOrCreateInstance(info));
    }

    /**
     * Before the table is replaced: a popover whose trigger is gone would otherwise stay in the
     * page for good.
     */
    dispose() {
        this.tapBar = null;
        this.tapReservationId = null;
        clearTimeout(this.hoverTimer);
        this.hoverBar = null;
        this.triggers().forEach((trigger) => {
            const tip = tipOf(trigger);
            disposePopover(trigger);
            // A tip left behind by an earlier table or controller
            if (tip?.classList.contains('show')) {
                tip.remove();
            }
        });
    }

    /**
     * Keeps the popovers out of the way while the dialog is open. On a touch screen a tap shows
     * the hover popover (emulated mouseenter) but never sends the mouseleave, so the popover stayed
     * on top of the dialog the tap opened. Bootstrap shows it from a timeout that runs after the
     * click, too late for a plain hide() - disabling stops that pending show as well.
     */
    setEnabled(enabled) {
        this.triggers().forEach((trigger) => {
            const popover = Popover.getInstance(trigger);
            if (!popover) {
                return;
            }
            if (enabled) {
                popover.enable();
            } else {
                popover.disable();
                popover.hide();
            }
        });
    }

    /**
     * Touch: a first tap on a reservation shows its summary, as hovering does with a mouse.
     * Compared by id, because the annual calendar draws one element per day.
     *
     * @returns {boolean} the tap only showed the summary; otherwise it opens the reservation
     */
    tap(bar) {
        if (this.hover() || !bar.matches(BARS)) {
            return false;
        }
        if (this.tapReservationId === bar.dataset.reservationId) {
            this.hideTap();
            return false;
        }
        this.hideTap();
        Popover.getOrCreateInstance(bar).show();
        this.tapBar = bar;
        this.tapReservationId = bar.dataset.reservationId;
        return true;
    }

    /** Touch: closes the summary a first tap showed. */
    hideTap() {
        if (this.tapBar) {
            Popover.getInstance(this.tapBar)?.hide();
        }
        this.tapBar = null;
        this.tapReservationId = null;
    }

    /**
     * Mouse: shows a summary on hover and keeps it while the pointer is on the reservation or on
     * the summary itself; it closes shortly after the pointer has left both.
     */
    initHover(bars) {
        const scheduleHide = () => {
            clearTimeout(this.hoverTimer);
            this.hoverTimer = setTimeout(() => {
                if (this.hoverBar) {
                    Popover.getInstance(this.hoverBar)?.hide();
                }
                this.hoverBar = null;
            }, 200);
        };
        bars.forEach((bar) => {
            bar.addEventListener('mouseenter', () => {
                clearTimeout(this.hoverTimer);
                if (this.hoverBar === bar) {
                    return;
                }
                if (this.hoverBar) {
                    Popover.getInstance(this.hoverBar)?.hide();
                }
                this.hoverBar = bar;
                Popover.getInstance(bar)?.show();
            });
            bar.addEventListener('mouseleave', scheduleHide);
            // Hidden from elsewhere too (a dialog opens, a drag starts): the next hover over this
            // reservation must show it again
            bar.addEventListener('hidden.bs.popover', () => {
                if (this.hoverBar === bar) {
                    this.hoverBar = null;
                }
            });
            // As soon as the tip is in the page, not once it has faded in: a pointer that gets
            // there sooner would not count as on it, and the summary closed
            bar.addEventListener('inserted.bs.popover', () => {
                const tip = tipOf(bar);
                if (tip && !tip.dataset.hoverBound) {
                    tip.dataset.hoverBound = 'true';
                    tip.addEventListener('mouseenter', () => clearTimeout(this.hoverTimer));
                    tip.addEventListener('mouseleave', scheduleHide);
                }
            });
        });
    }

    /** Adds the listeners on the document for the links and buttons inside the popovers. */
    attach() {
        this.detach();
        this.listeners = new AbortController();
        const { signal } = this.listeners;
        document.addEventListener('click', (event) => this.dismissTap(event), { signal });
        document.addEventListener('click', (event) => this.dismissDays(event), { signal });
        document.addEventListener('click', (event) => this.openLink(event), { signal });
        document.addEventListener('click', (event) => this.invoiceStatusClick(event), { signal });
        // The delete buttons of a day's calendar entries exist only while its popover shows
        document.addEventListener('inserted.bs.popover', (event) => this.enableEntryDeletes(event.target), { signal });
        document.addEventListener('hide.bs.popover', (event) => this.disposeEntryDeletes(event.target), { signal });
    }

    detach() {
        this.listeners?.abort();
        this.listeners = null;
    }

    /** Touch: a tap anywhere but on the reservation or its summary closes the summary. */
    dismissTap(event) {
        if (!this.tapBar || event.target.closest('.popover')) {
            // Inside the summary a tap may be on a phone link
            return;
        }
        const bar = event.target.closest(BARS);
        if (!bar || bar.dataset.reservationId !== this.tapReservationId) {
            this.hideTap();
        }
    }

    /**
     * A day's popover opens with a click and would close only with another click on the day:
     * a click on a link (to open or add an entry) or anywhere outside it closes it as well.
     */
    dismissDays(event) {
        document.querySelectorAll(DAYS).forEach((trigger) => {
            const popover = Popover.getInstance(trigger);
            if (!popover || trigger.contains(event.target)) {
                return;
            }
            const tip = tipOf(trigger);
            // The delete confirmation of an entry is a popover of its own, anchored inside this
            // one: its buttons are no click elsewhere
            const confirmation = event.target.closest('.popover');
            if (tip && confirmation && confirmation !== tip && tip.contains(document.querySelector(`[aria-describedby="${confirmation.id}"]`))) {
                return;
            }
            if (event.target.closest('a') || !tip?.contains(event.target)) {
                popover.hide();
            }
        });
    }

    /**
     * Links in the popovers that open a dialog: a calendar entry and "new entry"
     * (.js-calendar-entry-link, also the plain link of a day without entries), an invoice, times
     * and remarks of a reservation (title from the link, which the sanitizer keeps). Opening the
     * dialog hides the popovers (setEnabled).
     */
    openLink(event) {
        const entry = event.target.closest('.js-calendar-entry-link');
        const link = entry || event.target.closest('.js-invoice-link, .js-reservation-meta-link');
        if (!link) {
            return;
        }
        event.preventDefault();
        openInDialog(link.getAttribute('href'), entry ? this.translate('calendar_entry.modal.title') : (link.getAttribute('title') || ''));
    }

    /** Wires the delete buttons in a day's popover that is being shown. */
    enableEntryDeletes(trigger) {
        if (!(trigger instanceof Element) || !trigger.classList.contains('calendar-info')) {
            return;
        }
        tipOf(trigger)?.querySelectorAll('.js-calendar-entry-delete').forEach((deleteButton) => {
            enableDeletePopover({
                root: deleteButton,
                onSuccess: () => this.afterEntryDeleted(trigger, deleteButton),
            });
        });
    }

    /** The delete confirmations of a day's popover go with it. */
    disposeEntryDeletes(trigger) {
        if (!(trigger instanceof Element) || !trigger.classList.contains('calendar-info')) {
            return;
        }
        tipOf(trigger)?.querySelectorAll('.js-calendar-entry-delete').forEach(disposePopover);
    }

    /**
     * Closes the delete confirmation and the day's popover it came from: the table is loaded
     * again, which would leave both behind, anchored to a removed cell.
     */
    afterEntryDeleted(dayTrigger, deleteButton) {
        disposePopover(deleteButton);
        disposePopover(dayTrigger);
        this.reloadTable();
    }

    /**
     * The payment status icon after an invoice number in a summary opens the status menu inside
     * the summary, so the pointer never leaves it. The menu floats below the icon (above it near
     * the bottom of the window) and leaves the summary's size alone; a pick saves at once, its
     * option shows a spinner and then the tick, and the plan reloads shortly after
     * (invoice:status-changed) for the new status and any bar colour a workflow changed. The menu
     * comes from <template id="invoice-status-popover-menu"> (only there with invoice rights).
     */
    invoiceStatusClick(event) {
        const trigger = event.target.closest('.popover .js-invoice-status');
        if (trigger) {
            event.preventDefault();
            toggleInvoiceStatusMenu(trigger);
            return;
        }
        const option = event.target.closest('.popover .js-invoice-status-option');
        if (option) {
            event.preventDefault();
            pickInvoiceStatus(option);
            return;
        }
        // A click elsewhere closes an open menu, so it never covers the summary for good
        if (!event.target.closest('.invoice-status-popover-menu')) {
            document.querySelectorAll('.popover .invoice-status-popover-menu').forEach(closeInvoiceStatusMenu);
        }
    }
}

// ----- the payment status menu of a summary -----

const currentInvoiceStatus = (trigger) => Number(trigger.className.match(/invoice-status-is-(\d+)/)?.[1]);

function closeInvoiceStatusMenu(menu) {
    menu.invoiceStatusTrigger?.setAttribute('aria-expanded', 'false');
    menu.remove();
}

/**
 * Below the icon, or above it where the window ends; kept inside the window sideways. The
 * summary is the positioned parent, so the menu moves with it.
 */
function placeInvoiceStatusMenu(menu, trigger, tip) {
    const gap = 2;
    const tipRect = tip.getBoundingClientRect();
    const iconRect = trigger.getBoundingClientRect();
    const height = menu.offsetHeight;
    const width = menu.offsetWidth;
    const fitsBelow = iconRect.bottom + gap + height <= window.innerHeight;
    const top = fitsBelow || iconRect.top - gap - height < 0
        ? iconRect.bottom + gap
        : iconRect.top - gap - height;
    const left = Math.max(gap, Math.min(iconRect.left, window.innerWidth - width - gap));
    menu.style.top = `${top - tipRect.top}px`;
    menu.style.left = `${left - tipRect.left}px`;
}

function markCurrentInvoiceStatus(menu, status) {
    menu.querySelectorAll('.js-invoice-status-option').forEach((option) => {
        const isCurrent = Number(option.dataset.status) === status;
        option.classList.toggle('active', isCurrent);
        option.setAttribute('aria-current', String(isCurrent));
    });
}

function toggleInvoiceStatusMenu(trigger) {
    const tip = trigger.closest('.popover');
    const template = document.getElementById('invoice-status-popover-menu');
    if (!tip || !template) {
        return;
    }
    const open = tip.querySelector('.invoice-status-popover-menu');
    if (open) {
        closeInvoiceStatusMenu(open);
        if (open.invoiceStatusTrigger === trigger) {
            return;
        }
    }
    const menu = template.content.firstElementChild.cloneNode(true);
    menu.invoiceStatusTrigger = trigger;
    // Every option shows the payment means of this invoice
    const meansIcon = trigger.querySelector('.invoice-status-icon > i')?.className;
    if (meansIcon) {
        menu.querySelectorAll('.invoice-status-icon > i:first-child').forEach((icon) => {
            icon.className = meansIcon;
        });
    }
    markCurrentInvoiceStatus(menu, currentInvoiceStatus(trigger));
    // Inside the summary, so the pointer on the menu still counts as on the summary
    tip.append(menu);
    placeInvoiceStatusMenu(menu, trigger, tip);
    trigger.setAttribute('aria-expanded', 'true');
}

function pickInvoiceStatus(option) {
    const menu = option.closest('.invoice-status-popover-menu');
    const trigger = menu?.invoiceStatusTrigger;
    const template = document.getElementById('invoice-status-popover-menu');
    const status = Number(option.dataset.status);
    if (!trigger || !template || menu.invoiceStatusSaving || status === currentInvoiceStatus(trigger)) {
        return;
    }
    menu.invoiceStatusSaving = true;
    const announce = menu.querySelector('[role="status"]');
    menu.querySelectorAll('.js-invoice-status-option').forEach((item) => item.classList.remove('is-failed'));
    option.classList.add('is-saving');
    request({
        url: trigger.getAttribute('href'),
        method: 'POST',
        data: { 'invoice-status': status, _token: template.dataset.token },
        loader: false,
        onSuccess: () => {
            trigger.className = trigger.className.replace(/invoice-status-is-\d+/, `invoice-status-is-${status}`);
            trigger.querySelector('.invoice-status-icon')
                ?.replaceWith(option.querySelector('.invoice-status-icon').cloneNode(true));
            markCurrentInvoiceStatus(menu, status);
            if (announce) {
                announce.textContent = announce.dataset.saved || '';
            }
            // Long enough to see the tick, then the plan shows the new state
            window.setTimeout(() => {
                document.dispatchEvent(new CustomEvent('invoice:status-changed', { detail: { status } }));
            }, 700);
        },
        onError: () => {
            option.classList.add('is-failed');
            if (announce) {
                announce.textContent = announce.dataset.failed || '';
            }
        },
        onComplete: () => {
            option.classList.remove('is-saving');
            menu.invoiceStatusSaving = false;
        },
    });
}
