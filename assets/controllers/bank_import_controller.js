import { Controller } from '@hotwired/stimulus';
import { enableDeletePopover } from '../js/utils.js';

/* stimulusFetch: 'lazy' */

export default class extends Controller {
    connect() {
        enableDeletePopover({ root: this.element });
    }
}
