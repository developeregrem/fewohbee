import { Controller } from '@hotwired/stimulus';
import { Dropdown, Modal } from 'bootstrap';
import {
    request as httpRequest,
    send,
    serializeForm as httpSerializeForm,
} from '../js/http.js';
import {
    setLocalStorageItemIfNotExists,
    getLocalStorageItem,
    updatePDFExportLinks,
    enableDeletePopover,
    enablePopovers,
    setModalTitle,
    showListStart,
} from '../js/utils.js';
import { openDialog } from '../js/dialog.js';

/* stimulusFetch: 'lazy' */

const debounce = (fn, delay = 300) => {
    let t;
    return (...args) => {
        clearTimeout(t);
        t = setTimeout(() => fn(...args), delay);
    };
};

export default class extends Controller {
    connect() {
        // Every form loaded into the modal connects anew, while the bootstrapping
        // below runs once per page - so popovers and the instance's own state are set up
        // before that guard. After "back", Turbo's page cache restores the guard's attribute
        // while the list connects a new instance, which needs its search all the same.
        enablePopovers(this.element);
        this.enableInvoiceDeletePopover();
        this.debouncedSearch = debounce(() => this.doSearch({ fromStart: true }), 400);

        this.modalContent = document.getElementById('modal-content-ajax');
        // An invoice shown again while it is edited (a position deleted, a change saved, back
        // from one of its dialogs) stays in edit mode
        if (this.element.dataset.invoiceId && this.element.dataset.invoiceId === this.modalContent.editedInvoiceId) {
            this.showInvoiceEditFields(this.element);
        }
        const invoicesBootstrapped = this.modalContent.hasAttribute('data-invoices-bootstrapped');
        if (invoicesBootstrapped) {
            return;
        }
        this.modalContent.dataset.invoicesBootstrapped = 'true';
        const templateId = getLocalStorageItem('invoice-template-id');
        if (templateId) {
            updatePDFExportLinks(templateId);
        }
    }

    /** The invoice's delete button: once confirmed, close the dialog and reload the page for its message. */
    enableInvoiceDeletePopover() {
        const trigger = this.element.querySelector('[data-invoice-delete]');
        if (trigger) {
            enableDeletePopover({ root: trigger, onSuccess: () => this.reloadAfterDialogClosed() });
        }
    }

    reloadAfterDialogClosed() {
        const modal = document.getElementById('modalCenter');
        if (!modal) {
            window.location.reload();
            return;
        }
        // Closing first lets the dialog take its back-button history entry off before the reload
        modal.addEventListener('hidden.bs.modal', () => window.setTimeout(() => window.location.reload(), 100), { once: true });
        Modal.getOrCreateInstance(modal).hide();
    }

    // Actions
    async openModalAction(event) {
        event.preventDefault();
        let url = event.currentTarget.dataset.url;
        if (!url) return;
        const createNew = event.currentTarget.dataset.createNew;
        if (typeof createNew !== 'undefined') {
            const separator = url.includes('?') ? '&' : '?';
            url = `${url}${separator}createNew=${encodeURIComponent(createNew)}`;
        }
        const title = event.currentTarget.dataset.title || '';
        await this.invoiceMetaSaved();
        openDialog({ url, title }).then((content) => {
            if (!content) return;
            this.syncFlatPricePerRoomStates();
            this.syncApartmentDescriptions();
            const templateSelect = content.querySelector('#template');
            if (templateSelect) {
                const storedTemplateId = getLocalStorageItem('invoice-template-id');
                const isOffered = [...templateSelect.options].some((option) => option.value === storedTemplateId);
                if (isOffered) {
                    templateSelect.value = storedTemplateId;
                } else if (storedTemplateId) {
                    // The stored template is gone or bound to a payment means, so it is no
                    // longer offered here; drop it instead of leaving the select blank.
                    localStorage.removeItem('invoice-template-id');
                    updatePDFExportLinks(templateSelect.value);
                }
            }
        });
    }

    /**
     * The invoice in the mail editor of its reservations, written from the default invoice mail
     * (data-url, data-token); a change still being saved goes into the attached PDF.
     */
    async sendMailAction(event) {
        event.preventDefault();
        const { url, token, title } = event.currentTarget.dataset;
        if (!url) return;
        await this.invoiceMetaSaved();
        setModalTitle(title || '');
        httpRequest({ url, method: 'POST', data: { _token: token }, target: this.modalContent });
    }

