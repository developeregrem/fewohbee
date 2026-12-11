import { Controller } from '@hotwired/stimulus';
import { removeCsrfToken } from '../js/csrf_protection.js';
import { send, serializeForm } from '../js/http.js';

export default class extends Controller {
    static targets = ['button', 'result'];
    static values = {
        testUrl: String,
        genericError: String,
    };

    testConnection() {
        const form = this.element.closest('form');
        if (!form) {
            return;
        }

        this.buttonTarget.disabled = true;
        this.resultTarget.className = 'small text-body-secondary';
        this.resultTarget.textContent = '';

        // serializeForm() creates the CSRF token, csrfForm sends it as header too
        send(this.testUrlValue, { method: 'POST', data: serializeForm(form), csrfForm: form })
            .then((response) => response.json().then((payload) => ({ response, payload })))
            .then(({ response, payload }) => {
                this.resultTarget.className = response.ok ? 'small text-success' : 'small text-danger';
                this.resultTarget.textContent = payload.message || '';
            })
            .catch(() => {
                this.resultTarget.className = 'small text-danger';
                this.resultTarget.textContent = this.genericErrorValue;
            })
            .finally(() => {
                removeCsrfToken(form);
                this.buttonTarget.disabled = false;
            });
    }
}
