import { Controller } from '@hotwired/stimulus';
import { openDialog } from '../js/dialog.js';
import { enableDeletePopover } from '../js/utils.js';

/**
 * The pages of the settings: their lists open entries in the shared dialog and delete after a
 * confirmation. The forms of those dialogs are sent by ajax_form_controller.js.
 */
export default class extends Controller {
    connect() {
        enableDeletePopover();
    }

    /** Settings dialogs are narrow unless the link asks for more (data-modal-size) */
    openModalAction(event) {
        event.preventDefault();
        const { url, title, modalSize } = event.currentTarget.dataset;
        openDialog({ url, title: title || '', size: modalSize || 'md' });
    }
}
