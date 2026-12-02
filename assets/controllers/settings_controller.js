import { Controller } from '@hotwired/stimulus';
import { request as httpRequest, serializeForm as httpSerializeForm } from '../js/http.js';
import { openDialog } from '../js/dialog.js';
import { enableDeletePopover } from '../js/utils.js';

export default class extends Controller {
    connect() {
        this.modalContent = document.getElementById('modal-content-ajax');
        const isBootstrapped = this.modalContent.hasAttribute('data-settings-bootstrapped');
        if (isBootstrapped) {
            return;
        }
        this.modalContent.dataset.settingsBootstrapped = 'true';
        enableDeletePopover();
    }

    /** Settings dialogs are narrow unless the link asks for more (data-modal-size) */
    openModalAction(event) {
        event.preventDefault();
        const { url, title, modalSize } = event.currentTarget.dataset;
        openDialog({ url, title: title || '', size: modalSize || 'md' });
    }

    // Show or hide a container based on a checkbox, e.g. the portal-fee fields
    // that only apply once an origin is marked as charging them.
    toggleFieldsAction(event) {
        const targetSelector = event.currentTarget.dataset.targetSelector;
        if (!targetSelector) return;
        const target = document.querySelector(targetSelector);
        if (target) target.classList.toggle('d-none', !event.currentTarget.checked);
    }

    submitFormAction(event) {
        event.preventDefault();
        const form = event.target.closest('form');
        if (!form) return;
        const submitButton = event.submitter || form.querySelector('input[type="submit"]');
        let originalLabel = '';
        if (submitButton) {
            submitButton.disabled = true;
            originalLabel = submitButton.value;
            const nextLabel = originalLabel.endsWith('...') ? originalLabel : `${originalLabel}...`;
            submitButton.value = nextLabel;
        }
        const url = form.dataset.url || form.action;
        const method = form.dataset.method || form.method || 'POST';
        const successUrl = form.dataset.successUrl;
        httpRequest({
            url,
            method,
            data: httpSerializeForm(form),
            target: this.modalContent,
            loader: false,
            onSuccess: (data) => {
                if (submitButton) {
                    submitButton.disabled = false;
                    submitButton.value = originalLabel;
                }
                // if server returns html containing a modal body, keep user in modal
                if (typeof data === 'string' && data.includes('modal-body')) {
                    if (this.modalContent) {
                        this.modalContent.innerHTML = data;
                        return;
                    }
                }
                // show inline flash if present
                const flash = form.querySelector('#flash-message-overlay');
                if (flash && typeof data === 'string' && data.trim().length > 0) {
                    flash.innerHTML = data;
                    return;
                }
                if (successUrl) {
                    window.location.href = successUrl;
                } else {
                    window.location.reload();
                }
            },
        });
    }

    deleteAction(event) {
        event.preventDefault();
        const url = event.currentTarget.dataset.url;
        const formSelector = event.currentTarget.dataset.formSelector;
        const confirmText = event.currentTarget.dataset.confirm;
        if (!url) return;
        if (confirmText && !window.confirm(confirmText)) {
            return;
        }
        const form = formSelector ? document.querySelector(formSelector) : null;
        httpRequest({
            url,
            method: 'DELETE',
            data: form ? new FormData(form) : null,
            onSuccess: () => window.location.reload(),
        });
    }
}
