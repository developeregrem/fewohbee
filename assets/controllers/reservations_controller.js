import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import {
    request as httpRequest,
    send,
    serializeForm as httpSerializeForm,
    serializeSelectors as httpSerializeSelectors,
} from '../js/http.js';
import {
    setLocalStorageItemIfNotExists,
    getLocalStorageItem,
    iniStartOrEndDate,
    setModalTitle,
    enableDeletePopover,
} from '../js/utils.js';
import { attachCellSelection } from '../js/reservations/cell_selection.js';
import { attachReservationMove } from '../js/reservations/reservation_move.js';
import { TablePopovers } from '../js/reservations/table_popovers.js';
import {
    WeekView,
    addDays,
    forgetWeekView,
    formatDate,
    isDesktopWeekMode,
    isWeekLayout,
    openWeekViewOnArrival,
    pageDays,
} from '../js/reservations/week_view.js';

/* stimulusFetch: 'lazy' */

/** The shared dialog of base.html.twig that the reservation views load their content into. */
function modalCenter() {
    return Modal.getOrCreateInstance(document.getElementById('modalCenter'));
}

export default class extends Controller {
    static values = {
        canSelect: { type: Boolean, default: false },
        translations: Object,
        startUrl: String,
    };

    connect() {
        const isPreview = document.documentElement.hasAttribute('data-turbo-preview');
        const spinnerPreview = document.getElementById('table-filter')?.querySelector('[data-reservations-table-spinner]');
        const tablePreview = document.getElementById('table-ajax');
        // Skip heavy init when Turbo preview is rendered
        if (isPreview) {
            if (spinnerPreview) {
                spinnerPreview.classList.add('fa-spin');
            }
            if (tablePreview) {
                tablePreview.innerHTML = '';
            }
            return;
        }
        this.modalContent = document.getElementById('modal-content-ajax');
        this.tableContainer = tablePreview;
        this.tableFilter = document.getElementById('table-filter');
        this.modalSettingsContainer = document.getElementById('modal-content-settings');
        this.tableUrl = this.tableFilter?.dataset.reservationsTableUrl || null;
        this.tableSettingsUrl = this.tableFilter?.dataset.reservationsTableSettingsUrl || null;
        this.addAppartmentSelectableUrl = this.tableContainer?.dataset.reservationsAddAppartmentSelectableUrl || null;
        const inheritedStartUrl = document.querySelector('[data-reservations-start-url]')?.dataset.reservationsStartUrl;
        this.startUrl = this.hasStartUrlValue ? this.startUrlValue : (this.element.dataset.reservationsStartUrl || inheritedStartUrl || '/');
        this.translations = this.translationsValue && Object.keys(this.translationsValue).length > 0
            ? this.translationsValue
            : this.readTranslationsFromDom();

        this.modalContent = document.getElementById('modal-content-ajax');
        // Set up once per page. A property, not an attribute: Turbo's page cache keeps
        // attributes, so after "back" the restored page claimed to be set up already and
        // no listeners (swiping, week view, filter row) were bound.
        if (this.modalContent.reservationsBootstrapped) {
            return;
        }
        this.modalContent.reservationsBootstrapped = true;
        this.isBootstrapper = true;
        this.weekView = new WeekView(this);
        this.popovers = new TablePopovers({
            container: this.tableContainer,
            hover: isDesktopWeekMode,
            translate: (key) => this.translate(key),
            reloadTable: () => this.getNewTable(),
        });
        this.popovers.attach();

        this.setupTableFilterListeners();
        this.applyStoredTableSettings();
        this.weekView.attach();
        this.observeModalContent();
        this.modalElement = document.getElementById('modalCenter');
        this.boundPauseTablePopovers = () => this.popovers.setEnabled(false);
        this.boundResumeTablePopovers = () => this.popovers.setEnabled(true);
        this.modalElement?.addEventListener('show.bs.modal', this.boundPauseTablePopovers);
        this.modalElement?.addEventListener('hidden.bs.modal', this.boundResumeTablePopovers);
        // Changed in a dialog opened from the plan: a payment status (invoices controller, the
        // summary's menu), room blocks (room_blocks_controller), a reservation
        // (reservation_dialog_controller), which may also be deleted, conflicts
        // (reservation_conflicts_controller) or a calendar entry (calendar_entry_controller)
        this.boundReloadTable = () => this.getNewTable();
        this.boundShowConflictCount = (event) => this.showConflictCount(event);
        this.boundReservationDeleted = ({ detail }) => {
            if (detail.message) {
                this.showTableAlert(detail.message, detail.type);
            }
            this.getNewTable();
        };
        document.addEventListener('invoice:status-changed', this.boundReloadTable);
        document.addEventListener('room-blocks:changed', this.boundReloadTable);
        document.addEventListener('reservation-dialog:changed', this.boundReloadTable);
        document.addEventListener('reservation-dialog:deleted', this.boundReservationDeleted);
        document.addEventListener('reservation-conflicts:changed', this.boundReloadTable);
        document.addEventListener('reservation-conflicts:listed', this.boundShowConflictCount);
        document.addEventListener('calendar-entry:changed', this.boundReloadTable);
        this.boundResize = this.handleResize.bind(this);
        window.addEventListener('load', this.boundResize);
        window.addEventListener('resize', this.boundResize);
        window.addEventListener('orientationchange', this.boundResize);
        this.afterModalContentChange();
    }

