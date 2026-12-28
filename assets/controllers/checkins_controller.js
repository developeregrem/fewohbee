import { Controller } from '@hotwired/stimulus';
import { request } from '../js/http.js';
import { showListStart } from '../js/utils.js';

/* stimulusFetch: 'lazy' */

/**
 * Check-in overview: typing in the search field reloads the list (content target) and keeps the
 * address in step, so a reload or the back button shows the same search. Chips, month and pages
 * are plain links; the property select sends its form.
 */
export default class extends Controller {
    static targets = ['searchForm', 'searchInput', 'content'];
    static values = { url: String };

    disconnect() {
        clearTimeout(this.debounceTimer);
        this.abort?.abort();
    }

    search() {
        clearTimeout(this.debounceTimer);
        this.debounceTimer = window.setTimeout(() => this.load(), 400);
    }

    submit(event) {
        event.preventDefault();
        clearTimeout(this.debounceTimer);
        this.load();
    }

    submitClosest(event) {
        event.currentTarget.form?.requestSubmit();
    }

    load() {
        const term = this.searchInputTarget.value.trim();
        // An empty search returns to the chips; the server remembers which one was open.
        const params = new URLSearchParams(term === '' ? {} : { search: term });
        const url = params.size > 0 ? `${this.urlValue}?${params}` : this.urlValue;

        this.abort?.abort();
        this.abort = new AbortController();
        request({
            url,
            target: this.contentTarget,
            signal: this.abort.signal,
            onSuccess: (html) => {
                this.contentTarget.innerHTML = html;
                showListStart(this.contentTarget);
                window.history.replaceState(window.history.state, '', url);
            },
        });
    }
}
