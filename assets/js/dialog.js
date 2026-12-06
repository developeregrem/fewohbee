/**
 * The shared dialog of base.html.twig (#modalCenter): opens it with content fetched from the
 * server. Title, size and the set-up of the loaded content (popovers, delete
 * confirmations) are done here once instead of in every controller that opens a dialog.
 *
 * Markup that only opens a dialog needs no code: see remote_dialog_controller.js.
 */
import { Modal } from 'bootstrap';
import { request } from './http.js';
import { enableDeletePopover, enablePopovers, setModalTitle } from './utils.js';

const SIZE_CLASSES = { sm: 'modal-sm', lg: 'modal-lg', xl: 'modal-xl' };

/** The dialog's parts, or null on a page without the shared dialog */
export function dialogParts() {
    const modal = document.getElementById('modalCenter');
    const content = document.getElementById('modal-content-ajax');
    if (!modal || !content) {
        return null;
    }

    return { modal, dialog: modal.querySelector('.modal-dialog'), content };
}

/**
 * Width of the dialog on large screens (below that it covers the screen): 'sm', 'md', 'lg' or
 * 'xl'; null keeps the width the page gave the dialog (block modal_dialog_class, 'lg' by default).
 * Every opening sets it anew, so a size never carries over to the next dialog.
 */
export function setDialogSize(size) {
    const parts = dialogParts();
    if (!parts?.dialog) {
        return;
    }
    const { dialog } = parts;
    if (dialog.dataset.pageSize === undefined) {
        dialog.dataset.pageSize = Object.keys(SIZE_CLASSES).find((key) => dialog.classList.contains(SIZE_CLASSES[key])) || 'md';
    }
    const wanted = size || dialog.dataset.pageSize;
    Object.entries(SIZE_CLASSES).forEach(([key, className]) => dialog.classList.toggle(className, key === wanted));
}

/**
 * Sets up what loaded content brings along; for content put into the dialog by other means too.
 * Tooltips need nothing: tooltips.js sets them up wherever they come into the page.
 */
export function initDialogContent(root) {
    enablePopovers(root);
    // enablePopovers leaves delete confirmations to enableDeletePopover
    enableDeletePopover({ root });
}

/**
 * Shows the dialog and loads `url` into it, with a spinner until it has arrived.
 *
 * @param {object} options
 * @param {string} options.url
 * @param {string} [options.title] dialog title; empty keeps the current one
 * @param {?string} [options.size] see setDialogSize()
 * @param {string} [options.method]
 * @param {*} [options.data] sent along as with request() in http.js
 * @returns {Promise<?HTMLElement>} the content element once loaded, null if there is no dialog
 *   or the request failed (the dialog then shows the error)
 */
export function openDialog({ url, title = '', size = null, method = 'GET', data = null }) {
    const parts = dialogParts();
    if (!parts || !url) {
        return Promise.resolve(null);
    }
    setDialogSize(size);
    setModalTitle(title);
    Modal.getOrCreateInstance(parts.modal).show();

    return new Promise((resolve) => {
        request({
            url,
            method,
            data,
            target: parts.content,
            onSuccess: (html) => {
                parts.content.innerHTML = html;
                initDialogContent(parts.content);
                resolve(parts.content);
            },
            onError: (message) => {
                parts.content.innerHTML = message;
                resolve(null);
            },
        });
    });
}

/** Closes the dialog; its content stays until the next opening replaces it */
export function closeDialog() {
    const parts = dialogParts();
    if (parts) {
        Modal.getOrCreateInstance(parts.modal).hide();
    }
}
