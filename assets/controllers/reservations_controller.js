import { Controller } from '@hotwired/stimulus';
import { Modal, Popover } from 'bootstrap';
import { onSwipe, horizontalSwipeDirection } from '../js/swipe.js';
import {
    request as httpRequest,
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
import { createSimpleHtmlEditor } from '../js/simple-html-editor.js';
import { modalLoader } from '../js/loader.js';

/* stimulusFetch: 'lazy' */

/** The shared dialog of base.html.twig that the reservation views load their content into. */
function modalCenter() {
    return Modal.getOrCreateInstance(document.getElementById('modalCenter'));
}

/** Whether an existing element takes no room on the page (hidden itself or through a parent). */
function isHidden(element) {
    return !!element && element.getClientRects().length === 0;
}

/** Undoes an inline display: none; an element that a stylesheet keeps hidden is shown as a block. */
function showElement(element) {
    element.style.display = '';
    if (getComputedStyle(element).display === 'none') {
        element.style.display = 'block';
    }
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
        window.lastClickedReservationId = window.lastClickedReservationId || 0;
        window.lastClickedReservationUrl = window.lastClickedReservationUrl || null;

        this.setupTableFilterListeners();
        this.setupCalendarEntryDeleteListener();
        this.applyStoredTableSettings();
        this.initWeekView();
        this.initTapPopoverDismissal();
        this.observeModalContent();
        this.modalElement = document.getElementById('modalCenter');
        this.boundPauseTablePopovers = () => this.setTablePopoversEnabled(false);
        this.boundResumeTablePopovers = () => this.setTablePopoversEnabled(true);
        this.modalElement?.addEventListener('show.bs.modal', this.boundPauseTablePopovers);
        this.modalElement?.addEventListener('hidden.bs.modal', this.boundResumeTablePopovers);
        // A payment status saved in an invoice dialog opened from the plan (invoices controller)
        this.boundInvoiceStatusChanged = () => this.getNewTable();
        document.addEventListener('invoice:status-changed', this.boundInvoiceStatusChanged);
        this.boundResize = this.handleResize.bind(this);
        window.addEventListener('load', this.boundResize);
        window.addEventListener('resize', this.boundResize);
        window.addEventListener('orientationchange', this.boundResize);
        this.afterModalContentChange();
    }

    // ----- bootstrap helpers -----
    disconnect() {
        if (this.isBootstrapper && this.modalContent) {
            delete this.modalContent.reservationsBootstrapped;
            this.isBootstrapper = false;
        }
        this.modalObserver?.disconnect();
        this.weekViewAbort?.abort();
        this.tapPopoverAbort?.abort();
        if (this.boundResize) {
            window.removeEventListener('load', this.boundResize);
            window.removeEventListener('resize', this.boundResize);
            window.removeEventListener('orientationchange', this.boundResize);
        }

        if (this.boundPauseTablePopovers) {
            this.modalElement?.removeEventListener('show.bs.modal', this.boundPauseTablePopovers);
            this.modalElement?.removeEventListener('hidden.bs.modal', this.boundResumeTablePopovers);
        }
        if (this.boundInvoiceStatusChanged) {
            document.removeEventListener('invoice:status-changed', this.boundInvoiceStatusChanged);
        }

        if (this.simpleEditor) {
            this.simpleEditor.destroy();
            this.simpleEditor = null;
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

    /**
     * Day-header popover content is injected into document.body by
     * Bootstrap each time the popover opens, so the delete triggers inside
     * it don't exist yet when the page (or a re-rendered table) is wired
     * up. Hook them on shown.bs.popover instead - the event bubbles, so one
     * delegated listener covers every current and future day popover - and
     * dispose them again on hide so the instances don't outlive their
     * (removed) elements.
     */
    setupCalendarEntryDeleteListener() {
        if (document._calendarEntryDeleteBound) {
            return;
        }
        document._calendarEntryDeleteBound = true;

        document.addEventListener('shown.bs.popover', (event) => {
            const tip = this.popoverTipFor(event.target);
            if (!tip) {
                return;
            }
            tip.querySelectorAll('.js-calendar-entry-delete').forEach((trigger) => {
                enableDeletePopover({
                    root: trigger,
                    onSuccess: (deleteTrigger) => this.afterCalendarEntryDeleted(deleteTrigger),
                });
            });
        });

        document.addEventListener('hide.bs.popover', (event) => {
            const tip = this.popoverTipFor(event.target);
            if (!tip) {
                return;
            }
            tip.querySelectorAll('.js-calendar-entry-delete').forEach((trigger) => {
                Popover.getInstance(trigger)?.dispose();
            });
        });
    }

    /** The details dialog's delete button: once confirmed, close the dialog and refresh the table in place. */
    enableReservationDeletePopover() {
        const trigger = this.modalContent?.querySelector('[data-reservation-delete]');
        if (trigger) {
            enableDeletePopover({ root: trigger, onSuccess: (_trigger, data) => this.afterReservationDeleted(data) });
        }
    }

    /** Deleting a document of the conversations tab: once confirmed, reload the tab. */
    enableCorrespondenceDeletePopovers() {
        this.modalContent?.querySelectorAll('[data-correspondence-delete]').forEach((trigger) => {
            enableDeletePopover({
                root: trigger,
                onSuccess: (_trigger, data) => {
                    if (!this.showFeedback(data)) {
                        this.getReservation(window.lastClickedReservationUrl, 'correspondence');
                    }
                },
            });
        });
    }

    afterReservationDeleted(data) {
        let result = {};
        try { result = JSON.parse(data); } catch (_) { /* no message to show */ }
        modalCenter().hide();
        if (result.message) {
            this.showTableAlert(result.message, result.type || 'info');
        }
        this.getNewTable();
    }

    /**
     * Re-arms the calendar-entry delete popover inside the modal with a
     * handler that closes the modal and reloads just the table - the plain
     * enableDeletePopover() above leaves it at its default, a full page
     * reload.
     */
    enableCalendarEntryDeleteInModal() {
        this.modalContent?.querySelectorAll('.js-calendar-entry-delete').forEach((trigger) => {
            enableDeletePopover({
                root: trigger,
                onSuccess: () => {
                    modalCenter().hide();
                    this.getNewTable();
                },
            });
        });
    }

    /** Whether $candidateTip is a popover whose own trigger sits inside $tip. */
    isTipOfTriggerWithin(candidateTip, tip) {
        if (!candidateTip || candidateTip === tip) {
            return false;
        }
        const owner = document.querySelector(`[aria-describedby="${candidateTip.id}"]`);

        return owner ? tip.contains(owner) : false;
    }

    /** The rendered popover element belonging to a day-header trigger, if open. */
    popoverTipFor(trigger) {
        if (!(trigger instanceof Element) || !trigger.classList.contains('calendar-info')) {
            return null;
        }

        return document.getElementById(trigger.getAttribute('aria-describedby') || '');
    }

    /**
     * Closes both the delete confirmation and the day popover it was opened
     * from - the table is about to be re-rendered, which would otherwise
     * leave both stranded in the body, anchored to a removed cell.
     */
    afterCalendarEntryDeleted(deleteTrigger) {
        Popover.getInstance(deleteTrigger)?.hide();

        const dayTip = deleteTrigger.closest('.popover');
        if (dayTip) {
            const dayTrigger = document.querySelector(`[aria-describedby="${dayTip.id}"]`);
            Popover.getInstance(dayTrigger)?.hide();
        }

        this.getNewTable();
    }

    applyStoredTableSettings() {
        if (!this.tableFilter || !this.tableSettingsUrl) {
            return;
        }
        this.restoreWeekViewState();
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
        this.enablePriceOptionsMisc();
        this.initHtmlEditor();
        this.attachCustomerSearchInputs();
        this.attachPaginationLinks();
        this.updateConflictBadgeFromModal();
        this.refreshTableAfterBlockChange();
        this.initBlockRoomPicker();
        enableDeletePopover();
        this.enableReservationDeletePopover();
        this.enableCorrespondenceDeletePopovers();
        this.enableCalendarEntryDeleteInModal();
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

    openConflictsAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (!url) return;
        this.conflictsUrl = url;
        if (this.modalContent) {
            this.modalContent.dataset.conflictsUrl = url;
        }
        setModalTitle(this.translate('reservation.conflict.title'));
        this.loadConflictsModal();
    }

    resolveConflictAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (!url) return;
        httpRequest({
            url,
            method: 'POST',
            target: this.modalContent,
            loader: false,
            onSuccess: (data) => {
                if (this.showFeedback(data)) {
                    return;
                }
                this.loadConflictsModal();
                this.getNewTable();
            }
        });
    }

    openCalendarReminderAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (!url) return;
        this.calendarReminderUrl = url;
        if (this.modalContent) {
            this.modalContent.dataset.calendarReminderUrl = url;
        }
        setModalTitle(this.translate('reservation.calendar_reminder.title'));
        this.loadCalendarReminderModal();
    }

    confirmCalendarReminderAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (!url) return;
        httpRequest({
            url,
            method: 'POST',
            data: { _token: event.currentTarget.dataset.token || '' },
            target: this.modalContent,
            loader: false,
            onSuccess: (data) => {
                if (this.showFeedback(data)) {
                    return;
                }
                this.loadCalendarReminderModal();
                this.getNewTable();
            }
        });
    }

    /** Reopens a confirmed reminder, from the calendar-entry edit modal. */
    unconfirmCalendarEntryAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (!url) return;
        httpRequest({
            url,
            method: 'POST',
            data: { _token: event.currentTarget.dataset.token || '' },
            onSuccess: () => {
                modalCenter().hide();
                this.getNewTable();
            },
        });
    }

    paginateImportReviewAction(event) {
        event.preventDefault();
        const url = event.currentTarget.getAttribute('href');
        if (!url) return;
        this.conflictsUrl = url;
        if (this.modalContent) {
            this.modalContent.dataset.conflictsUrl = url;
        }
        this.loadConflictsModal();
    }

    // Save/delete a calendar entry from the modal opened via initCalendarEntryModal().
    // The delete button overrides the form's action via formaction, so use
    // whichever button actually triggered the submit rather than form.action.
    saveCalendarEntryAction(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const submitter = event.submitter;
        const url = (submitter && submitter.getAttribute('formaction')) || form.action;
        httpRequest({
            url,
            method: 'POST',
            data: httpSerializeForm(form),
            target: this.modalContent,
            onSuccess: (data) => {
                if (data && data.trim().length > 0) {
                    this.modalContent.innerHTML = data;
                    return;
                }
                modalCenter().hide();
                this.getNewTable();
            }
        });
    }

    selectAppartmentAction(event) {
        if (event) {
            event.preventDefault();
        }
        const createNew = event?.currentTarget?.dataset.reservationsCreateNew === 'true';
        const url = event?.currentTarget?.dataset.url;
        this.selectAppartment(createNew, url);
    }

    openBlockFormAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (!url) return;
        setModalTitle(this.translate('roomblock.title'));
        modalCenter().show();
        httpRequest({
            url,
            method: 'GET',
            target: this.modalContent,
        });
    }

    openBlockListAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (!url) return;
        setModalTitle(this.translate('roomblock.list.title'));
        modalCenter().show();
        httpRequest({
            url,
            method: 'GET',
            target: this.modalContent,
        });
    }

    openBlockAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (!url) return;
        setModalTitle(this.translate('roomblock.title'));
        modalCenter().show();
        httpRequest({
            url,
            method: 'GET',
            target: this.modalContent,
        });
    }

    // Reload the block list with the current year/month/subsidiary filter (stays in the modal).
    reloadBlockListAction(event) {
        const form = event.target.closest('[data-block-list-filter]');
        if (!form) return;
        const url = form.dataset.url;
        if (!url) return;
        httpRequest({
            url,
            method: 'GET',
            data: httpSerializeForm(form),
            target: this.modalContent,
            loader: false,
        });
    }

    toggleBlockSelect(event) {
        this._syncBlockBulkState(event.target.closest('.modal-body'));
    }

    toggleAllBlockSelect(event) {
        const scope = event.target.closest('.modal-body');
        if (!scope) return;
        scope.querySelectorAll('[data-block-select]').forEach((cb) => { cb.checked = event.target.checked; });
        this._syncBlockBulkState(scope);
    }

    askBulkDeleteBlocks(event) {
        const bar = event.target.closest('[data-block-bulk-bar]');
        if (!bar) return;
        bar.querySelector('[data-block-bulk-delete]')?.classList.add('d-none');
        const confirm = bar.querySelector('[data-block-bulk-confirm]');
        confirm?.classList.remove('d-none');
        confirm?.classList.add('d-inline-flex');
    }

    cancelBulkDeleteBlocks(event) {
        const bar = event.target.closest('[data-block-bulk-bar]');
        this._resetBulkDeleteConfirm(bar);
    }

    bulkDeleteBlocksAction(event) {
        const bar = event.target.closest('[data-block-bulk-bar]');
        const scope = event.target.closest('.modal-body');
        if (!bar || !scope) return;
        const url = bar.dataset.url;
        const ids = Array.from(scope.querySelectorAll('[data-block-select]:checked')).map((cb) => cb.value);
        if (!url || ids.length === 0) {
            this._resetBulkDeleteConfirm(bar);
            return;
        }
        const params = new URLSearchParams();
        params.append('_token', bar.querySelector('[data-block-bulk-token]')?.value || '');
        ids.forEach((id) => params.append('ids[]', id));
        httpRequest({
            url,
            method: 'POST',
            data: params.toString(),
            target: this.modalContent,
            loader: false,
        });
    }

    _resetBulkDeleteConfirm(bar) {
        if (!bar) return;
        const confirm = bar.querySelector('[data-block-bulk-confirm]');
        confirm?.classList.add('d-none');
        confirm?.classList.remove('d-inline-flex');
        bar.querySelector('[data-block-bulk-delete]')?.classList.remove('d-none');
    }

    _syncBlockBulkState(scope) {
        if (!scope) return;
        const boxes = Array.from(scope.querySelectorAll('[data-block-select]'));
        const selected = boxes.filter((cb) => cb.checked).length;
        const bar = scope.querySelector('[data-block-bulk-bar]');
        if (bar) {
            const count = bar.querySelector('[data-block-bulk-count]');
            if (count) count.textContent = String(selected);
            const btn = bar.querySelector('[data-block-bulk-delete]');
            if (btn) btn.disabled = selected === 0;
            if (selected === 0) this._resetBulkDeleteConfirm(bar);
        }
        const master = scope.querySelector('[data-block-select-all]');
        if (master) {
            master.checked = boxes.length > 0 && selected === boxes.length;
            master.indeterminate = selected > 0 && selected < boxes.length;
        }
    }

    // Submit the room-block create form: on success reload the index page
    // (flash + table refresh, like reservation creation); on conflict/validation
    // the server returns the form again, which we render back into the modal.
    submitBlockFormAction(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        if (!form) {
            return;
        }
        const url = form.dataset.url || form.getAttribute('action');
        httpRequest({
            url,
            method: form.method || 'POST',
            data: httpSerializeForm(form),
            target: this.modalContent,
            loader: false,
            onSuccess: (data) => {
                if (data && data.trim().length > 0) {
                    if (this.modalContent) {
                        this.modalContent.innerHTML = data;
                    }
                    return;
                }
                window.location.href = this.startUrl || '/';
            }
        });
    }

    filterBlockRooms(event) {
        const query = event.target.value.trim().toLowerCase();
        const picker = event.target.closest('[data-block-room-picker]');
        if (!picker) return;
        picker.querySelectorAll('[data-block-room-item]').forEach((item) => {
            const haystack = item.dataset.search || '';
            const match = query === '' || haystack.includes(query);
            item.classList.toggle('d-none', !match);
        });
        // hide subsidiary groups that have no visible rooms left
        picker.querySelectorAll('[data-block-subsidiary-group]').forEach((group) => {
            const hasVisible = group.querySelector('[data-block-room-item]:not(.d-none)') !== null;
            group.classList.toggle('d-none', !hasVisible);
        });
    }

    toggleAllBlockRooms(event) {
        const picker = event.target.closest('[data-block-room-picker]');
        if (!picker) return;
        this._setBlockCheckboxes(this._visibleBlockCheckboxes(picker), event.target.checked);
        this._syncBlockRoomState(picker);
    }

    toggleSubsidiaryBlockRooms(event) {
        const picker = event.target.closest('[data-block-room-picker]');
        if (!picker) return;
        const subId = event.target.dataset.blockSubsidiaryToggle;
        const boxes = this._visibleBlockCheckboxes(picker)
            .filter((cb) => cb.dataset.blockSubsidiary === subId);
        this._setBlockCheckboxes(boxes, event.target.checked);
        this._syncBlockRoomState(picker);
    }

    syncBlockRoomSelection(event) {
        const picker = event.target.closest('[data-block-room-picker]');
        if (picker) this._syncBlockRoomState(picker);
    }

    _visibleBlockCheckboxes(picker) {
        return Array.from(picker.querySelectorAll('[data-block-room-checkbox]'))
            .filter((cb) => !cb.closest('[data-block-room-item]').classList.contains('d-none'));
    }

    _setBlockCheckboxes(boxes, checked) {
        boxes.forEach((cb) => { cb.checked = checked; });
    }

    // Keep master/subsidiary checkboxes and the selected-count badge in sync.
    _syncBlockRoomState(picker) {
        const allBoxes = Array.from(picker.querySelectorAll('[data-block-room-checkbox]'));
        const selected = allBoxes.filter((cb) => cb.checked).length;
        const badge = picker.querySelector('[data-block-selected-count]');
        if (badge) badge.textContent = String(selected);

        const master = picker.querySelector('[data-block-room-all]');
        if (master) {
            const visible = this._visibleBlockCheckboxes(picker);
            const visibleChecked = visible.filter((cb) => cb.checked).length;
            master.checked = visible.length > 0 && visibleChecked === visible.length;
            master.indeterminate = visibleChecked > 0 && visibleChecked < visible.length;
        }

        picker.querySelectorAll('[data-block-subsidiary-toggle]').forEach((toggle) => {
            const subId = toggle.dataset.blockSubsidiaryToggle;
            const subBoxes = allBoxes.filter((cb) => cb.dataset.blockSubsidiary === subId);
            const subChecked = subBoxes.filter((cb) => cb.checked).length;
            toggle.checked = subBoxes.length > 0 && subChecked === subBoxes.length;
            toggle.indeterminate = subChecked > 0 && subChecked < subBoxes.length;
        });
    }

    reservationPreviewAction(event) {
        event.preventDefault();
        const customerId = event.currentTarget.dataset.customerId || null;
        const tab = event.currentTarget.dataset.tab || null;
        this.getReservationPreview(customerId, tab);
    }

    editCustomerChangeAction(event) {
        event.preventDefault();
        const customerId = event.currentTarget.dataset.customerId;
        const tab = event.currentTarget.dataset.tab;
        const appartmentId = event.currentTarget.dataset.appartmentId;
        this.editReservationCustomerChange(customerId, tab, appartmentId);
    }

    getCustomersAction(event) {
        event.preventDefault();
        const page = event.currentTarget.dataset.page || 1;
        const mode = event.currentTarget.dataset.mode;
        const tab = event.currentTarget.dataset.tab;
        const appartmentId = event.currentTarget.dataset.appartmentId;
        this.getCustomers(page, mode, tab, appartmentId);
    }

    getFormForNewCustomerAction(event) {
        event.preventDefault();
        this.getFormForNewCustomer();
    }

    submitFormAction(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        if (!form) {
            return;
        }
        const url = form.dataset.url || form.getAttribute('action');
        const targetSelector = form.dataset.target;
        const target = targetSelector ? document.querySelector(targetSelector) : this.modalContent;
        httpRequest({
            url,
            method: form.method || 'POST',
            data: httpSerializeForm(form),
            target
        });
    }

    openReservationAction(event) {
        event.preventDefault();
        // Browsers may emit a click after dragend. Do not open the reservation
        // modal when the user's intention was to move the reservation.
        if (this.suppressReservationClick) {
            this.suppressReservationClick = false;
            return;
        }
        // Touch: the first tap shows the reservation's popover, as hovering does
        // with a mouse; a second tap on the same reservation opens it. Compared
        // by id, because the annual view draws one element per day.
        const bar = event.currentTarget;
        if (!this.isDesktopWeekMode() && bar.matches('.reservation-inner, .reservation-popover')) {
            if (this.tapPopoverReservationId !== bar.dataset.reservationId) {
                this.hideTapPopover();
                Popover.getOrCreateInstance(bar).show();
                this.tapPopoverBar = bar;
                this.tapPopoverReservationId = bar.dataset.reservationId;
                return;
            }
            this.hideTapPopover();
        }
        const tab = event.currentTarget.dataset.tab || null;
        const url = event.currentTarget.dataset.url;
        const reservationId = event.currentTarget.dataset.reservationId || null;
        window.lastClickedReservationUrl = url;
        if (url) {
            this.getReservation(reservationId === 'new' ? reservationId : url, tab);
        }
    }

    /** Touch: closes the popover a first tap on a reservation opened. */
    hideTapPopover() {
        if (this.tapPopoverBar) {
            Popover.getInstance(this.tapPopoverBar)?.hide();
        }
        this.tapPopoverBar = null;
        this.tapPopoverReservationId = null;
    }

    /** Touch: a tap anywhere but on the reservation or its popover closes the popover. */
    initTapPopoverDismissal() {
        this.tapPopoverAbort = new AbortController();
        document.addEventListener('click', (event) => {
            if (!this.tapPopoverBar || event.target.closest('.popover')) {
                // Inside the popover itself a tap may be on a phone link
                return;
            }
            const bar = event.target.closest('.reservation-inner, .reservation-popover');
            if (!bar || bar.dataset.reservationId !== this.tapPopoverReservationId) {
                this.hideTapPopover();
            }
        }, { signal: this.tapPopoverAbort.signal });
    }

    selectCustomerAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (url && this.modalContent) {
            this.modalContent.dataset.selectCustomerUrl = url;
        }
        this.selectCustomer(url);
    }

    createReservationsAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (url && this.modalContent) {
            this.modalContent.dataset.createReservationsUrl = url;
        }
        this.createNewReservations();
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

    toggleAppartmentOptionsAction(event) {
        const appartmentId = event.currentTarget.dataset.appartmentId;
        event.preventDefault();
        this.toggleAppartmentOptions(appartmentId);
    }

    deleteAppartmentAction(event) {
        event.preventDefault();
        const id = event.currentTarget.dataset.appartmentId;
        this.deleteAppartmentFromSelection(id);
    }

    saveAppartmentOptionsAction(event) {
        event.preventDefault();
        const id = event.currentTarget.dataset.appartmentId;
        this.saveAppartmentOptions(id);
    }

    addAppartmentToSelectionAction(event) {
        event.preventDefault();
        const id = event.currentTarget.dataset.appartmentId;
        const url = event.currentTarget.dataset.url;
        if (url && this.modalContent) {
            this.modalContent.dataset.addAppartmentUrl = url;
        }
        this.addAppartmentToSelection(id, url);
    }

    getAvailableAppartmentsAction(event) {
        if (event) {
            event.preventDefault();
        }
        this.getAvailableAppartmentsForPeriod(event?.currentTarget?.dataset.mode);
    }

    toggleReservationEditAppartmentsAction(event) {
        event.preventDefault();
        const id = event.currentTarget.dataset.appartmentId;
        this.toggleReservationEditAppartments(id);
    }

    editUpdateReservationAction(event) {
        event.preventDefault();
        const id = event.currentTarget.dataset.appartmentId;
        this.editUpdateReservation(id, event.currentTarget.closest('.appartment-options'));
    }

    sendEmailAction(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        this.sendEmail(form);
    }

    saveTemplateFileAction(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        this.saveTemplateFile(form);
    }

    exportPDFCorrespondenceAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const id = event.currentTarget.dataset.attachmentId || event.currentTarget.dataset.id;
        this.exportPDFCorrespondence(id, url);
    }

    deleteAttachmentAction(event) {
        event.preventDefault();
        const id = event.currentTarget.dataset.attachmentId;
        const url = event.currentTarget.dataset.url;
        const form = event.currentTarget.closest('form');
        this.deleteAttachment(id, url, form);
    }

    addAttachmentAction(event) {
        event.preventDefault();
        const id = event.currentTarget.dataset.attachmentId;
        const isInvoice = event.currentTarget.dataset.isInvoice === 'true';
        const url = event.currentTarget.dataset.url;
        if (url && this.modalContent) {
            this.modalContent.dataset.addAttachmentUrl = url;
        }
        this.addAsAttachment(id, isInvoice);
    }

    previewTemplateForReservationAction(event) {
        event.preventDefault();
        const id = event.currentTarget.dataset.templateId;
        const url = event.currentTarget.dataset.url;
        const inProcess = event.currentTarget.dataset.inprocess || false;
        this.previewTemplateForReservation(id, inProcess, url);
    }

    saveEditCustomerAction(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        if (!form) {
            return;
        }
        this.saveEditCustomer(null, form);
    }

    editReservationNewCustomerAction(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        const isNew = event.currentTarget.dataset.reservationId === 'new';
        if (!form) {
            return;
        }
        const tab = form.querySelector('#tab')?.value;
        const url = form.dataset.url;
        this.editReservationNewCustomer(url, tab, isNew);
    }

    changeReservationCustomerAction(event) {
        event.preventDefault();
        const reservationId = event.currentTarget.dataset.reservationId;
        const tab = event.currentTarget.dataset.tab;
        const appartmentId = event.currentTarget.dataset.appartmentId;
        const url = event.currentTarget.dataset.url;
        this.changeReservationCustomer(reservationId, tab, appartmentId, url);
    }

    editReservationCustomerEditAction(event) {
        event.preventDefault();
        const customerId = event.currentTarget.dataset.customerId;
        const formSelector = event.currentTarget.dataset.formSelector;
        const url = event.currentTarget.dataset.url;
        const form = formSelector ? document.querySelector(formSelector) : null;
        if (form && url) {
            form.dataset.editUrl = url;
        }
        this.editReservationCustomerEdit(customerId, form);
    }

    editReservationAction(event) {
        event.preventDefault();
        const reservationId = event.currentTarget.dataset.reservationId;
        const url = event.currentTarget.dataset.url;
        this.editReservation(reservationId, url);
    }

    showMailCorrespondenceAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const reservationId = event.currentTarget.dataset.reservationId;
        const correspondenceId = event.currentTarget.dataset.correspondenceId || reservationId;
        this.showMailCorrespondence(correspondenceId, reservationId, url);
    }

    createNewCustomerAction(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        this.createNewCustomer(null, form);
    }

    // ----- table helpers -----

    getNewTable(url = null) {
        // Modal fragments also contain a reservations controller. Always let
        // the controller owning the table filter perform a global table reload,
        // because only that instance carries page permissions such as canSelect.
        // Look the filter up live: document-level listeners registered once
        // (setupCalendarEntryDeleteListener) keep the instance from the first
        // visit, whose filter and table are detached after a Turbo navigation -
        // reloading there would update a table nobody sees.
        const liveTableFilter = document.getElementById('table-filter');
        const tableControllerElement = liveTableFilter?.closest('[data-controller~="reservations"]');
        const tableController = tableControllerElement
            ? this.application.getControllerForElementAndIdentifier(tableControllerElement, 'reservations')
            : null;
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

        httpRequest({
            url: targetUrl,
            method: 'GET',
            data: httpSerializeForm(this.tableFilter),
            target: this.tableContainer,
            loader: false,  // we handle the spinner ourselves
            onSuccess: (data) => {
                if (this.tableContainer) {
                    this.disposeTablePopovers();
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
                // is in place (startTableSwitch)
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

    /**
     * Bootstrap appends popover tips to <body>, outside the table container.
     * Dispose their instances before replacing the table, otherwise those tips
     * lose their trigger and remain as permanent orphan elements in the page.
     */
    disposeTablePopovers() {
        this.tapPopoverBar = null;
        this.tapPopoverReservationId = null;
        clearTimeout(this.hoverPopoverTimer);
        this.hoverPopoverBar = null;
        this.tablePopoverTriggers().forEach((trigger) => {
            const tipId = trigger.getAttribute('aria-describedby');
            const tip = tipId ? document.getElementById(tipId) : null;
            Popover.getInstance(trigger)?.dispose();

            // dispose() normally removes the tip. Keep this fallback for tips
            // created by an older table/controller instance.
            tip?.remove();
        });
    }

    tablePopoverTriggers() {
        if (!this.tableContainer) {
            return [];
        }

        return this.tableContainer.querySelectorAll([
            '[data-bs-toggle="popover"]',
            '.reservation-inner',
            '.reservation-popover',
            '.room-info',
            '.holiday-info',
            '.calendar-info',
        ].join(','));
    }

    /**
     * Keeps the table's popovers out of the way while the dialog is open. On a
     * touch screen a tap shows the hover popover (emulated mouseenter) but never
     * sends the mouseleave, so the popover stayed on top of the dialog the tap
     * opened. Bootstrap shows it from a timeout that runs after the click, too
     * late for a plain hide() - disabling stops that pending show as well.
     */
    setTablePopoversEnabled(enabled) {
        this.tablePopoverTriggers().forEach((trigger) => {
            const instance = Popover.getInstance(trigger);
            if (!instance) {
                return;
            }
            if (enabled) {
                instance.enable();
            } else {
                instance.disable();
                instance.hide();
            }
        });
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
        const intervalValue = parseInt(intervalInput.value, 10);
        // In the week view the input holds whole weeks minus one (the server
        // counts days inclusively), and a step is the whole weeks shown
        const interval = this.isWeekLayout() ? intervalValue + 1 : (!isNaN(intervalValue) && intervalValue > 0 ? intervalValue : 1);
        // Built locally from year, month and day like snapToWeek(): new Date('YYYY-MM-DD')
        // is UTC midnight, which west of UTC falls on the previous local day
        const [year, month, day] = (startInput.value || this.formatDateInputValue(new Date())).split('-').map(Number);
        const currentDate = new Date(year, month - 1, day);
        if (Number.isNaN(currentDate.getTime())) {
            return;
        }
        const offset = direction === 'forward' ? interval : -interval;
        currentDate.setDate(currentDate.getDate() + offset);
        startInput.value = this.formatDateInputValue(currentDate);
        startInput.dispatchEvent(new Event('change', { bubbles: true }));
    }

    // ----- week view -----

    /**
     * Week view of the table, Monday based, with a single header row and the
     * rooms sharing the screen height. It comes in two forms:
     *
     * - On touch screens (no fine pointer) it shows one week.
     * - With a mouse it shows as many whole weeks as fit the width.
     *
     * Each device remembers whether the week view was open and opens it
     * again on the next visit.
     *
     * Both open only from the week icon next to the table and annual view
     * icons and hide navbar and filter row. With a mouse the edge arrows and
     * the arrow keys page by the weeks shown, the close button and Escape end
     * it; on touch screens a sideways swipe pages and swiping up ends it.
     * A sideways swipe also pages the normal view on touch screens.
     *
     * Either way the normal view keeps its own start date and day count.
     */
    initWeekView() {
        const startInput = document.getElementById('start');
        const intervalInput = this.tableFilter?.querySelector('input[name="interval"]');
        if (!startInput || !intervalInput || !this.tableContainer) {
            return;
        }
        this.weekViewEnabled = true;

        this.weekViewAbort = new AbortController();
        const signal = this.weekViewAbort.signal;

        this.tableFilter.querySelector('[data-reservations-week-toggle]')?.addEventListener('click', (event) => {
            event.preventDefault();
            if (this.isDesktopWeekMode()) {
                this.setWeekFit(!this.isWeekFitOn());
            } else {
                this.openSwipeView();
            }
        }, { signal });
        // The table icon means the normal table: it switches the week view off
        this.tableFilter.querySelector('[data-reservations-table-view-link]')?.addEventListener('click', (event) => {
            if (this.isWeekFitOn()) {
                event.preventDefault();
                this.setWeekFit(false);
            }
        }, { signal });
        this.updateWeekToggle();

        // Opened from the annual view (openWeekViewFromYearlyAction)
        let openWeek = false;
        try {
            openWeek = sessionStorage.getItem('reservations-open-week') === 'true';
            sessionStorage.removeItem('reservations-open-week');
        } catch (e) {
            // No storage, nothing was handed over
        }
        // Touch: the week view was still open when the page was last left
        if (!openWeek && !this.isDesktopWeekMode()) {
            openWeek = getLocalStorageItem('reservations-swipe-view') === 'true';
        }
        if (openWeek) {
            if (this.isDesktopWeekMode()) {
                if (!this.isWeekFitOn()) {
                    this.setWeekFit(true);
                }
            } else {
                this.openSwipeView();
            }
        }

        // Keyboard: arrows page, Escape closes the full-screen view - not
        // while typing or in a dialog
        document.addEventListener('keydown', (event) => {
            const typing = event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable]');
            if (!this.isWeekLayout() || typing || document.body.classList.contains('modal-open')) {
                return;
            }
            if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                event.preventDefault();
                this.shiftStartDate(event.key === 'ArrowRight' ? 'forward' : 'backward');
            } else if (event.key === 'Escape') {
                if (this.isWeekFitOn()) {
                    this.setWeekFit(false);
                }
                this.closeSwipeView();
            }
        }, { signal });

        if (this.isDesktopWeekMode()) {
            this.initWeekControls(signal);
            return;
        }
        // Touch: left and right page through the days shown - in the normal
        // view by its day count, in the week view by a week - and swiping up
        // ends the week view. Listening on the persistent container keeps the
        // gestures working across table reloads, which replace its content.
        onSwipe(this.tableContainer, signal, (dx, dy, target, edges) => {
            const direction = horizontalSwipeDirection(dx, dy);
            if (direction) {
                // A table wider than the screen scrolls sideways first; only a
                // swipe on past its edge pages
                if (direction === 'forward' ? edges.right : edges.left) {
                    this.shiftStartDate(direction);
                }
            } else if (Math.abs(dy) >= 50 && Math.abs(dy) >= 1.5 * Math.abs(dx)) {
                // On the header always; elsewhere only once the rooms cannot
                // scroll any further, so a long room list can still be
                // scrolled and swiping on past its end acts
                const up = dy < 0;
                if (!target.closest('thead') && !(up ? edges.bottom : edges.top)) {
                    return;
                }
                if (this.isSwipeViewOpen()) {
                    // Up leaves for the complete normal view; down steps back to where
                    // the third swipe up came from, with navbar and filter row still hidden
                    this.closeSwipeView(up);
                } else {
                    this.stepNormalViewChrome(up);
                }
            }
        }, () => {
            // Taken when the finger goes down: a swipe that scrolls to an
            // edge must not page or close as well
            const scroller = this.tableContainer.querySelector('.js-fit-vh');
            if (!scroller) {
                return { left: true, right: true, top: true, bottom: true };
            }
            return {
                top: scroller.scrollTop <= 1,
                left: scroller.scrollLeft <= 1,
                right: scroller.scrollLeft + scroller.clientWidth >= scroller.scrollWidth - 1,
                bottom: scroller.scrollTop + scroller.clientHeight >= scroller.scrollHeight - 1,
            };
        });
    }

    /**
     * Touch, normal view: swiping up hides the navbar, a second swipe the
     * filter row, so the rooms get the whole screen, and a third opens the
     * week view; swiping down brings navbar and filter row back in reverse order.
     */
    stepNormalViewChrome(hide) {
        const body = document.body.classList;
        if (hide) {
            if (!body.contains('reservations-hide-nav')) {
                body.add('reservations-hide-nav');
            } else if (!body.contains('reservations-hide-filter')) {
                body.add('reservations-hide-filter');
            } else {
                this.openSwipeView();
                return;
            }
        } else if (body.contains('reservations-hide-filter')) {
            body.remove('reservations-hide-filter');
        } else {
            body.remove('reservations-hide-nav');
        }
        // The rooms take over the freed height
        this.handleResize();
    }

    /** Desktop: edge arrows and close button that show while the mouse moves. */
    initWeekControls(signal) {
        const controls = document.querySelector('[data-reservations-week-controls]');
        controls?.querySelectorAll('[data-reservations-week-page]').forEach((button) => {
            button.addEventListener('click', () => this.shiftStartDate(button.dataset.reservationsWeekPage), { signal });
        });
        controls?.querySelector('[data-reservations-week-close]')?.addEventListener('click', () => this.setWeekFit(false), { signal });

        let hideTimer = null;
        let lastX = null;
        let lastY = null;
        document.addEventListener('mousemove', (event) => {
            if (!this.isWeekFitOn()) {
                return;
            }
            // Chromium also sends mousemove without any movement whenever the
            // page changes under a resting pointer - a table reload, a popover,
            // the buttons fading in - which kept the buttons from ever hiding
            if (event.screenX === lastX && event.screenY === lastY) {
                return;
            }
            lastX = event.screenX;
            lastY = event.screenY;
            document.body.classList.add('reservations-week-pointer');
            clearTimeout(hideTimer);
            // Stay visible while the pointer rests on one of the buttons
            if (!event.target.closest?.('[data-reservations-week-controls]')) {
                hideTimer = setTimeout(() => document.body.classList.remove('reservations-week-pointer'), 2000);
            }
        }, { signal });
    }

    /** A mouse: the week view fits several weeks and is remembered. */
    isDesktopWeekMode() {
        return window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    }

    /** Either form of the week view is showing. */
    isWeekLayout() {
        return document.body.classList.contains('reservations-week-layout');
    }

    isSwipeViewOpen() {
        return document.body.classList.contains('reservations-week-focus');
    }

    isWeekFitOn() {
        return document.body.classList.contains('reservations-week-fit');
    }

    /**
     * Runs before the first table load. Brings back the normal view's day
     * count if the page was left from the touch week view, and switches the
     * remembered desktop week view on again.
     */
    restoreWeekViewState() {
        const intervalInput = this.tableFilter?.querySelector('input[name="interval"]');
        if (!intervalInput) {
            return;
        }
        const before = getLocalStorageItem('reservations-interval-before-week');
        if (before) {
            intervalInput.value = before;
            localStorage.removeItem('reservations-interval-before-week');
        }
        const beforeFit = getLocalStorageItem('reservations-interval-before-fit');
        if (beforeFit && getLocalStorageItem('reservations-week-fit') !== 'true') {
            // Week view left from the annual view (leaveWeekViewFromYearlyAction)
            intervalInput.value = beforeFit;
            localStorage.removeItem('reservations-interval-before-fit');
        }
        if (this.isDesktopWeekMode() && getLocalStorageItem('reservations-week-fit') === 'true') {
            this.applyWeekFitClasses(true);
            // Last fitted span; the first table load corrects it if the window changed
            const weeks = parseInt(getLocalStorageItem('reservations-week-fit-weeks') || '1', 10) || 1;
            this.snapToWeek(weeks);
        }
    }

    openSwipeView() {
        if (this.isSwipeViewOpen()) {
            return;
        }
        const intervalInput = this.tableFilter.querySelector('input[name="interval"]');
        this.intervalBeforeWeek = intervalInput.value;
        // The server keeps the last day count in the session, so leaving the
        // page from the touch week view would bring the normal view back with 7 days
        setLocalStorageItemIfNotExists('reservations-interval-before-week', this.intervalBeforeWeek, true);
        setLocalStorageItemIfNotExists('reservations-swipe-view', 'true', true);
        this.startTableSwitch();
        this.setWeekFocus(true);
        this.snapToWeek(1);
        document.getElementById('start').dispatchEvent(new Event('change', { bubbles: true }));
    }

    /**
     * Back to the normal view at the week last shown, with its own day count; with
     * restoreChrome false, navbar and filter row stay hidden if swiping had hidden them.
     */
    closeSwipeView(restoreChrome = true) {
        if (!this.isSwipeViewOpen()) {
            return;
        }
        this.hideTapPopover();
        this.startTableSwitch();
        // Back to the normal view as a whole, with navbar and filter row
        if (restoreChrome) {
            document.body.classList.remove('reservations-hide-nav', 'reservations-hide-filter');
        }
        this.setWeekFocus(false);
        localStorage.removeItem('reservations-interval-before-week');
        localStorage.removeItem('reservations-swipe-view');
        this.tableFilter.querySelector('input[name="interval"]').value = this.intervalBeforeWeek;
        document.getElementById('start').dispatchEvent(new Event('change', { bubbles: true }));
    }

    /**
     * Hides the table while the view switches, so the old table does not flash up in the
     * new layout before the new one has loaded; the table request's onComplete shows it again.
     */
    startTableSwitch() {
        document.body.classList.add('reservations-table-switching');
    }

    /** Desktop: switches the fitted multi-week view on or off and remembers it. */
    setWeekFit(enabled) {
        this.startTableSwitch();
        const intervalInput = this.tableFilter.querySelector('input[name="interval"]');
        if (enabled) {
            setLocalStorageItemIfNotExists('reservations-interval-before-fit', intervalInput.value, true);
            setLocalStorageItemIfNotExists('reservations-week-fit', 'true', true);
            this.applyWeekFitClasses(true);
            this.snapToWeek(this.fittingWeeks());
        } else {
            localStorage.removeItem('reservations-week-fit');
            this.applyWeekFitClasses(false);
            document.body.classList.remove('reservations-week-pointer');
            intervalInput.value = getLocalStorageItem('reservations-interval-before-fit') || intervalInput.value;
            localStorage.removeItem('reservations-interval-before-fit');
        }
        this.handleResize();
        document.getElementById('start').dispatchEvent(new Event('change', { bubbles: true }));
    }

    applyWeekFitClasses(enabled) {
        document.body.classList.toggle('reservations-week-fit', enabled);
        document.body.classList.toggle('reservations-week-layout', enabled || this.isSwipeViewOpen());
        const intervalInput = this.tableFilter.querySelector('input[name="interval"]');
        // The span follows the window width; typing a day count would be undone
        intervalInput.readOnly = enabled;
        this.updateWeekToggle();
    }

    /** Marks either the week or the table button of the view switch as the current view. */
    updateWeekToggle() {
        const toggle = this.tableFilter?.querySelector('[data-reservations-week-toggle]');
        if (toggle) {
            const on = this.isWeekFitOn();
            toggle.classList.toggle('active', on);
            toggle.setAttribute('aria-pressed', on ? 'true' : 'false');
            this.tableFilter.querySelector('[data-reservations-table-view-link]')?.classList.toggle('active', !on);
        }
    }

    /** Annual view: the table icon leads to the normal table, not a remembered week view. */
    leaveWeekViewFromYearlyAction() {
        try {
            localStorage.removeItem('reservations-week-fit');
            localStorage.removeItem('reservations-swipe-view');
        } catch (e) {
            // Without storage there is no remembered week view either
        }
    }

    /** Annual view: switches to the table view and opens the week view there. */
    openWeekViewFromYearlyAction() {
        try {
            sessionStorage.setItem('reservations-open-week', 'true');
        } catch (e) {
            // Without storage the link still opens the table view
        }
    }

    /**
     * Desktop: how many whole weeks fit the table width with every weekday
     * written out in full above its date, measured in the header's own font.
     */
    fittingWeeks() {
        const table = document.getElementById('reservation-table');
        const scroller = table?.closest('.js-fit-vh');
        const probe = table?.querySelector('thead tr.table-days-compact th[data-day]');
        if (!scroller || !probe) {
            return 1;
        }
        const nameColumn = table.querySelector('thead tr.table-days-compact th')?.getBoundingClientRect().width
            || table.querySelector('col.reservation-name-col')?.getBoundingClientRect().width || 0;
        const style = getComputedStyle(probe);
        const context = document.createElement('canvas').getContext('2d');
        context.font = `bold ${style.fontSize} ${style.fontFamily}`;
        const labels = Array.from(table.querySelectorAll('thead tr.table-days-compact .reservations-weekday'), (span) => span.dataset.long);
        const widest = Math.max(...[...labels, '30.09.'].map((label) => context.measureText(label).width));
        // Text plus the cell's padding and a little air on both sides
        const dayWidth = widest + parseFloat(style.paddingLeft) + parseFloat(style.paddingRight) + 8;
        const weeks = Math.floor((scroller.clientWidth - nameColumn) / (7 * dayWidth));
        // The server allows at most 180 days
        return Math.min(Math.max(weeks, 1), 25);
    }

    /** Desktop: refits the span after a table load or a window resize. */
    refitWeeks() {
        if (!this.isWeekFitOn()) {
            return;
        }
        const weeks = this.fittingWeeks();
        setLocalStorageItemIfNotExists('reservations-week-fit-weeks', String(weeks), true);
        const intervalInput = this.tableFilter.querySelector('input[name="interval"]');
        if (parseInt(intervalInput.value, 10) !== weeks * 7 - 1) {
            this.snapToWeek(weeks);
            document.getElementById('start').dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    /** Moves the start date back to Monday and sets the span to whole weeks. */
    snapToWeek(weeks) {
        const startInput = document.getElementById('start');
        const intervalInput = this.tableFilter?.querySelector('input[name="interval"]');
        if (!startInput || !intervalInput) {
            return;
        }
        const [year, month, day] = (startInput.value || this.formatDateInputValue(new Date())).split('-').map(Number);
        const date = new Date(year, month - 1, day);
        if (Number.isNaN(date.getTime())) {
            return;
        }
        date.setDate(date.getDate() - ((date.getDay() + 6) % 7));
        startInput.value = this.formatDateInputValue(date);
        // buildDays() counts inclusively: 6 is Monday to Sunday
        intervalInput.value = weeks * 7 - 1;
    }

    setWeekFocus(enabled) {
        if (this.isSwipeViewOpen() === enabled) {
            return;
        }
        document.body.classList.toggle('reservations-week-focus', enabled);
        document.body.classList.toggle('reservations-week-layout', enabled || this.isWeekFitOn());
        // The table's height is fitted to the space below it, which just changed
        this.handleResize();
    }

    formatDateInputValue(date) {
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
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
        if (this.weekViewEnabled) {
            this.compactWeekHeader();
        }
    }

    /**
     * Week view: adds a single-row header - year and calendar week above the
     * room names, then per day the weekday written out above the date
     * (abbreviated where the columns are too narrow, see fitCompactHeader). It is a copy of the
     * date row, so popovers and calendar accents come along; CSS shows it in
     * place of the regular header rows only in the week view.
     */
    compactWeekHeader() {
        const table = document.getElementById('reservation-table');
        const dayRow = table?.querySelector('thead tr.table-days');
        if (!dayRow || table.querySelector('thead tr.table-days-compact')) {
            return;
        }
        // Not .table-days: drag and drop maps days through that row's cells
        const compactRow = dayRow.cloneNode(true);
        compactRow.className = 'table-days-compact';

        // The weekday row carries the translated weekday abbreviations
        const weekdays = new Map(Array.from(
            table.querySelectorAll('#reservation-table-header-weekday th[data-day]'),
            (cell) => [cell.dataset.day, cell.textContent.trim()],
        ));
        const longWeekday = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { weekday: 'long' });
        const dayCells = compactRow.querySelectorAll('th[data-day]');
        dayCells.forEach((cell) => {
            const [year, month, day] = cell.dataset.day.split('-');
            const target = cell.querySelector('a') || cell;
            target.textContent = '';
            const weekday = document.createElement('span');
            weekday.className = 'reservations-weekday';
            weekday.dataset.long = longWeekday.format(new Date(Number(year), Number(month) - 1, Number(day)));
            weekday.dataset.short = weekdays.get(cell.dataset.day) || '';
            weekday.textContent = weekday.dataset.long;
            target.append(weekday, `${day}.${month}.`);
        });
        if (dayCells.length > 0) {
            const weekOf = (cell) => {
                const [y, m, d] = cell.dataset.day.split('-').map(Number);
                return this.isoWeek(new Date(y, m - 1, d));
            };
            const firstWeek = weekOf(dayCells[0]);
            const lastWeek = weekOf(dayCells[dayCells.length - 1]);
            const week = firstWeek === lastWeek ? firstWeek : `${firstWeek}–${lastWeek}`;
            // The year above the calendar week; a span around New Year covers two
            const firstYear = dayCells[0].dataset.day.slice(0, 4);
            const lastYear = dayCells[dayCells.length - 1].dataset.day.slice(0, 4);
            const year = document.createElement('span');
            year.className = 'd-block';
            year.textContent = firstYear === lastYear ? firstYear : `${firstYear}–${lastYear}`;
            compactRow.firstElementChild.replaceChildren(year, `${table.dataset.calendarWeekLabel} ${week}`);
        }
        dayRow.after(compactRow);

        this.initStickyTables();
    }

    /**
     * Writes the weekdays out in full where the columns allow it and falls
     * back to the abbreviations for the whole row where they do not (a phone).
     */
    fitCompactHeader() {
        const row = document.querySelector('#reservation-table thead tr.table-days-compact');
        if (!row || !this.isWeekLayout()) {
            return;
        }
        const labels = row.querySelectorAll('.reservations-weekday');
        labels.forEach((span) => { span.textContent = span.dataset.long; });
        const tooNarrow = Array.from(row.querySelectorAll('th[data-day]')).some((cell) => cell.scrollWidth > cell.clientWidth);
        if (tooNarrow) {
            labels.forEach((span) => { span.textContent = span.dataset.short; });
        }
    }

    isoWeek(date) {
        // The ISO week is the one containing the Thursday of the same week
        const thursday = new Date(date.getFullYear(), date.getMonth(), date.getDate() + 3 - ((date.getDay() + 6) % 7));
        const firstThursday = new Date(thursday.getFullYear(), 0, 4);
        return 1 + Math.round(((thursday - firstThursday) / 86400000 - 3 + ((firstThursday.getDay() + 6) % 7)) / 7);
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
        if (this.weekViewEnabled) {
            this.refitWeeks();
            // Header first: its height decides how much is left for the rooms
            this.fitCompactHeader();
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
        const fillShare = this.isWeekLayout() ? 1 : Math.min(1, Math.max(0, (roomCount - 2) / 3));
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
        this.initPopovers();
        this.initReservationDragAndDrop();
        this.initCellSelection();
    }

    /**
     * Move a reservation while keeping its duration unchanged.
     *
     * The table uses merged cells (colspan) for reservation bars. Therefore a
     * drop target cannot be derived from empty half-day cells alone: the room
     * comes from the row under the pointer and the date from the matching day
     * header. This also permits dropping onto a day covered by the dragged
     * reservation itself, for example to move a long stay by only one day.
     */
    initReservationDragAndDrop() {
        // Read-only users can inspect reservations but must not move them.
        if (!this.canSelectValue) {
            return;
        }

        const table = document.querySelector('.table-reservation');
        if (!table) {
            return;
        }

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
            });

            reservation.addEventListener('dragend', () => {
                // Suppress only the synthetic click immediately following this
                // drag; regular clicks must keep opening the details modal.
                this.suppressReservationClick = true;
                window.setTimeout(() => { this.suppressReservationClick = false; }, 100);
                clearDragState();
            });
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
        });

        tbody.addEventListener('dragleave', (event) => {
            if (!tbody.contains(event.relatedTarget)) {
                dropTarget?.classList.remove('reservation-drop-target');
                dropTarget = null;
            }
        });

        tbody.addEventListener('drop', (event) => {
            const dropInfo = getDropInfo(event);
            if (!draggedReservation || !dropInfo) {
                return;
            }

            event.preventDefault();
            // Do not re-enable the old table's popovers in dragend while the
            // successful move is already scheduling a table replacement.
            keepPopoversDisabled = true;
            const moveUrl = draggedReservation.dataset.moveUrl;
            const token = table.dataset.reservationMoveToken;
            // Keep a stable reference: dragend may clear draggedReservation
            // before the asynchronous request has completed.
            const movingReservation = draggedReservation;
            movingReservation.classList.add('reservation-moving');

            httpRequest({
                url: moveUrl,
                method: 'POST',
                data: {
                    apartmentId: dropInfo.apartmentId,
                    startDate: dropInfo.startDate,
                    _token: token,
                },
                loader: false,
                onSuccess: (data) => {
                    let response = {};
                    try { response = JSON.parse(data); } catch (_) { /* handled by fallback */ }
                    this.showTableAlert(response.message || this.translate('reservation.move.success'), 'success');
                    // Let the server rebuild all colspans and occupancy subrows
                    // instead of attempting to move the table cell manually.
                    this.getNewTable();
                },
                onError: (_message, status) => {
                    keepPopoversDisabled = false;
                    // The endpoint uses 409 for date/room collisions and 422
                    // when the target room has too few beds.
                    const isConflict = status === 409;
                    const isCapacityError = status === 422;
                    this.showTableAlert(
                        this.translate(
                            isConflict
                                ? 'reservation.flash.update.conflict'
                                : (isCapacityError ? 'reservation.move.capacity' : 'reservation.move.error')
                        ),
                        isConflict || isCapacityError ? 'warning' : 'danger'
                    );
                },
                onComplete: () => {
                    movingReservation.classList.remove('reservation-moving');
                    clearDragState();
                },
            });
        });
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

    initPopovers() {
        // Reservation bars of the table (.reservation-inner) and days of the
        // annual view (.reservation-popover): with a mouse the popover stays
        // while the pointer moves onto it, so its phone and e-mail links can be
        // clicked; on touch screens a first tap shows it (openReservationAction).
        // The width follows the longest line, see "Reservation popover" in styles/views/reservations.css
        const bars = '.reservation-inner, .reservation-popover';
        document.querySelectorAll(bars).forEach((bar) => Popover.getOrCreateInstance(bar, {
            placement: 'top', html: true, trigger: 'manual', customClass: 'reservation-bar-popover',
        }));
        if (this.isDesktopWeekMode()) {
            this.initHoverPopovers(this.tableContainer?.querySelectorAll(bars) ?? []);
        }
        document.querySelectorAll('.room-info').forEach((info) => Popover.getOrCreateInstance(info, { html: true }));
        document.querySelectorAll('.holiday-info, .calendar-info').forEach((info) => Popover.getOrCreateInstance(info));

        this.initClickPopoverDismissal();
        this.initCalendarEntryModal();
        this.initPopoverLinkModal();
        this.initPopoverInvoiceStatus();
    }

    /**
     * Mouse: shows a bar's popover on hover and keeps it open while the
     * pointer is on the bar or on the popover itself; it closes shortly after
     * the pointer has left both.
     */
    initHoverPopovers(bars) {
        const scheduleHide = () => {
            clearTimeout(this.hoverPopoverTimer);
            this.hoverPopoverTimer = setTimeout(() => {
                if (this.hoverPopoverBar) {
                    Popover.getInstance(this.hoverPopoverBar)?.hide();
                }
                this.hoverPopoverBar = null;
            }, 200);
        };
        bars.forEach((bar) => {
            bar.addEventListener('mouseenter', () => {
                clearTimeout(this.hoverPopoverTimer);
                if (this.hoverPopoverBar === bar) {
                    return;
                }
                if (this.hoverPopoverBar) {
                    Popover.getInstance(this.hoverPopoverBar)?.hide();
                }
                this.hoverPopoverBar = bar;
                Popover.getInstance(bar)?.show();
            });
            bar.addEventListener('mouseleave', scheduleHide);
            // Hidden from elsewhere too (dialog opens, drag starts): the next
            // hover over this bar must show it again
            bar.addEventListener('hidden.bs.popover', () => {
                if (this.hoverPopoverBar === bar) {
                    this.hoverPopoverBar = null;
                }
            });
            bar.addEventListener('shown.bs.popover', () => {
                const tip = document.getElementById(bar.getAttribute('aria-describedby') || '');
                if (tip && !tip.dataset.hoverBound) {
                    tip.dataset.hoverBound = 'true';
                    tip.addEventListener('mouseenter', () => clearTimeout(this.hoverPopoverTimer));
                    tip.addEventListener('mouseleave', scheduleHide);
                }
            });
        });
    }

    // Calendar-entry edit/create links live inside a Bootstrap popover's
    // floating content, appended to <body> outside this controller's DOM
    // scope - a Stimulus data-action on them wouldn't resolve, and
    // Bootstrap's popover sanitizer strips data-bs-toggle/data-bs-target
    // from the HTML content anyway (only href/class survive). So this is
    // a plain click interceptor, same trick as initClickPopoverDismissal.
    //
    // The document-level guard means this listener is registered only once
    // and outlives any single controller instance (e.g. across a Turbo
    // navigation to another page and back) - so it must never close over
    // `this.modalContent` from whichever instance happened to be connected
    // the first time it ran, since a later navigation can leave that
    // reference pointing at a detached, invisible node while a fresh
    // #modal-content-ajax sits in the live page. Re-resolve it by id on
    // every click instead, or the fetched form silently goes nowhere and
    // the modal just spins forever. this.translate() is fine to keep using
    // the first instance's copy - the translation strings are the same on
    // every page.
    initCalendarEntryModal() {
        if (document._calendarEntryModalBound) {
            return;
        }
        document._calendarEntryModalBound = true;

        document.addEventListener('click', (event) => {
            const trigger = event.target.closest('.js-calendar-entry-link');
            if (!trigger) {
                return;
            }
            event.preventDefault();
            const modalContent = document.getElementById('modal-content-ajax');
            if (!modalContent) {
                return;
            }
            setModalTitle(this.translate('calendar_entry.modal.title'));
            httpRequest({
                url: trigger.getAttribute('href'),
                method: 'GET',
                target: modalContent,
            });
            modalCenter().show();
        });
    }

    // Invoice numbers, arrival/departure times and remarks in a reservation's
    // popover open their existing dialogs. Same plain click interceptor and
    // live modal lookup as initCalendarEntryModal; the dialog title comes from
    // the link's title attribute, which the popover sanitizer keeps.
    // Opening the dialog hides the popover
    // (setTablePopoversEnabled).
    initPopoverLinkModal() {
        if (document._reservationPopoverLinkModalBound) {
            return;
        }
        document._reservationPopoverLinkModalBound = true;

        document.addEventListener('click', (event) => {
            const trigger = event.target.closest('.js-invoice-link, .js-reservation-meta-link');
            if (!trigger) {
                return;
            }
            event.preventDefault();
            const modalContent = document.getElementById('modal-content-ajax');
            if (!modalContent) {
                return;
            }
            setModalTitle(trigger.getAttribute('title') || '');
            httpRequest({
                url: trigger.getAttribute('href'),
                method: 'GET',
                target: modalContent,
            });
            modalCenter().show();
        });
    }

    // Click-triggered popovers (holiday/calendar info) otherwise only close
    // when the trigger cell itself is clicked again. Close them on any click
    // on a link (the popover content links to edit/create a calendar entry)
    // or anywhere outside the popover.
    // The payment status icon after an invoice number in a reservation's popover opens the status
    // menu inside the popover, so the pointer never leaves it. The menu floats below the icon (above
    // it near the bottom of the window) and leaves the popover's size alone; a pick saves at once, its option
    // shows a spinner and then the tick, and the plan reloads shortly after (invoice:status-changed)
    // for the new status and any bar colour a workflow changed. Plain click interceptor like
    // initPopoverLinkModal: the popover content is sanitised HTML outside this controller, and the
    // menu comes from <template id="invoice-status-popover-menu"> (only there with invoice rights).
    initPopoverInvoiceStatus() {
        if (document._reservationPopoverInvoiceStatusBound) {
            return;
        }
        document._reservationPopoverInvoiceStatusBound = true;

        document.addEventListener('click', (event) => {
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
            // A click elsewhere closes an open menu, so it never covers the popover for good
            if (!event.target.closest('.invoice-status-popover-menu')) {
                document.querySelectorAll('.popover .invoice-status-popover-menu').forEach(closeMenu);
            }
        });

        const currentStatus = (trigger) => Number(trigger.className.match(/invoice-status-is-(\d+)/)?.[1]);

        const closeMenu = (menu) => {
            menu.invoiceStatusTrigger?.setAttribute('aria-expanded', 'false');
            menu.remove();
        };

        // Below the icon, or above it where the window ends; kept inside the window sideways.
        // The popover is the positioned parent, so the menu moves with it.
        const placeMenu = (menu, trigger, tip) => {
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
        };

        const markCurrent = (menu, status) => {
            menu.querySelectorAll('.js-invoice-status-option').forEach((option) => {
                const isCurrent = Number(option.dataset.status) === status;
                option.classList.toggle('active', isCurrent);
                option.setAttribute('aria-current', String(isCurrent));
            });
        };

        const toggleInvoiceStatusMenu = (trigger) => {
            const tip = trigger.closest('.popover');
            const template = document.getElementById('invoice-status-popover-menu');
            if (!tip || !template) {
                return;
            }
            const open = tip.querySelector('.invoice-status-popover-menu');
            if (open) {
                closeMenu(open);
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
            markCurrent(menu, currentStatus(trigger));
            // Inside the popover, so the pointer on the menu still counts as on the popover
            tip.append(menu);
            placeMenu(menu, trigger, tip);
            trigger.setAttribute('aria-expanded', 'true');
        };

        const pickInvoiceStatus = (option) => {
            const menu = option.closest('.invoice-status-popover-menu');
            const trigger = menu?.invoiceStatusTrigger;
            const template = document.getElementById('invoice-status-popover-menu');
            const status = Number(option.dataset.status);
            if (!trigger || !template || menu.invoiceStatusSaving || status === currentStatus(trigger)) {
                return;
            }
            menu.invoiceStatusSaving = true;
            const announce = menu.querySelector('[role="status"]');
            menu.querySelectorAll('.js-invoice-status-option').forEach((item) => item.classList.remove('is-failed'));
            option.classList.add('is-saving');
            httpRequest({
                url: trigger.getAttribute('href'),
                method: 'POST',
                data: { 'invoice-status': status, _token: template.dataset.token },
                loader: false,
                onSuccess: () => {
                    trigger.className = trigger.className.replace(/invoice-status-is-\d+/, `invoice-status-is-${status}`);
                    trigger.querySelector('.invoice-status-icon')
                        ?.replaceWith(option.querySelector('.invoice-status-icon').cloneNode(true));
                    markCurrent(menu, status);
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
        };
    }

    initClickPopoverDismissal() {
        if (document._calendarPopoverDismissalBound) {
            return;
        }
        document._calendarPopoverDismissalBound = true;

        document.addEventListener('click', (event) => {
            document.querySelectorAll('.holiday-info, .calendar-info').forEach((trigger) => {
                const instance = Popover.getInstance(trigger);
                if (!instance || trigger.contains(event.target)) {
                    return;
                }

                const tip = document.getElementById(trigger.getAttribute('aria-describedby') || '');
                const clickedInsideTip = tip ? tip.contains(event.target) : false;
                const clickedLink = event.target.closest('a');

                // A delete confirmation opened from inside this popover
                // renders as its own popover in the body, so it is neither
                // inside `tip` nor anything this trigger contains - without
                // this its buttons (plain <a>s) would read as "clicked a
                // link elsewhere" and close the popover underneath them.
                if (tip && this.isTipOfTriggerWithin(event.target.closest('.popover'), tip)) {
                    return;
                }

                if (clickedLink || !clickedInsideTip) {
                    instance.hide();
                }
            });
        });
    }

    initCellSelection() {
        if (!this.canSelectValue) {
            return;
        }

        const table = document.querySelector('.table-reservation');
        const calendar = document.querySelector('[data-reservations-yearly="true"]');
        if (!table && !calendar) {
            return;
        }

        const container = table || calendar;
        const isYearly = !!calendar;
        const cellSelector = isYearly ? '.reservation-yearly-parent' : '.td-empty';
        const isFinePointer = window.matchMedia('(pointer: fine)').matches;

        let startCell = null;
        let endCell = null;
        let dragging = false;
        let selectableCells = [];

        const isBlocked = (cell) => {
            if (isYearly) {
                const res = cell.querySelector('.reservation-yearly');
                return res && !res.classList.contains('month-reservationstartend');
            }
            return false;
        };

        // Get all <tr> rows that contain selectable cells
        const getAllRows = () => Array.from(container.querySelectorAll('tr')).filter(
            (tr) => tr.querySelector(cellSelector)
        );

        const buildCellList = (cell, singleRowOnly = false) => {
            if (!isYearly && !singleRowOnly) {
                // Multi-row: collect cells from all rows
                selectableCells = Array.from(container.querySelectorAll('tbody ' + cellSelector));
            } else if (!isYearly && singleRowOnly) {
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

            // Check for gaps: if the number of half-day cells doesn't match the expected
            // continuous range, there's a reservation/blocked cell in between.
            // Walk from the start cell's position in the full row toward the end,
            // stopping if any cell in between is not a td-empty cell.
            const allTds = Array.from(tr.querySelectorAll('td'));
            const firstEmpty = inRange[0];
            const lastEmpty = inRange[inRange.length - 1];
            const firstIdx = allTds.indexOf(firstEmpty);
            const lastIdx = allTds.indexOf(lastEmpty);
            if (firstIdx === -1 || lastIdx === -1) return inRange;

            // Check that all <td> elements between first and last are td-empty
            for (let i = firstIdx; i <= lastIdx; i++) {
                if (!allTds[i].matches(cellSelector)) {
                    // There's a non-empty cell (reservation/blocked) in between – not valid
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

            if (isYearly) {
                // Yearly view: keep original 1D behavior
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
            const fromRow = from.closest('tr');
            const toRow = target.closest('tr');
            const allRows = getAllRows();
            const fromRowIdx = allRows.indexOf(fromRow);
            const toRowIdx = allRows.indexOf(toRow);
            if (fromRowIdx === -1 || toRowIdx === -1) return [];

            const startRowIdx = Math.min(fromRowIdx, toRowIdx);
            const endRowIdx = Math.max(fromRowIdx, toRowIdx);
            const fromDate = from.dataset.day;
            const toDate = target.dataset.day;

            const allValid = [];
            for (let i = startRowIdx; i <= endRowIdx; i++) {
                const rowValid = getValidRangeForRow(allRows[i], fromDate, toDate);
                allValid.push(...rowValid);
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

        const resetSelection = () => {
            startCell = null;
            endCell = null;
            dragging = false;
            clearHighlights();
            if (table) {
                table.classList.add('table-hover');
            }
        };

        const finishSelection = () => {
            const valid = getValidRect(startCell, endCell || startCell);
            resetSelection();

            if (valid.length === 0) return;

            if (isYearly) {
                const firstDay = valid[0].dataset.day;
                const lastDay = valid[valid.length - 1].dataset.day;
                const apartmentId = calendar.dataset.reservationsApartmentId;
                if (apartmentId && firstDay) {
                    this.selectableAddAppartmentToSelection(apartmentId, firstDay, lastDay || firstDay);
                    setModalTitle(this.translate('nav.reservation.add'));
                    modalCenter().toggle();
                }
                return;
            }

            // Multi-row: group valid cells by apartment
            const byApartment = new Map();
            for (const cell of valid) {
                const aptId = cell.dataset.appartment;
                if (!byApartment.has(aptId)) {
                    byApartment.set(aptId, []);
                }
                byApartment.get(aptId).push(cell);
            }

            // Collect apartment entries: [{id, from, end}]
            const apartments = [];
            for (const [aptId, cells] of byApartment) {
                const days = cells.map((c) => c.dataset.day).sort();
                apartments.push({
                    id: aptId,
                    from: days[0],
                    end: days[days.length - 1]
                });
            }

            if (apartments.length > 0) {
                this.selectableAddMultipleAppartmentsToSelection(apartments);
                setModalTitle(this.translate('nav.reservation.add'));
                modalCenter().toggle();
            }
        };

        // --- Touch: two-tap mode (tap start, tap end) – single row only,
        // or long press and drag across rows ---
        if (!isFinePointer) {
            // Long press and drag, the touch counterpart of click-and-drag. A
            // finger that moves before the press is long enough scrolls as usual.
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
                if (!cell || isBlocked(cell)) return;
                pressStart = { x: touch.clientX, y: touch.clientY };
                pressTimer = setTimeout(() => {
                    pressTimer = null;
                    resetSelection();
                    buildCellList(cell);
                    dragging = true;
                    startCell = cell;
                    endCell = cell;
                    cell.classList.add('ui-selecting');
                    if (table) {
                        table.classList.remove('table-hover');
                    }
                    navigator.vibrate?.(15);
                }, 450);
            }, { passive: true });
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
            }, { passive: false });
            container.addEventListener('touchend', (e) => {
                cancelPress();
                if (!dragging) return;
                // A selection is no swipe: keep it from paging or closing the week view
                e.stopPropagation();
                // Some browsers still send a click after the long press; it
                // must not start a two-tap selection
                suppressClickUntil = Date.now() + 600;
                finishSelection();
            });
            container.addEventListener('touchcancel', () => {
                cancelPress();
                if (dragging) {
                    resetSelection();
                }
            });

            container.addEventListener('click', (e) => {
                if (Date.now() < suppressClickUntil) return;
                const cell = getCellFromPoint(e.clientX, e.clientY);
                if (!cell || isBlocked(cell)) return;

                if (!startCell) {
                    // First tap: set start
                    buildCellList(cell, true);
                    startCell = cell;
                    cell.classList.add('ui-selecting');
                    if (table) {
                        table.classList.remove('table-hover');
                    }
                } else {
                    // Second tap: set end and finish
                    if (selectableCells.includes(cell)) {
                        endCell = cell;
                        highlightRange(startCell, endCell);
                        finishSelection();
                    } else {
                        // Tapped outside valid range → restart with this cell
                        resetSelection();
                        buildCellList(cell, true);
                        startCell = cell;
                        cell.classList.add('ui-selecting');
                        if (table) {
                            table.classList.remove('table-hover');
                        }
                    }
                }
            });
            return;
        }

        // --- Desktop: click-and-drag mode ---
        const onPointerDown = (e) => {
            const cell = getCellFromPoint(e.clientX, e.clientY);
            if (!cell || isBlocked(cell)) return;

            buildCellList(cell);
            dragging = true;
            startCell = cell;
            endCell = cell;
            cell.classList.add('ui-selecting');

            if (table) {
                table.classList.remove('table-hover');
            }

            container.setPointerCapture(e.pointerId);
            e.preventDefault();
        };

        const onPointerMove = (e) => {
            if (!dragging) return;
            const cell = getCellFromPoint(e.clientX, e.clientY);
            if (!cell || !cell.matches(cellSelector)) return;
            endCell = cell;
            highlightRange(startCell, endCell);
        };

        const onPointerUp = (e) => {
            if (!dragging) return;
            try { container.releasePointerCapture(e.pointerId); } catch (_) { /* */ }
            finishSelection();
        };

        const onPointerCancel = (e) => {
            if (!dragging) return;
            try { container.releasePointerCapture(e.pointerId); } catch (_) { /* */ }
            resetSelection();
        };

        container.addEventListener('pointerdown', onPointerDown);
        container.addEventListener('pointermove', onPointerMove);
        container.addEventListener('pointerup', onPointerUp);
        container.addEventListener('pointercancel', onPointerCancel);
        container.style.touchAction = 'none';
        container.addEventListener('selectstart', (e) => { if (dragging) e.preventDefault(); });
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

    selectReservationForTemplateAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const id = event.currentTarget.dataset.reservationId;
        const createNew = event.currentTarget.dataset.createNew === 'true';
        if (!url) return;
        window.lastClickedReservationId = id;
        httpRequest({
            url,
            method: 'POST',
            data: id ? { reservationid: id, createNew: createNew } : { createNew: createNew },
            target: this.modalContent
        });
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

    // ----- conflict helpers -----

    loadConflictsModal() {
        const targetUrl = this.conflictsUrl || this.modalContent?.dataset?.conflictsUrl;
        if (!targetUrl) {
            return;
        }
        httpRequest({
            url: targetUrl,
            method: 'GET',
            target: this.modalContent,
            onSuccess: (data) => {
                if (this.modalContent) {
                    this.modalContent.innerHTML = data;
                }
                this.updateConflictBadgeFromModal();
                enableDeletePopover();
            }
        });
    }

    initBlockRoomPicker() {
        const picker = this.modalContent?.querySelector('[data-block-room-picker]');
        if (picker) {
            this._syncBlockRoomState(picker);
        }
    }

    refreshTableAfterBlockChange() {
        const marker = this.modalContent?.querySelector('[data-blocks-changed]');
        if (!marker) {
            return;
        }
        delete marker.dataset.blocksChanged;
        this.getNewTable();
    }

    updateConflictBadgeFromModal() {
        const badge = document.querySelector('[data-conflict-count-badge]');
        const button = document.querySelector('[data-conflict-button]');
        const countSource = this.modalContent?.querySelector('[data-conflict-count]');
        if (!badge || !button) {
            return;
        }
        if (!countSource || !countSource.dataset || typeof countSource.dataset.conflictCount === 'undefined') {
            return;
        }
        const value = parseInt(countSource.dataset.conflictCount || '0', 10);
        badge.textContent = Number.isNaN(value) ? '0' : String(value);
        if (value > 0) {
            button.classList.remove('d-none');
        } else {
            button.classList.add('d-none');
        }
    }

    loadCalendarReminderModal() {
        const targetUrl = this.calendarReminderUrl || this.modalContent?.dataset?.calendarReminderUrl;
        if (!targetUrl) {
            return;
        }
        httpRequest({
            url: targetUrl,
            method: 'GET',
            target: this.modalContent,
            onSuccess: (data) => {
                if (this.modalContent) {
                    this.modalContent.innerHTML = data;
                }
            }
        });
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

    showFeedback(data, target = null) {
        if (!data || typeof data !== 'string' || data.trim().length === 0) {
            return false;
        }
        const base = target || this.modalContent || document;
        const overlay = base?.querySelector ? base.querySelector('#flash-message-overlay') : null;
        if (!overlay) {
            return false;
        }
        overlay.innerHTML = data;
        return true;
    }

    showRequestError(message, status, target = null) {
        const base = target || this.modalContent || document;
        const overlay = base?.querySelector ? base.querySelector('#flash-message-overlay') : null;
        if (!overlay || !message) {
            return false;
        }

        const row = document.createElement('div');
        row.className = 'row';
        row.dataset.reservationRequestError = 'true';
        const column = document.createElement('div');
        column.className = 'col-md';
        const alert = document.createElement('div');
        alert.className = `alert alert-${status !== null && status >= 500 ? 'danger' : 'warning'} alert-dismissible fade show`;
        alert.setAttribute('role', 'alert');
        const closeButton = document.createElement('button');
        closeButton.type = 'button';
        closeButton.className = 'btn-close';
        closeButton.setAttribute('data-bs-dismiss', 'alert');
        closeButton.setAttribute('aria-label', 'Close');

        alert.append(document.createTextNode(message), closeButton);
        column.append(alert);
        row.append(column);
        overlay.replaceChildren(row);

        return true;
    }

    clearRequestError(target = null) {
        const base = target || this.modalContent || document;
        const overlay = base?.querySelector ? base.querySelector('#flash-message-overlay') : null;
        overlay?.querySelector('[data-reservation-request-error]')?.remove();
    }

    getAvailableAppartmentsForPeriod(mode, url = null) {
        const available = document.getElementById('available-appartments');
        if (available) {
            available.innerHTML = '';
        }
        iniStartOrEndDate('from', 'end', 1);
        if (document.getElementById('from')?.value !== '' && document.getElementById('end')?.value !== '') {
            const form = document.getElementById('reservation-period');
            const targetUrl = url || (mode === 'edit'
                ? form?.dataset.availableEditUrl
                : form?.dataset.availableUrl);
            if (!targetUrl) {
                return false;
            }
            const availableApartments = document.getElementById('available-appartments');
            httpRequest({
                url: targetUrl,
                method: 'POST',
                data: httpSerializeForm('#reservation-period'),
                target: availableApartments,
                onSuccess: (data) => {
                    if (availableApartments) {
                        availableApartments.innerHTML = data;
                    }
                    this.clearRequestError();
                },
                onError: (message, status) => this.showRequestError(message, status)
            });
        }
        return false;
    }

    addAppartmentToSelection(id, url = null) {
        const targetUrl = url || document.getElementById('reservation-period')?.dataset.addAppartmentUrl || this.getContextValue('addAppartmentUrl');
        const content = modalLoader;
        if (!targetUrl) {
            return false;
        }
        let data;
        if (id) {
            data = 'appartmentid=' + id + '&' + httpSerializeForm('#reservation-period') + '&' + httpSerializeForm('#appartment-options-' + id);
        } else {
            data = httpSerializeForm('#reservation-period');
        }
        data = data + '&createNewReservation=false';
        httpRequest({
            url: targetUrl,
            method: 'POST',
            data,
            target: this.modalContent
        });
        return false;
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

    deleteAppartmentFromSelection(id, url = null) {
        const targetUrl = url || document.getElementById('reservation-period')?.dataset.removeAppartmentUrl || this.getContextValue('removeAppartmentUrl');
        if (!targetUrl) {
            return false;
        }
        httpRequest({
            url: targetUrl,
            method: 'POST',
            data: httpSerializeSelectors(['#from', '#end']) + '&appartmentid=' + id + '&createNewReservation=false',
            target: this.modalContent
        });
        return false;
    }

    saveAppartmentOptions(id, url = null) {
        const targetUrl = url || document.getElementById('reservation-period')?.dataset.modifyAppartmentOptionsUrl || this.getContextValue('modifyAppartmentOptionsUrl');
        if (!targetUrl) {
            return false;
        }
        httpRequest({
            url: targetUrl,
            method: 'POST',
            data: (httpSerializeSelectors(['#from', '#end']) + '&' + httpSerializeForm('#appartment-options-' + id) + '&appartmentid=' + id + '&createNewReservation=false'),
            target: this.modalContent
        });
        return false;
    }

    selectCustomer(url = null) {
        const targetUrl = url || document.getElementById('reservation-period')?.dataset.selectCustomerUrl || this.getContextValue('selectCustomerUrl');
        if (!targetUrl) {
            return false;
        }
        const content = modalLoader;
        const message = '<div class="col-md-10 col-md-offset-1">' +
            '<div class="alert alert-danger alert-dismissible fade show" role="alert">' +
            '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>' +
            this.translate('reservation.no.selected.appartments') +
            '</div>' +
            '</div>';

        // Only the room step can lack rooms; the preview's back button comes here as well
        const onRoomStep = document.getElementById('reservation-period') !== null;
        if (onRoomStep && !document.querySelector('#selectedAppartments [data-selected-room]')) {
            this.showFeedback(message);
        } else {
            const roomsCrumb = document.getElementById('breadcrumb-appartments');
            if (roomsCrumb) {
                const link = document.createElement('a');
                link.href = '#';
                roomsCrumb.replaceWith(link);
                link.append(roomsCrumb);
            }
            document.getElementById('breadcrumb-customer')?.classList.remove('d-none');
            httpRequest({
                url: targetUrl,
                method: 'POST',
                data: httpSerializeForm('#reservation-period'),
                target: this.modalContent
            });
        }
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
        const content = modalLoader;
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

    createNewCustomer(url = null, form = null) {
        const formEl = form || document.getElementById('customer-selection');
        const targetUrl = url || formEl?.dataset.url || formEl?.action;
        if (!targetUrl) {
            return false;
        }
        httpRequest({
            url: targetUrl,
            method: 'POST',
            data: httpSerializeForm(formEl),
            target: this.modalContent
        });
        return false;
    }

    getReservationPreview(customerId, tab) {
        const url = this.getContextValue('previewUrl') || document.getElementById('reservation-period')?.dataset.previewUrl;
        if (!url) {
            return false;
        }
        const data = { customerid: customerId ? customerId : '' };
        if (tab !== null) {
            data.tab = tab;
        }
        httpRequest({
            url,
            method: 'POST',
            data: data,
            target: this.modalContent,
            onComplete: () => {
                this.enablePriceOptionsMisc();
            }
        });
        return false;
    }

    toggleAppartmentOptions(id) {
        const elm = document.getElementById('appartment-' + id);
        if (!elm) {
            return false;
        }
        if (elm.classList.contains('d-none')) {
            document.querySelectorAll('.appartment-options').forEach((options) => options.classList.add('d-none'));
            elm.classList.remove('d-none');
        } else {
            elm.classList.add('d-none');
        }
        return false;
    }

    createNewReservations() {
        const url = this.getContextValue('createReservationsUrl');
        if (!url) {
            return false;
        }
        httpRequest({
            url,
            method: 'POST',
            data: httpSerializeSelectors(['#_csrf_token', '#reservation-remark', '#reservation-origin', '#reservation-arrivalTime', '#reservation-departureTime']),
            target: this.modalContent,
            onSuccess: (data) => {
                if (this.showFeedback(data)) {
                    return;
                }
                window.location.href = this.startUrl || '/';
            }
        });
        return false;
    }

    getReservation(url, tab, loader=true) {
        const isNew = url === 'new';
        if (isNew) {
            this.currentReservationUrl = null;
            this.getReservationPreview(null, tab);
            return false;
        }
        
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

    editReservation(id, url = null) {
        let targetUrl = url;
        if (!targetUrl) {
            const template = this.getContextValue('editReservationUrlTemplate') || this.getContextValue('reservationsEditReservationUrlTemplate');
            targetUrl = template && id ? template.replace('placeholder', id) : null;
        }
        if (!targetUrl) {
            return false;
        }
        setModalTitle(this.translate('nav.reservation.edit'));
        httpRequest({
            url: targetUrl,
            method: 'GET',
            data: httpSerializeSelectors(['#objects']),
            target: this.modalContent
        });
        return false;
    }

    changeReservationCustomer(id, tab, appartmentId, url = null) {
        let targetUrl = url;
        if (!targetUrl) {
            const template = this.getContextValue('changeReservationCustomerUrlTemplate');
            targetUrl = template && id ? template.replace('placeholder', id) : null;
        }
        if (!targetUrl) {
            return false;
        }
        httpRequest({
            url: targetUrl,
            method: 'GET',
            data: { tab, appartmentId },
            target: this.modalContent
        });
        return false;
    }

    editReservationNewCustomer(url, tab, isNew) {
        if (!url) {
            return false;
        }
        httpRequest({
            url: url,
            method: 'POST',
            data: httpSerializeForm('#customer-selection'),
            target: this.modalContent,
            onSuccess: (data) => {
                if (this.showFeedback(data)) {
                    return;
                }
                const resUrl = isNew ? 'new' : this.getContextValue('reservationUrl') || null;
                this.getReservation(resUrl, tab);
                if (url !== 'new' && tab === 'booker') {
                    this.getNewTable();
                }
            }
        });
        return false;
    }

    editReservationCustomerChange(id, tab, appartmentId, url = null) {
        let targetUrl = url;
        if (!targetUrl) {
            const template = this.getContextValue('editReservationCustomerChangeUrlTemplate');
            const reservationId = document.getElementById('reservation-id')?.value;
            targetUrl = template && reservationId ? template.replace('placeholder', reservationId) : null;
        }
        if (!targetUrl) {
            return false;
        }
        httpRequest({
            url: targetUrl,
            method: 'POST',
            data: { customerId: id, tab, appartmentId },
            target: this.modalContent,
            onSuccess: (data) => {
                if (this.modalContent) {
                    this.modalContent.innerHTML = data;
                }
                if (tab === 'booker') {
                    this.getNewTable();
                }
            }
        });
        return false;
    }

    toggleMoreInfo(fieldId) {
        const elm = document.getElementById(fieldId);
        if (!elm) {
            return false;
        }
        if (isHidden(elm)) {
            elm.classList.remove('hide');
            showElement(elm);
        } else {
            elm.style.display = 'none';
        }
        return false;
    }

    editReservationCustomerEdit(customerId, form) {
        const formEl = typeof form === 'string' ? document.querySelector(form) : form;
        const url = formEl?.dataset.editUrl || formEl?.action || this.getContextValue('editReservationCustomerEditUrl');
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

    selectTemplateForReservationsAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const templateId = event.currentTarget.dataset.templateId || null;
        const inProcess = event.currentTarget.dataset.inprocess === 'true';
        let data = { templateId, inProcess };
        if (inProcess) {
            const form = document.querySelector('#template-form');
            const editor = form ? form.querySelector('#editor1') : null;
            if (editor && this.simpleEditor) {
                editor.value = this.simpleEditor.getHTML();
            }
            if (form) {
                data = new FormData(form);
                data.set('templateId', templateId || '');
                data.set('inProcess', 'true');
            }
        }
        setModalTitle(event.currentTarget.dataset.title || '');
        httpRequest({
            url,
            method: 'POST',
            data,
            target: this.modalContent
        });
        return false;
    }

    previewTemplateForReservation(id, inProcess = false, url = null) {
        let targetUrl = url;
        if (!targetUrl) {
            const template = this.getContextValue('previewTemplateUrl');
            targetUrl = template && id !== undefined ? template.replace('placeholder', id) : null;
        }
        if (!targetUrl) {
            return false;
        }
        httpRequest({
            url: targetUrl,
            method: 'POST',
            data: { inProcess },
            target: this.modalContent,
            onSuccess: (data) => {
                setModalTitle(this.translate('templates.edit'));
                const modalBody = document.getElementById('modal-content-ajax');
                if (modalBody) {
                    modalBody.innerHTML = data;
                }
            }
        });
        return false;
    }

    sendEmail(form) {
        const formEl = typeof form === 'string' ? document.querySelector(form) : form;
        const url = formEl?.dataset.url || formEl?.action || this.getContextValue('sendEmailUrl');
        const editor = formEl ? formEl.querySelector('#editor1') : null;
        const refreshUrl = formEl?.dataset.refreshUrl || this.currentReservationUrl;
        if (!formEl || !url) {
            return false;
        }
        if (editor && this.simpleEditor) {
            editor.value = this.simpleEditor.getHTML();
        }
        httpRequest({
            url,
            method: 'POST',
            data: httpSerializeForm(formEl),
            target: this.modalContent,
            onSuccess: (data) => {
                if (this.showFeedback(data)) {
                    return;
                }
                this.getReservation(refreshUrl || window.lastClickedReservationUrl, 'correspondence');
            }
        });
        return false;
    }

    saveTemplateFile(form) {
        const formEl = typeof form === 'string' ? document.querySelector(form) : form;
        const url = formEl?.dataset.url || formEl?.action || this.getContextValue('saveTemplateFileUrl');
        const editor = formEl ? formEl.querySelector('#editor1') : null;
        const refreshUrl = formEl?.dataset.refreshUrl || this.currentReservationUrl;
        if (!formEl || !url) {
            return false;
        }
        if (editor && this.simpleEditor) {
            editor.value = this.simpleEditor.getHTML();
        }
        httpRequest({
            url,
            method: 'POST',
            data: httpSerializeForm(formEl),
            loader: false,
            onSuccess: (data) => {
                const doc = new DOMParser().parseFromString(data, 'text/html');
                const isAttachment = !!doc.querySelector('[data-is-attachment]');
                if (this.showFeedback(data)) {
                    if (isAttachment) {
                        this.previewTemplateForReservation(0, 'false');
                    }
                    return;
                }
                this.getReservation(refreshUrl || window.lastClickedReservationUrl, 'correspondence');
            }
        });
        return false;
    }

    exportPDFCorrespondence(id, url = null) {
        let targetUrl = url;
        if (!targetUrl) {
            const template = this.getContextValue('exportCorrespondencePdfUrlTemplate');
            targetUrl = template && id ? template.replace('placeholder', id) : null;
        }
        if (targetUrl) {
            window.location.href = targetUrl;
        }
        return false;
    }

    showMailCorrespondence(id, reservationId, url = null) {
        let targetUrl = url;
        if (!targetUrl) {
            const template = this.getContextValue('showCorrespondenceUrlTemplate');
            targetUrl = template && id ? template.replace('placeholder', id) : null;
        }
        if (!targetUrl) {
            return false;
        }
        httpRequest({
            url: targetUrl,
            method: 'POST',
            data: { reservationId },
            target: this.modalContent,
            onSuccess: (data) => {
                setModalTitle(this.translate('templates.preview'));
                const modalBody = document.getElementById('modal-content-ajax');
                if (modalBody) {
                    modalBody.innerHTML = data;
                }
            }
        });
        return false;
    }

    toggleReservationEditAppartments(id) {
        const box = document.getElementById('box-available-appartments');
        const options = document.getElementById('appartment-' + id);
        const save = document.getElementById('reservation-edit-save');
        const selected = document.getElementById('selectedAppartments');
        if (isHidden(box)) {
            this.getAvailableAppartmentsForPeriod('edit');
            box.classList.remove('d-none');
            showElement(box);
            options?.classList.add('d-none');
            if (save) {
                save.style.display = 'none';
            }
            selected?.classList.add('text-secondary');
        } else {
            box?.classList.add('d-none');
            if (save) {
                showElement(save);
            }
            selected?.classList.remove('text-secondary');
            if (options) {
                options.classList.remove('d-none');
                showElement(options);
            }
        }
        return false;
    }

    editUpdateReservation(appartmentId, optionsElement = null) {
        const reservationId = document.getElementById('reservation-id')?.value || appartmentId;
        // Use the clicked room's cell for dynamically loaded options. The
        // footer button for the current room falls back to its stable ID.
        const optsContainer = typeof optionsElement === 'string'
            ? document.querySelector(optionsElement)
            : (optionsElement || document.getElementById('appartment-options-' + appartmentId));
        const status = optsContainer?.querySelector('select[name="status"]')?.value;
        const guestCounts = optsContainer?.querySelector('input[name="guestCounts"]')?.value;
        const persons = optsContainer?.querySelector('input[name="persons"]')?.value;
        if (!optsContainer || !status || guestCounts === undefined || persons === undefined) {
            return false;
        }

        const overrideEl = optsContainer.querySelector('input[name="adultRuleOverride"]');
        const params = new URLSearchParams();
        params.append('status', status);
        params.append('guestCounts', guestCounts);
        params.append('persons', persons);
        if (overrideEl && overrideEl.checked) {
            params.append('adultRuleOverride', '1');
        }
        const options = params.toString();
        const targetForm = document.getElementById('reservation-period');
        const url = targetForm ? targetForm.dataset.target : null;
        if (!url) {
            return false;
        }
        httpRequest({
            url,
            method: 'POST',
            data: (options + '&id=' + reservationId + '&aid=' + appartmentId + '&from=' + document.getElementById('from')?.value + '&end=' + document.getElementById('end')?.value),
            target: this.modalContent,
            onSuccess: (data) => {
                if (this.modalContent) {
                    this.modalContent.innerHTML = data;
                }
                this.getNewTable();
            },
            onError: (message, status) => this.showRequestError(message, status, this.modalContent)
        });
        return false;
    }

    

    addAsAttachment(id, isInvoice) {
        const url = this.getContextValue('addAttachmentUrl');
        if (!url) {
            return false;
        }
        httpRequest({
            url,
            method: 'POST',
            data: { id, isInvoice },
            loader: false,
            target: this.modalContent,
            onSuccess: (data) => {
                if (this.showFeedback(data)) {
                    return;
                }
                this.previewTemplateForReservation(0, 'false');
            }
        });
        return false;
    }

    deleteAttachment(id, url = null, form = null) {
        const targetUrl = url || this.getContextValue('deleteAttachmentUrl');
        if (!targetUrl) {
            return false;
        }
        const token = form?.querySelector("input[name='_csrf_token']").value;
        httpRequest({
            url: targetUrl,
            method: 'POST',
            data: { id, _csrf_token: token },
            loader: false,
            target: this.modalContent,
            onSuccess: (data) => {
                if (this.showFeedback(data)) {
                    return;
                }
                const row = document.getElementById('aid-' + id);
                if (row) {
                    row.remove();
                }
            }
        });
        return false;
    }

    // ----- utility helpers -----

    enablePriceOptionsMisc() {
        document.querySelectorAll('#reservation-price-misc-options input[type="checkbox"]').forEach((item) => {
            if (item.dataset.enhanced) {
                return;
            }
            item.dataset.enhanced = 'true';
            item.addEventListener('click', () => {
                const form = item.closest('form')
                const reservationId = item.dataset.reservationId;
                this.saveMiscPriceForReservation(form, form.action, reservationId);
                item.disabled = true;
            });
        });
    }

    saveMiscPriceForReservation(form, url, reservationId) {
        if (!url) {
            return false;
        }
        httpRequest({
            url,
            method: 'POST',
            loader: false,
            data: httpSerializeForm(form),
            onSuccess:
                () => this.getReservation(reservationId == 'new' ? reservationId : window.lastClickedReservationUrl, 'prices', false)
        });
        return false;
    }

    /** "Apply today's prices" in the price tab: the response is the refreshed reservation view. */
    repriceReservation(event) {
        event.preventDefault();
        const form = event.currentTarget;
        httpRequest({
            url: form.action,
            method: 'POST',
            data: httpSerializeForm(form),
            target: this.modalContent,
        });
    }

    /**
     * "Confirmation" in the reservation details: the server prepares the mail and its attachments
     * and answers with the mail editor, or sends it right away and answers with the details
     * dialog. A button of the address menu carries the picked address.
     */
    openConfirmationAction(event) {
        event.preventDefault();
        const trigger = event.currentTarget;
        // Sending right away takes a moment (PDFs and mail); a second click would send a second mail
        trigger.disabled = true;
        setModalTitle(trigger.dataset.title || '');
        httpRequest({
            url: trigger.dataset.url,
            method: 'POST',
            data: { _token: trigger.dataset.token, email: trigger.dataset.email || '' },
            target: this.modalContent,
        });
    }

    initHtmlEditor() {
        const textarea = document.getElementById('editor1');
        if (!textarea || textarea.dataset.editorInitialized === 'true') {
            return;
        }

        // Destroy previous instance if modal content was replaced
        if (this.simpleEditor) {
            this.simpleEditor.destroy();
            this.simpleEditor = null;
        }

        textarea.dataset.editorInitialized = 'true';
        textarea.style.display = 'none';

        const editorContainer = document.createElement('div');
        editorContainer.className = 'simple-html-editor-content border rounded p-2';
        editorContainer.style.minHeight = '200px';
        textarea.parentNode.insertBefore(editorContainer, textarea.nextSibling);

        this.simpleEditor = createSimpleHtmlEditor(editorContainer, textarea.value, {
            onUpdate: (html) => { textarea.value = html; },
            labels: {
                fontFamily: this.translate('templates.editor.toolbar.font_family'),
                fontSize: this.translate('templates.editor.toolbar.font_size'),
            },
        });
    }

    attachCustomerSearchInputs() {
        document.querySelectorAll('[data-reservations-customer-search]').forEach((input) => {
            if (input.dataset.enhanced) {
                return;
            }
            input.dataset.enhanced = 'true';
            const mode = input.dataset.searchMode || '';
            const tab = input.dataset.searchTab || '';
            const appartment = input.dataset.searchAppartment || '';
            let debounceTimer = null;
            input.addEventListener('input', () => {
                clearTimeout(debounceTimer);
                debounceTimer = window.setTimeout(() => {
                    this.getCustomers(1, mode, tab, appartment);
                }, 400);
            });
        });
    }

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

    appendTab(url, tab) {
        if (!tab) {
            return url;
        }
        const separator = url.includes('?') ? '&' : '?';
        return `${url}${separator}tab=${tab}`;
    }

    getContextValue(key) {
        if (this.modalContent && this.modalContent.dataset && this.modalContent.dataset[key]) {
            return this.modalContent.dataset[key];
        }
        const scoped = this.modalContent?.querySelector('[data-controller="reservations"]');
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