    showInvoiceAction(event) {
        event.preventDefault();
        const { url, title } = event.currentTarget.dataset;
        const edit = event.currentTarget.dataset.edit === 'true';
        if (!url) return;
        openDialog({ url, title: title || '' }).then((content) => {
            if (!content) return;
            this.syncFlatPricePerRoomStates();
            this.syncApartmentDescriptions();
            if (edit) {
                this.editInvoice(content.querySelector('[data-invoice-id]'));
            }
        });
    }

    doSearchAction(event) {
        if (event) {
            event.preventDefault();
        }
        this.doSearch({ fromStart: true });
    }

    searchInputAction() {
        // A new search starts on its first page
        const page = document.getElementById('page');
        if (page) {
            page.value = '1';
        }
        this.debouncedSearch();
    }

    paginateAction(event) {
        event.preventDefault();
        const page = document.getElementById('page');
        if (page && event.currentTarget.dataset.page) {
            page.value = event.currentTarget.dataset.page;
        }
        this.doSearch({ fromStart: true });
    }

    submitFormAction(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        if (!form) return;
        httpRequest({
            url: form.action,
            method: form.method || 'POST',
            data: httpSerializeForm(form),
            target: this.modalContent,
            onComplete: () => {
                enableDeletePopover();
            }
        });
    }

    removeApartmentPositionAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const index = event.currentTarget.dataset.index;
        if (!url) return;
        httpRequest({ url, method: 'POST', data: { appartmentInvoicePositionIndex: index }, target: this.modalContent });
    }

    removeMiscPositionAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const index = event.currentTarget.dataset.index;
        if (!url) return;
        httpRequest({ url, method: 'POST', data: { miscellaneousInvoicePositionIndex: index }, target: this.modalContent });
    }

    async showNewInvoicePreviewAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (!url) return;
        const target = this.modalContent || document.getElementById('modal-content-ajax');
        await this.invoiceMetaSaved();

        httpRequest({
            url,
            method: 'GET',
            target,
        });
    }

    createInvoiceAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const successUrl = event.currentTarget.dataset.successUrl;
        const form = event.target.closest('form');
        if (!url || !successUrl || !form) return;
        // Successful HTTP responses lead to the overview, including validation feedback.
        // Catch invalid fields here, e.g. a payment period without days.
        if (!form.reportValidity()) return;
        httpRequest({ 
            url, 
            method: 'POST', 
            data: httpSerializeForm(form),
            target: form.querySelector('#flash-message-overlay'),
            onSuccess: () => { 
                location.href = successUrl;
            }
         });
    }

    fillCustomerRecommendationAction(event) {
        const elm = event.currentTarget;
        let values = (elm.value || '').split('|');
        if (values.length === 1) return;
        const ids = ['invoice_customer_salutation', 'invoice_customer_firstname', 'invoice_customer_lastname', 'invoice_customer_company', 'invoice_customer_address', 'invoice_customer_zip', 'invoice_customer_city', 'invoice_customer_country', 'invoice_customer_phone', 'invoice_customer_email', 'invoice_customer_buyerVatId', 'invoice_customer_buyerReference', 'invoice_customer_customerIBAN'];
        ids.forEach((id, idx) => {
            const node = document.getElementById(id);
            if (node) {
                node.value = values[idx] || '';
            }
        });
        return false;
    }

    // Auto-saves invoice number, date and due date to the session while typing (debounced); the
    // step is left only once they are saved (invoiceMetaSaved).
    updateInvoiceMetaAction() {
        clearTimeout(this.invoiceMetaTimer);
        this.invoiceMetaTimer = setTimeout(() => this.saveInvoiceMeta(), 400);
    }

    saveInvoiceMeta() {
        clearTimeout(this.invoiceMetaTimer);
        this.invoiceMetaTimer = null;
        const wrapper = document.getElementById('invoice-meta');
        const url = wrapper?.dataset.invoicesMetaUrl;
        if (!url) return this.invoiceMetaSaved();
        const number = document.getElementById('invoiceidInput');
        const date = document.getElementById('invoiceDate');
        const dueDate = document.getElementById('paymentDueDate');
        let data = `invoiceid=${encodeURIComponent(number ? number.value : '')}&invoiceDate=${encodeURIComponent(date ? date.value : '')}`;
        if (dueDate) data += `&paymentDueDate=${encodeURIComponent(dueDate.value)}`;
        // One after the other, so an earlier save cannot overwrite a later one in the session
        this.invoiceMetaSave = this.invoiceMetaSaved()
            .then(() => send(url, { method: 'POST', data }))
            .catch(() => {});
        return this.invoiceMetaSave;
    }

    /** Resolves once number and dates are saved, saving at once what still waits for typing to pause */
    invoiceMetaSaved() {
        if (this.invoiceMetaTimer) return this.saveInvoiceMeta();
        return this.invoiceMetaSave ?? Promise.resolve();
    }

    fillFieldsFromPriceCategoryAction(event) {
        const select = event.currentTarget;
        const selected = select.options[select.selectedIndex];
        const values = (select.value || '').split('|');
        const isPackage = !!(selected && selected.dataset.isPackage === '1');
        const priceId = selected ? selected.dataset.priceId || '' : '';

        const packageHidden = document.getElementById('packagePriceId');
        const packageInfo = document.getElementById('package-info');
        const description = document.getElementById('invoice_misc_position_description');
        const vat = document.getElementById('invoice_misc_position_vat');
        const price = document.getElementById('invoice_misc_position_price');
        const includesVat = document.getElementById('invoice_misc_position_includesVat');
        const isFlatPrice = document.getElementById('invoice_misc_position_isFlatPrice');
        const isPerRoom = document.getElementById('invoice_misc_position_isPerRoom');

        if (packageHidden) packageHidden.value = isPackage ? priceId : '';
        if (packageInfo) packageInfo.classList.toggle('d-none', !isPackage);
        [description, vat, price, includesVat, isFlatPrice, isPerRoom].forEach((node) => {
            if (node) node.disabled = isPackage;
        });

        if (values.length === 2) return;
        const map = [
            ['invoice_misc_position_vat', 0],
            ['invoice_misc_position_price', 1],
            ['invoice_misc_position_description', 2],
        ];
        map.forEach(([id, idx]) => {
            const node = document.getElementById(id);
            if (node) node.value = values[idx] || '';
        });
        if (includesVat) includesVat.checked = values[3] === '1';
        if (isFlatPrice) isFlatPrice.checked = values[4] === '1';
        if (isPerRoom) isPerRoom.checked = values[5] === '1';
        // Carried over from the price like the switches above; a package passes
        // its answer on to the components it is broken into.
        const brokered = document.getElementById('invoice_misc_position_brokered');
        if (brokered && selected) brokered.checked = selected.dataset.brokered !== '0';
        if (isFlatPrice && !isPackage) {
            this.applyFlatPriceState(isFlatPrice, isPerRoom);
        }
        // flat prices (packages included) lock the quantity to 1, any other price leaves it to the user
        const amount = document.getElementById('invoice_misc_position_amount');
        if (amount && !isFlatPrice?.checked) amount.value = '';
        this.applyFlatPriceAmountState(isFlatPrice);
        return false;
    }

    fillApartmentFieldsFromPriceCategoryAction(event) {
        const values = (event.currentTarget.value || '').split('|');
        if (values.length === 2) return;
        const vat = document.getElementById('invoice_apartment_position_vat');
        const price = document.getElementById('invoice_apartment_position_price');
        if (vat) vat.value = values[0] || '';
        if (price) price.value = values[1] || '';
        const includesVat = document.getElementById('invoice_apartment_position_includesVat');
        const isFlat = document.getElementById('invoice_apartment_position_isFlatPrice');
        const isPerRoom = document.getElementById('invoice_apartment_position_isPerRoom');
        if (includesVat) includesVat.checked = values[2] === '1';
        if (isFlat) isFlat.checked = values[3] === '1';
        if (isPerRoom) isPerRoom.checked = values[4] === '1';
        if (isFlat) {
            this.applyFlatPriceState(isFlat, isPerRoom);
        }
        return false;
    }

    flatPriceTogglePerRoomAction(event) {
        const flatPriceCheckbox = event.currentTarget;
        this.applyFlatPriceAmountState(flatPriceCheckbox);
        const perRoomSelector = flatPriceCheckbox.dataset.perRoomSelector;
        if (!perRoomSelector) return;
        const perRoomCheckbox = document.querySelector(perRoomSelector);
        this.applyFlatPriceState(flatPriceCheckbox, perRoomCheckbox);
    }

    fillApartmentDescriptionAction(event) {
        const select = event.currentTarget;
        const choicesId = select.dataset.choicesId || 'invoice_apartment_position_description_choices';
        const srcNode = document.getElementById(choicesId);
        if (!srcNode) return;
        const values = (srcNode.value || '').split('|');
        const target = document.getElementById('invoice_apartment_position_description');
        if (target) {
            target.value = values[select.selectedIndex] || '';
        }
    }

    persistTemplateSelectionAction(event) {
        const templateId = event.currentTarget.value;
        setLocalStorageItemIfNotExists('invoice-template-id', templateId, true);
        updatePDFExportLinks(templateId);
    }

    // helpers
    applyFlatPriceState(flatPriceCheckbox, perRoomCheckbox) {
        if (!flatPriceCheckbox || !perRoomCheckbox) return;

        if (flatPriceCheckbox.checked) {
            perRoomCheckbox.checked = false;
            perRoomCheckbox.disabled = true;
        } else {
            perRoomCheckbox.disabled = false;
        }
    }

    // A flat price is billed exactly once, so its quantity is fixed to 1 and a hint below the field says so.
    applyFlatPriceAmountState(flatPriceCheckbox) {
        const amountSelector = flatPriceCheckbox?.dataset.amountSelector;
        if (!amountSelector) return;
        const amount = document.querySelector(amountSelector);
        if (!amount) return;

        if (flatPriceCheckbox.checked) {
            amount.value = '1';
        }
        amount.readOnly = flatPriceCheckbox.checked;
        const help = document.getElementById(`${amount.id}_help`);
        if (help) help.classList.toggle('d-none', !flatPriceCheckbox.checked);
    }

    syncFlatPricePerRoomStates() {
        const pairs = [
            ['#invoice_apartment_position_isFlatPrice', '#invoice_apartment_position_isPerRoom'],
            ['#invoice_misc_position_isFlatPrice', '#invoice_misc_position_isPerRoom'],
        ];
        pairs.forEach(([flatSelector, perRoomSelector]) => {
            const flat = document.querySelector(flatSelector);
            const perRoom = document.querySelector(perRoomSelector);
            this.applyFlatPriceState(flat, perRoom);
            this.applyFlatPriceAmountState(flat);
        });
    }

    // The `change` handler doesn't fire when only one candidate exists and is auto-selected.
    syncApartmentDescriptions() {
        const selects = document.querySelectorAll('select[data-action*="fillApartmentDescriptionAction"]');
        selects.forEach((select) => {
            select.dispatchEvent(new Event('change'));
        });
    }

    toggleInvoiceEditFieldsAction(event) {
        event.preventDefault();
        this.editInvoice(this.element);
    }

    removeApartmentPositionEditAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const id = event.currentTarget.dataset.index;
        if (!url) return;
        httpRequest({ url, method: 'POST', data: { appartmentInvoicePositionEditId: id }, target: this.modalContent });
    }

    removeMiscPositionEditAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const id = event.currentTarget.dataset.index;
        if (!url) return;
        httpRequest({ url, method: 'POST', data: { miscellaneousInvoicePositionEditId: id }, target: this.modalContent });
    }

    changeInvoiceRemarkAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        if (!url) return;
        httpRequest({
            url,
            method: 'GET',
            target: this.modalContent,
        });
    }

    // Payment due date menu: a period from the invoice date, arrival or departure just
    // fills in the date field, the only one that is submitted. It works within the
    // nearest [data-payment-due-scope], where an editable invoice date field takes
    // precedence over the date the menu was rendered with. Filling in the date fires its
    // change event, so an auto-save on it sees the new value too. Dates are handled as
    // UTC days so a daylight saving change cannot shift them.
    paymentDuePeriodAction(event) {
        event.preventDefault();
        this._applyPaymentDueDays(event.currentTarget, event.currentTarget.dataset.days);
        this._closePaymentDueMenu(event.currentTarget);
    }

    // Own period typed into the menu: the date follows with every keystroke.
    paymentDueDaysInputAction(event) {
        this._applyPaymentDueDays(event.currentTarget, event.currentTarget.value);
    }

    // Enter only closes the menu; inside the number and date dialog it would submit it.
    paymentDueDaysEnterAction(event) {
        event.preventDefault();
        this._closePaymentDueMenu(event.currentTarget);
    }

    // First arrival or last departure of the room positions.
    paymentDueToStayDateAction(event) {
        event.preventDefault();
        const scope = event.currentTarget.closest('[data-payment-due-scope]');
        const stayDate = event.currentTarget.closest('[data-payment-due-stay]')?.dataset.paymentDueStay;
        if (!stayDate) return;
        this._setPaymentDueDate(scope, stayDate);
        this._closePaymentDueMenu(event.currentTarget);
    }

    // The invoice date moved: the due date keeps its distance to it, and arrival and
    // departure are only offered while they do not lie before the invoice date.
    paymentInvoiceDateChangedAction(event) {
        const input = event.currentTarget;
        const scope = input.closest('[data-payment-due-scope]');
        const invoiceDate = input.value;
        const previous = input.dataset.paymentPrevious || input.defaultValue;
        input.dataset.paymentPrevious = invoiceDate;
        if (!scope || !invoiceDate) return;
        const dueDate = scope.querySelector('[data-payment-due-date]')?.value;
        const days = this._isoDayDiff(previous, dueDate);
        if (days !== null && days >= 0) {
            this._setPaymentDueDate(scope, this._shiftIsoDate(invoiceDate, days));
        }
        let anyStayDate = false;
        scope.querySelectorAll('[data-payment-due-stay]').forEach((item) => {
            const offered = item.dataset.paymentDueStay >= invoiceDate;
            item.classList.toggle('d-none', !offered);
            anyStayDate ||= offered;
        });
        scope.querySelector('[data-payment-due-stay-divider]')?.classList.toggle('d-none', !anyStayDate);
    }

    _applyPaymentDueDays(element, value) {
        const scope = element.closest('[data-payment-due-scope]');
        const days = Number.parseInt(value, 10);
        const invoiceDate = this._paymentInvoiceDate(scope);
        if (!invoiceDate || Number.isNaN(days) || days < 0) return;
        this._setPaymentDueDate(scope, this._shiftIsoDate(invoiceDate, days));
    }

    _closePaymentDueMenu(element) {
        const toggle = element.closest('.input-group')?.querySelector('[data-bs-toggle="dropdown"]');
        if (toggle) Dropdown.getInstance(toggle)?.hide();
    }

    _setPaymentDueDate(scope, isoDate) {
        const dateInput = scope?.querySelector('[data-payment-due-date]');
        if (!dateInput) return;
        dateInput.value = isoDate;
        dateInput.dispatchEvent(new Event('change', { bubbles: true }));
    }

    _paymentInvoiceDate(scope) {
        return scope?.querySelector('[data-payment-invoice-date]')?.value || null;
    }

    _shiftIsoDate(isoDate, days) {
        const [y, m, d] = isoDate.split('-').map(Number);
        return new Date(Date.UTC(y, m - 1, d + days)).toISOString().slice(0, 10);
    }

    _isoDayDiff(fromIso, toIso) {
        if (!fromIso || !toIso) return null;
        const toUtc = (iso) => { const [y, m, d] = iso.split('-').map(Number); return Date.UTC(y, m - 1, d); };
        return Math.round((toUtc(toIso) - toUtc(fromIso)) / 86400000);
    }

    showCreateInvoicePositionsAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const createFlag = event.currentTarget.dataset.createPositions;
        const baseForm = document.getElementById('new-invoice-id');
        if (!url) return;
        const data = `${baseForm ? httpSerializeForm(baseForm) + '&' : ''}createInvoicePositions=${createFlag}`;
        httpRequest({ 
            url, 
            method: 'POST', 
            data, 
            target: this.modalContent 
        });
    }

    /**
     * Puts the invoice `view` in edit mode until the dialog closes: the id is kept on the dialog's
     * content as a property (Turbo's page cache restores attributes only), and every view of the
     * same invoice shown in the meantime starts in edit mode (connect()).
     */
    editInvoice(view) {
        const id = view?.dataset.invoiceId;
        if (!id) return;
        const modalContent = this.modalContent;
        if (modalContent.editedInvoiceId === undefined) {
            document.getElementById('modalCenter')?.addEventListener('hidden.bs.modal', () => {
                delete modalContent.editedInvoiceId;
            }, { once: true });
        }
        modalContent.editedInvoiceId = id;
        this.showInvoiceEditFields(view);
    }

    showInvoiceEditFields(view) {
        view.querySelectorAll('.invoice-edit-field').forEach((field) => field.classList.remove('d-none'));
        view.querySelector('#invoiceEditButton')?.classList.add('d-none');
    }

    /**
     * Reloads the list of the overview, if the page has one (also from within a dialog);
     * `fromStart` shows it from its first row, for a new search or another page.
     */
    doSearch({ fromStart = false } = {}) {
        const form = document.getElementById('invoices-search-form');
        const table = document.getElementById('invoice-table');
        if (!form?.dataset.searchUrl || !table) return;
        httpRequest({
            url: form.dataset.searchUrl,
            method: 'POST',
            data: `${httpSerializeForm(form)}&${httpSerializeForm('#page')}`,
            target: table,
            loader: false,
            onSuccess: (html) => {
                table.innerHTML = html;
                if (fromStart) {
                    showListStart(table);
                }
            },
        });
    }
}