    // ----- bootstrap helpers -----
    disconnect() {
        this.detachReservationMove?.();
        this.detachCellSelection?.();
        if (this.isBootstrapper && this.modalContent) {
            delete this.modalContent.reservationsBootstrapped;
            this.isBootstrapper = false;
        }
        this.modalObserver?.disconnect();
        this.weekView?.detach();
        this.popovers?.detach();
        if (this.boundResize) {
            window.removeEventListener('load', this.boundResize);
            window.removeEventListener('resize', this.boundResize);
            window.removeEventListener('orientationchange', this.boundResize);
        }

        if (this.boundPauseTablePopovers) {
            this.modalElement?.removeEventListener('show.bs.modal', this.boundPauseTablePopovers);
            this.modalElement?.removeEventListener('hidden.bs.modal', this.boundResumeTablePopovers);
        }
        if (this.boundReloadTable) {
            document.removeEventListener('invoice:status-changed', this.boundReloadTable);
            document.removeEventListener('room-blocks:changed', this.boundReloadTable);
            document.removeEventListener('reservation-dialog:changed', this.boundReloadTable);
            document.removeEventListener('reservation-dialog:deleted', this.boundReservationDeleted);
            document.removeEventListener('reservation-conflicts:changed', this.boundReloadTable);
            document.removeEventListener('reservation-conflicts:listed', this.boundShowConflictCount);
            document.removeEventListener('calendar-entry:changed', this.boundReloadTable);
        }
    }

    setupTableFilterListeners() {
        if (!this.tableFilter) {
            return;
        }

        setLocalStorageItemIfNotExists('reservation-settings-show-month', 'true');
        setLocalStorageItemIfNotExists('reservation-settings-show-week', 'true');
        setLocalStorageItemIfNotExists('reservation-settings-show-weekday', 'false');
        setLocalStorageItemIfNotExists('reservation-settings-show-object', 'all');
        // On by default: a calendar without its entries shown is of little use,
        // and local storage then only ever records an explicit "off".
        setLocalStorageItemIfNotExists('reservation-settings-show-calendar-entries', 'true');

        this.tableFilter.addEventListener('submit', (event) => {
            event.preventDefault();
            this.getNewTable();
        });

        this.tableFilter.addEventListener('change', (event) => {
            const target = event.target;
            if (!target) {
                return;
            }
            const selectors = ['#start', '#year', 'input[name="interval"]', 'select[name="apartment"]', 'select[name="object"]', '#holidayCountry', '#holidaySubdivision'];
            if (selectors.some((s) => target.matches(s))) {
                if(target.matches('select[name="object"]')) {
                    this.setLocalTableSetting('object', 'reservation-settings-show-object');
                }
                if (target.matches('#holidaySubdivision')) {
                    this.setLocalTableSetting('holidaySubdivision', 'reservations-table-holidaysubdivision');
                }
                // A new country first reloads its subdivisions (listener on the
                // settings modal below), which then reloads the table
                if (target.matches('#holidayCountry')) {
                    return;
                }
                this.getNewTable();
            }
        });

        this.tableFilter.addEventListener('click', (event) => {
            const trigger = event.target.closest('.js-shift-date');
            if (!trigger) {
                return;
            }
            event.preventDefault();
            this.shiftStartDate(trigger.dataset.direction);
        });
        if (this.modalSettingsContainer) {
            this.modalSettingsContainer.addEventListener('change', (event) => {
                if (event.target && event.target.matches('#holidayCountry')) {
                    this.loadTableSettings(this.tableSettingsUrl);
                }
            });
        }
    }

    applyStoredTableSettings() {
        if (!this.tableFilter || !this.tableSettingsUrl) {
            return;
        }
        this.weekView?.restoreState();
        this.getLocalTableSetting('interval', 'reservations-intervall', 'int');
        this.getLocalTableSetting('holidayCountry', 'reservations-table-holidaycountry');
        // Use stored apartment filter only if no explicit apartment was requested
        const isExplicitYearlyApartmentRequested = this.tableFilter.dataset.reservationsExplicitYearlyApartmentRequested === 'true';
        if (!isExplicitYearlyApartmentRequested) {
            this.getLocalTableSetting('apartment', 'reservations-apartment', 'int');
        }
        this.loadTableSettings(this.tableSettingsUrl, true);
    }

