import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */

/**
 * The login page (security/login.html.twig).
 *
 * Loaded inside the app (a request whose session ran out answered with the login), it goes to
 * the start page instead, which leads to the login on its own.
 *
 * A failed passkey sign-in shows the error above the form: the webauthn controller reports it as
 * webauthn:authentication:error, the page passes it here (data-action on <main>).
 *
 *   <main data-controller="login" data-action="webauthn:authentication:error->login#passkeyFailed">
 */
export default class extends Controller {
    static values = {
        startUrl: String,
    };

    static targets = ['error'];

    connect() {
        if (document.querySelector('body nav') !== null && this.startUrlValue) {
            window.location.href = this.startUrlValue;
        }
    }

    passkeyFailed(event) {
        // Closing the browser's passkey dialog is the user's choice, not a failure
        if (event.detail?.error?.name === 'NotAllowedError') {
            return;
        }
        this.errorTarget.classList.remove('d-none');
    }
}
