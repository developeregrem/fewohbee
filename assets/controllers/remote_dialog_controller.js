import { Controller } from '@hotwired/stimulus';
import { openDialog } from '../js/dialog.js';

/**
 * Opens the shared dialog with content from the server, for any element of the page (it sits on
 * <body>, so it also serves lists and dialog content loaded later):
 *
 *   <a href="#" data-action="click->remote-dialog#open"
 *      data-url="{{ path('…') }}" data-title="{{ '…'|trans }}" data-modal-size="lg">…</a>
 *
 * data-modal-size is optional (sm, md, lg, xl; without it the page's size), as is data-method
 * (post for a route that picks something on the way, such as a reservation for its documents).
 * Anything to do with the loaded content belongs to the content's own controllers.
 */
export default class extends Controller {
    open(event) {
        event.preventDefault();
        const { url, title, modalSize, method } = event.currentTarget.dataset;
        openDialog({ url, title: title || '', size: modalSize || null, method: method || 'GET' });
    }
}