    observeModalContent() {
        if (!this.modalContent) {
            return;
        }

        const observer = new MutationObserver(() => {
            this.afterModalContentChange();
        });
        observer.observe(this.modalContent, { childList: true, subtree: true });
        this.modalObserver = observer;
    }

    afterModalContentChange() {
        if (this.isHandlingModalChange) {
            return;
        }
        this.isHandlingModalChange = true;
        this.attachPaginationLinks();
        enableDeletePopover();
        window.setTimeout(() => {
            this.isHandlingModalChange = false;
        }, 0);
    }

    // Stimulus actions
    getNewTableAction(event) {
        if (event) {
            event.preventDefault();
        }
        const url = event?.currentTarget?.dataset.url || event?.currentTarget?.dataset.reservationsTableUrl || this.tableUrl;
        this.getNewTable(url);
    }

    selectAppartmentAction(event) {
        if (event) {
            event.preventDefault();
        }
        const createNew = event?.currentTarget?.dataset.reservationsCreateNew === 'true';
        const url = event?.currentTarget?.dataset.url;
        this.selectAppartment(createNew, url);
    }

    getFormForNewCustomerAction(event) {
        event.preventDefault();
        this.getFormForNewCustomer();
    }

    openReservationAction(event) {
        event.preventDefault();
        // Browsers may emit a click after dragend. Do not open the reservation
        // modal when the user's intention was to move the reservation.
        if (this.suppressReservationClick) {
            this.suppressReservationClick = false;
            return;
        }
        // Touch: a first tap shows the summary, a second one opens the reservation. The
        // table's controller keeps track; the annual calendar has a controller of its own.
        if ((this.tableController() ?? this).popovers?.tap(event.currentTarget)) {
            return;
        }
        const tab = event.currentTarget.dataset.tab || null;
        const url = event.currentTarget.dataset.url;
        if (url) {
            this.getReservation(url, tab);
        }
    }

    /** Touch: closes the summary a first tap on a reservation showed (for the week view). */
    hideTapPopover() {
        this.popovers?.hideTap();
    }

    showAddReservationToSelectionAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const createNew = event.currentTarget.dataset.createNew === 'true';
        const title = event.currentTarget.dataset.title || '';
        if (!url) return;
        setModalTitle(title);
        httpRequest({
            url: url,
            method: 'GET',
            target: this.modalContent,
            data: { createNew: createNew },    
        });
    }

    showTimeFilterAction(event) {
        event.preventDefault();
        this.showReservationFilter('period');
    }

    showCustomerFilterAction(event) {
        event.preventDefault();
        this.showReservationFilter('customer');
    }

    /* Finding reservations by period or by guest: the switch marks the one shown */
    showReservationFilter(filter) {
        const byPeriod = filter === 'period';
        [['button-filter-time', byPeriod], ['button-filter-customer', !byPeriod]].forEach(([id, active]) => {
            const button = document.getElementById(id);
            button?.classList.toggle('active', active);
            button?.setAttribute('aria-pressed', String(active));
        });
        document.getElementById('container-filter-reservations-period')?.classList.toggle('d-none', !byPeriod);
        document.getElementById('container-filter-reservations-customer')?.classList.toggle('d-none', byPeriod);
    }

    getReservationsInPeriodAction(event) {
        event.preventDefault();
        iniStartOrEndDate('from', 'end', 1);
        const url = event.currentTarget.dataset.url;
        const form = document.getElementById('filter-reservations-period');
        if (!url || !form) return;
        httpRequest({
            url,
            method: 'POST',
            data: httpSerializeForm(form),
            target: document.getElementById('container-filter-reservations-result'),
        });
    }

    getReservationsByCustomerNameAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const form = document.getElementById('filter-reservations-customer-name');
        if (!url || !form) return;
        httpRequest({
            url,
            method: 'POST',
            data: httpSerializeForm(form),
            target: document.getElementById('container-filter-reservations-result'),
        });
    }

    selectReservationAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url || event.target.closest('[data-select-url]')?.dataset.selectUrl;
        const reservationId = event.currentTarget.dataset.reservationId || null;
        if (url) {
            httpRequest({
                url,
                method: 'POST',
                data: { reservationid: reservationId },
                target: this.modalContent
            });
        }
    }

    deleteReservationFromSelectionAction(event) {
        event.preventDefault();
        const url = event.target.closest('[data-delete-url]')?.dataset.deleteUrl;
        const key = event.currentTarget.dataset.reservationKey;
        if (!url) return;
        httpRequest({ 
            url, method: 'POST', 
            data: { reservationkey: key }, 
            target: this.modalContent 
        });
    }

    openModalContentAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const title = event.currentTarget.dataset.title || '';
        if (!url) {
            return;
        }
        setModalTitle(title);
        httpRequest({
            url,
            method: 'GET',
            target: this.modalContent
        });
    }

    selectReservationForInvoiceAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const reservationId = event.currentTarget.dataset.reservationId;
        this.selectReservatioForInvoice(reservationId, url);
    }

    saveEditCustomerAction(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        if (!form) {
            return;
        }
        this.saveEditCustomer(null, form);
    }

    // ----- table helpers -----

    /**
     * The controller owning the table filter. Dialog fragments and the annual calendar carry
     * reservations controllers of their own; only the table's has the page permissions (such as
     * canSelect), the table popovers and the week view. Looked up live, so an instance from a
     * page left by a Turbo navigation never answers for the current one.
     */
    tableController() {
        const element = document.getElementById('table-filter')?.closest('[data-controller~="reservations"]');
        return element ? this.application.getControllerForElementAndIdentifier(element, 'reservations') : null;
    }

    getNewTable(url = null) {
        // Always reloaded by the table's controller
        const tableController = this.tableController();
        if (tableController && tableController !== this) {
            return tableController.getNewTable(url);
        }

        const targetUrl = url || this.tableUrl;
        if (!targetUrl || !this.tableFilter) {
            return false;
        }

        this.setLocalTableSetting('interval', 'reservations-intervall', 'int');
        this.setLocalTableSetting('apartment', 'reservations-apartment', 'int');
        this.setLocalTableSetting('showCalendarEntries', 'reservation-settings-show-calendar-entries', 'checkbox');

        // set custom spinner here, so that the reservation table content is not replaced
        const spinner = this.tableFilter ? this.tableFilter.querySelector('[data-reservations-table-spinner]') : null;
        if (spinner) {
            spinner.classList.add('fa-spin');
        }

        // Only the table asked for last may arrive: a quicker answer to an earlier request
        // (paging fast) would otherwise replace it
        this.tableRequest?.abort();
        this.tableRequest = new AbortController();

        httpRequest({
            url: targetUrl,
            method: 'GET',
            data: httpSerializeForm(this.tableFilter),
            target: this.tableContainer,
            loader: false,  // we handle the spinner ourselves
            signal: this.tableRequest.signal,
            onSuccess: (data) => {
                if (this.tableContainer) {
                    this.popovers?.dispose();
                    this.tableContainer.innerHTML = data;
                    this.addAppartmentSelectableUrl = this.tableContainer.dataset.reservationsAddAppartmentSelectableUrl || this.addAppartmentSelectableUrl;
                }
                this.toggleDisplayTableRows();
                this.initStickyTables();
                this.initFit();
                this.initTableInteractions();
            },
            onComplete: () => {
                // Switching between normal and week view hides the table until the new one
                // is in place (week_view.js)
                document.body.classList.remove('reservations-table-switching');
                // disable spinner
                const spinnerEl = this.tableFilter ? this.tableFilter.querySelector('[data-reservations-table-spinner]') : null;
                if (spinnerEl) {
                    spinnerEl.classList.remove('fa-spin');
                }
            }
        });

        return false;
    }

    loadTableSettings(url, initial = false) {
        if (!url) {
            return;
        }

        this.setLocalTableSetting('holidayCountry', 'reservations-table-holidaycountry');
        // On page load the subdivision field still holds the server default and
        // the stored one is restored once the fields are loaded. A changed
        // country starts over with all of its subdivisions.
        if (!initial) {
            const subdivisionField = document.getElementById('holidaySubdivision');
            if (subdivisionField) {
                subdivisionField.value = 'all';
            }
            localStorage.setItem('reservations-table-holidaysubdivision', 'all');
        }

        httpRequest({
            url,
            method: 'POST',
            data: httpSerializeForm(this.tableFilter),
            target: this.modalSettingsContainer,
            loader: false,
            onComplete: () => { 
                if (initial) {
                    this.getLocalTableSetting('holidaySubdivision', 'reservations-table-holidaysubdivision');
                    // A stored subdivision the country doesn't offer leaves the select empty
                    const subdivisionField = document.getElementById('holidaySubdivision');
                    if (subdivisionField && subdivisionField.value === '') {
                        subdivisionField.value = 'all';
                    }
                    this.getLocalTableSetting('object', 'reservation-settings-show-object');
                    this.getLocalTableSetting('showCalendarEntries', 'reservation-settings-show-calendar-entries', 'checkbox');
                }
                this.getNewTable();
                this.updateDisplaySettingsOnChange();
            }
        });
    }

    shiftStartDate(direction) {
        const startInput = document.getElementById('start');
        const intervalInput = this.tableFilter ? this.tableFilter.querySelector('input[name="interval"]') : null;
        if (!startInput || !intervalInput) {
            return;
        }
        const days = pageDays(intervalInput.value, isWeekLayout());
        const start = addDays(startInput.value || formatDate(new Date()), direction === 'forward' ? days : -days);
        if (!start) {
            return;
        }
        startInput.value = start;
        startInput.dispatchEvent(new Event('change', { bubbles: true }));
    }

    // ----- week view (assets/js/reservations/week_view.js) -----

    /** Annual view: the table icon leads to the normal table, not a remembered week view. */
    leaveWeekViewFromYearlyAction() {
        forgetWeekView();
    }

    /** Annual view: switches to the table view and opens the week view there. */
    openWeekViewFromYearlyAction() {
        openWeekViewOnArrival();
    }

    updateDisplaySettingsOnChange() {
        this.updateDisplaySettings('show-week');
        this.updateDisplaySettings('show-month');
        this.updateDisplaySettings('show-weekday');
    }

    updateDisplaySettings(name) {
        const target = document.getElementById(name);
        if (!target) {
            return;
        }
        const checked = getLocalStorageItem('reservation-settings-' + name);
        if (checked !== null) {
            target.checked = checked === 'true';
        }
        target.addEventListener('click', () => {
            const value = target.checked;
            setLocalStorageItemIfNotExists('reservation-settings-' + name, value, true);
            this.toggleDisplayTableRows();
        });
    }

    toggleDisplayTableRows() {
        this.toggleRow('reservation-table-header-month', getLocalStorageItem('reservation-settings-show-month'));
        this.toggleRow('reservation-table-header-week', getLocalStorageItem('reservation-settings-show-week'));
        const showWeekday = getLocalStorageItem('reservation-settings-show-weekday');
        this.toggleRow('reservation-table-header-weekday', showWeekday);

        // Calendar accent lines are rendered in both the weekday and the
        // date-number row - only show them once, preferring the weekday
        // row when it's visible and falling back to the date row otherwise.
        const table = document.getElementById('reservation-table');
        if (table) {
            table.classList.toggle('weekday-row-visible', showWeekday === 'true');
        }
        if (this.weekView?.enabled) {
            this.weekView.compactHeader();
        }
    }

    toggleRow(name, show) {
        const row = document.getElementById(name);
        if (!row) {
            return;
        }
        row.style.display = show == 'true' ? '' : 'none';
        this.initStickyTables();
    }

    setStickyHeaderOffsets(table) {
        const rows = Array.from(table.querySelectorAll('thead tr')).filter((row) => {
            return window.getComputedStyle(row).display !== 'none';
        });
        let offset = 0;
        const n = rows.length;
        rows.forEach((row, i) => {
            const h = row.getBoundingClientRect().height;
            row.querySelectorAll('th,td').forEach((th) => {
                th.style.top = offset + 'px';
                th.style.zIndex = (n - i + 2).toString();
            });
            offset += h;
        });
    }

    initStickyTables() {
        document.querySelectorAll('.table-sticky').forEach((table) => this.setStickyHeaderOffsets(table));
    }

    fitTableToViewport(el, extraBottom = 0) {
        const rect = el.getBoundingClientRect();
        const minHeight = parseInt(el.dataset.minHeight || 0, 10) || 200;
        // The frame's bottom bar covers the lower edge on phones and tablets; it has no height
        // while it is hidden (sidebar layout, full-screen week view)
        const bottomNav = document.querySelector('.app-bottomnav')?.getBoundingClientRect().height || 0;
        const available = window.innerHeight - rect.top - extraBottom - bottomNav;
        const height = available > 0 ? Math.max(minHeight, available) : minHeight;
        el.style.maxHeight = height + 'px';
        el.style.minHeight = minHeight + 'px';
        el.style.overflow = 'auto';
    }

    initFit() {
        document.querySelectorAll('.js-fit-vh').forEach((el) => this.fitTableToViewport(el));
        if (this.weekView?.enabled) {
            this.weekView.refit();
            // Header first: its height decides how much is left for the rooms
            this.weekView.fitHeader();
            this.stretchRoomRows();
        }
    }

    /**
     * Spreads the free space below the table over the visible rooms. Normal
     * view caps rows at twice their natural height for one or two rooms,
     * gradually uses more space for three or four, and fills it from five.
     * Week view always fills the available height.
     * Each room gets the same share; a room split into several lines divides
     * its share among them. The reservation bars grow along with their row.
     */
    stretchRoomRows() {
        const table = document.getElementById('reservation-table');
        const container = table?.closest('.js-fit-vh');
        if (!container) {
            return;
        }
        const rows = Array.from(table.querySelectorAll('tbody tr[data-appartment]'));
        rows.forEach((row) => {
            row.style.height = '';
            row.style.removeProperty('--week-bar-height');
        });
        // Unstretched bar height, measured before the rows grow
        const barHeight = table.querySelector('.reservation-inner')?.getBoundingClientRect().height;
        // A horizontal scrollbar (normal view, wide table) takes its share of the
        // height too. One pixel spare: fractional layout heights otherwise add up
        // to a scrollbar.
        const scrollbar = container.offsetHeight - container.clientHeight;
        const free = parseFloat(container.style.maxHeight) - scrollbar - table.offsetHeight
            - parseFloat(getComputedStyle(table).marginBottom) - 1;
        const rowsPerRoom = new Map();
        rows.forEach((row) => rowsPerRoom.set(row.dataset.appartment, (rowsPerRoom.get(row.dataset.appartment) || 0) + 1));
        const roomCount = rowsPerRoom.size;
        if (!(free > 0) || roomCount === 0) {
            return;
        }
        const perRoom = free / roomCount;
        const fillShare = isWeekLayout() ? 1 : Math.min(1, Math.max(0, (roomCount - 2) / 3));
        // Rounded down: fractional heights add up past the container and bring back a scrollbar.
        // The bars grow by the same factor as their row, so they keep their proportions.
        rows.forEach((row) => {
            const height = row.getBoundingClientRect().height;
            const fillHeight = height + perRoom / rowsPerRoom.get(row.dataset.appartment);
            const cappedHeight = Math.min(fillHeight, height * 2);
            const stretched = Math.floor(fillShare === 1
                ? fillHeight
                : cappedHeight + (fillHeight - cappedHeight) * fillShare);
            row.style.height = `${stretched}px`;
            if (barHeight) {
                row.style.setProperty('--week-bar-height', `${Math.floor(barHeight * stretched / height)}px`);
            }
        });
    }

    handleResize() {
        this.initStickyTables();
        this.initFit();
    }

    initTableInteractions() {
        this.popovers?.init();
        this.initReservationDragAndDrop();
        this.initCellSelection();
    }

    /** Reservations can be moved by dragging them (users who may edit only) */
    initReservationDragAndDrop() {
        this.detachReservationMove?.();
        this.detachReservationMove = null;
        const table = document.querySelector('.table-reservation');
        if (!this.canSelectValue || !table) {
            return;
        }
        this.detachReservationMove = attachReservationMove(table, {
            onDragEnd: () => {
                // Suppress only the synthetic click immediately following this
                // drag; regular clicks must keep opening the details modal.
                this.suppressReservationClick = true;
                window.setTimeout(() => { this.suppressReservationClick = false; }, 100);
            },
            onMove: (move) => this.moveReservation(table, move),
        });
    }

    /** Asks the server to move the reservation; resolves true when it moved */
    async moveReservation(table, { reservation, apartmentId, startDate }) {
        let response = null;
        try {
            response = await send(reservation.dataset.moveUrl, {
                method: 'POST',
                data: { apartmentId, startDate, _token: table.dataset.reservationMoveToken },
            });
        } catch (_) { /* reported below like a failed answer */ }

        if (response?.ok) {
            const result = await response.json().catch(() => ({}));
            this.showTableAlert(result.message || this.translate('reservation.move.success'), 'success');
            // Let the server rebuild all colspans and occupancy subrows
            // instead of attempting to move the table cell manually.
            this.getNewTable();
            return true;
        }
        // The endpoint uses 409 for date/room collisions and 422 when the target room has too few beds
        const status = response?.status;
        const key = status === 409 ? 'reservation.flash.update.conflict'
            : (status === 422 ? 'reservation.move.capacity' : 'reservation.move.error');
        this.showTableAlert(this.translate(key), status === 409 || status === 422 ? 'warning' : 'danger');
        return false;
    }

    /** Replace the current page-level feedback with one dismissible alert. */
    showTableAlert(message, type = 'info') {
        const container = document.getElementById('flash-message-container');
        if (!container) {
            return;
        }

        const column = document.createElement('div');
        column.className = 'col-12';
        const alert = document.createElement('div');
        alert.className = `alert alert-${type} alert-dismissible fade show`;
        alert.setAttribute('role', 'alert');
        alert.append(document.createTextNode(message));
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn-close';
        close.dataset.bsDismiss = 'alert';
        close.setAttribute('aria-label', 'Close');
        alert.append(close);
        column.append(alert);
        container.replaceChildren(column);
    }

    /** Free days of the table or the annual calendar become selectable for a new reservation */
    initCellSelection() {
        this.detachCellSelection?.();
        this.detachCellSelection = null;
        if (!this.canSelectValue) {
            return;
        }
        const table = document.querySelector('.table-reservation');
        const calendar = document.querySelector('[data-reservations-yearly="true"]');
        if (!table && !calendar) {
            return;
        }
        const yearly = !table;
        this.detachCellSelection = attachCellSelection(table || calendar, {
            yearly,
            onSelect: (apartments) => {
                if (yearly) {
                    const [{ id, from, end }] = apartments;
                    this.selectableAddAppartmentToSelection(id, from, end);
                } else {
                    this.selectableAddMultipleAppartmentsToSelection(apartments);
                }
                setModalTitle(this.translate('nav.reservation.add'));
                modalCenter().toggle();
            },
        });
    }


    // ----- modal helpers -----

    selectReservatioForInvoice(id, url = null) {
        const targetUrl = url || this.getContextValue('reservationsSelectInvoiceUrl');
        if (!targetUrl) {
            return false;
        }
        httpRequest({
            url: targetUrl,
            method: 'POST',
            data: { reservationid: id, createNewInvoice: 'true' },
            target: this.modalContent,
            onSuccess: (data) => {
                if (this.modalContent) {
                    this.modalContent.innerHTML = data;
                }
                this.toggleDisplayTableRows();
            }
        });
        return false;
    }

    selectAppartment(createNewReservation, url = null) {
        const targetUrl = url || this.element.dataset.reservationsSelectAppartmentUrl || this.tableFilter?.dataset.reservationsSelectAppartmentUrl;
        if (!targetUrl) {
            return false;
        }
        setModalTitle(this.translate('nav.reservation.add'));
        const data = httpSerializeSelectors(['#objects']) + '&createNewReservation=' + createNewReservation;
        httpRequest({
            url: targetUrl,
            method: 'GET',
            data,
            target: this.modalContent
        });
        return false;
    }

    /** The plan's conflict button shows the count of the conflicts dialog's list, gone at 0 */
    showConflictCount({ detail }) {
        const button = document.querySelector('[data-conflict-button]');
        const badge = button?.querySelector('[data-conflict-count-badge]');
        if (!badge) {
            return;
        }
        badge.textContent = String(detail.count);
        button.classList.toggle('d-none', detail.count < 1);
    }

    updateReservationStatusAction(event) {
        const select = event.currentTarget;
        const url = select.dataset.url;
        const token = select.dataset.token;
        if (!url || !token) {
            return;
        }
        select.disabled = true;
        httpRequest({
            url,
            method: 'POST',
            loader: false,
            data: { status: select.value, _token: token },
            onComplete: () => {
                select.disabled = false;
            }
        });
    }

    selectableAddAppartmentToSelection(id, start, end, url = null) {
        const targetUrl = url || this.addAppartmentSelectableUrl || document.getElementById('reservation-period')?.dataset.addAppartmentSelectableUrl;
        const data = 'appartmentid=' + id + '&from=' + start + '&end=' + end + '&createNewReservation=true';
        if (!targetUrl) {
            return false;
        }
        httpRequest({
            url: targetUrl,
            method: 'POST',
            data,
            target: this.modalContent
        });
        return false;
    }

    selectableAddMultipleAppartmentsToSelection(apartments, url = null) {
        const targetUrl = url || this.addAppartmentSelectableUrl || document.getElementById('reservation-period')?.dataset.addAppartmentSelectableUrl;
        if (!targetUrl) {
            return false;
        }
        const params = new URLSearchParams();
        params.append('createNewReservation', 'true');
        apartments.forEach((apt, idx) => {
            params.append('apartments[' + idx + '][id]', apt.id);
            params.append('apartments[' + idx + '][from]', apt.from);
            params.append('apartments[' + idx + '][end]', apt.end);
        });
        httpRequest({
            url: targetUrl,
            method: 'POST',
            data: params.toString(),
            target: this.modalContent
        });
        return false;
    }

    getCustomers(page, mode, tab, appartmentId) {
        const customersContainer = document.getElementById('customers');
        const url = mode === 'edit'
            ? customersContainer?.dataset.customersEditUrl
            : customersContainer?.dataset.customersUrl;
        if (!url) {
            return false;
        }
        const safeTab = tab || '';
        document.querySelectorAll('#customer-selection .btn-primary').forEach((button) => button.classList.add('d-none'));
        const extraParams = customersContainer?.dataset.customersExtraParams || '';
        httpRequest({
            url,
            method: 'POST',
            data: httpSerializeForm('#lastname') + '&tab=' + safeTab + '&page=' + page + '&appartmentId=' + appartmentId + (extraParams ? '&' + extraParams : ''),
            target: document.getElementById('customers'),
            loader: true
        });
        return false;
    }

    getFormForNewCustomer() {
        const container = document.getElementById('customers');
        const url = container?.dataset.customerNewFormUrl;
        if (!url) {
            return false;
        }
        httpRequest({
            url,
            method: 'POST',
            target: document.getElementById('customers'),
            onSuccess: (data) => {
                const customers = document.getElementById('customers');
                if (customers) {
                    customers.innerHTML = data;
                }
                document.querySelectorAll('#customer-selection .btn-primary').forEach((button) => button.classList.remove('d-none'));
            }
        });
        return false;
    }

    getReservation(url, tab, loader=true) {
        const data = {}
        if(tab != null) {
            data.tab = tab;
        }
        
        setModalTitle(this.translate('reservation.details'));
        modalCenter().show();
        httpRequest({
            url,
            method: 'GET',
            data: data,
            loader: loader,
            target: this.modalContent,
        });
    }

    saveEditCustomer(id, form) {
        const formEl = typeof form === 'string' ? document.querySelector(form) : form;
        const url = formEl?.dataset.url || formEl?.action || this.getContextValue('saveEditCustomerUrl');
        if (!url) {
            return false;
        }
        httpRequest({
            url,
            method: 'POST',
            data: httpSerializeForm(formEl),
            target: this.modalContent
        });
        return false;
    }

    

    // ----- utility helpers -----

    attachPaginationLinks() {
        document.querySelectorAll('[data-reservations-pagination]').forEach((wrapper) => {
            if (wrapper.dataset.enhanced) {
                return;
            }
            wrapper.dataset.enhanced = 'true';
            wrapper.addEventListener('click', (event) => {
                const link = event.target.closest('a[data-page]');
                if (!link) {
                    return;
                }
                event.preventDefault();
                const page = link.dataset.page;
                const mode = wrapper.dataset.reservationsPaginationMode;
                const tab = wrapper.dataset.reservationsPaginationTab;
                const appartmentId = wrapper.dataset.reservationsPaginationAppartmentId;
                if (wrapper.dataset.reservationsPagination === 'customers') {
                    this.getCustomers(page, mode, tab, appartmentId);
                }
            });
        });
    }

    getLocalTableSetting(targetFieldName, settingName, type = 'string') {
        const setting = getLocalStorageItem(settingName);
        if (setting !== null && setting.length > 0) {
            if (type === 'checkbox') {
                const targetField = document.querySelector("#table-filter input[type='checkbox'][name='" + targetFieldName + "']");
                if (targetField !== null) {
                    targetField.checked = setting === 'true';
                }
                return;
            }
            let value = setting;
            if (type === 'int') {
                value = parseInt(setting);
                if (isNaN(value)) {
                    return;
                }
            }
            const targetField = document.querySelector("#table-filter select[name='" + targetFieldName + "']");
            if (targetField !== null) {
                targetField.value = value;
            }
        }
    }

    setLocalTableSetting(targetFieldName, settingName, type = 'string') {
        if (type === 'checkbox') {
            const targetField = document.querySelector("#table-filter input[type='checkbox'][name='" + targetFieldName + "']");
            if (targetField === null) {
                return;
            }
            localStorage.setItem(settingName, targetField.checked ? 'true' : 'false');
            return;
        }
        const targetField = document.querySelector("#table-filter select[name='" + targetFieldName + "']");
        if (targetField === null) {
            return;
        }
        let value = targetField.value;
        if (type === 'int') {
            value = parseInt(value);
            if (isNaN(value)) {
                return;
            }
        }
        localStorage.setItem(settingName, value);
    }

    getContextValue(key) {
        if (this.modalContent && this.modalContent.dataset && this.modalContent.dataset[key]) {
            return this.modalContent.dataset[key];
        }
        // A word of the attribute: the preview of a new reservation has a second controller
        const scoped = this.modalContent?.querySelector('[data-controller~="reservations"]');
        if (scoped && scoped.dataset && scoped.dataset[key]) {
            return scoped.dataset[key];
        }
        if (this.element && this.element.dataset && this.element.dataset[key]) {
            return this.element.dataset[key];
        }
        return null;
    }

    translate(key) {
        const translations = this.translations || this.readTranslationsFromDom();
        if (translations && translations[key]) {
            return translations[key];
        }
        return key;
    }

    readTranslationsFromDom() {
        const source = document.querySelector('[data-reservations-translations-value]');
        if (!source) {
            return {};
        }
        const raw = source.dataset.reservationsTranslationsValue;
        if (!raw) {
            return {};
        }
        try {
            return JSON.parse(raw);
        } catch (e) {
            return {};
        }
    }
}
