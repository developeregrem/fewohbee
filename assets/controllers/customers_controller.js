import { Controller } from '@hotwired/stimulus';
import { request as httpRequest } from '../js/http.js';
import { showListStart } from '../js/utils.js';

/* stimulusFetch: 'lazy' */

export default class extends Controller {
    static targets = ['searchForm', 'searchInput', 'table', 'page'];
    static values = {
        searchUrl: String,
    };

    connect() {
        this.debounceTimer = null;
        if (this.hasSearchInputTarget && this.searchInputTarget.value.trim() !== '') {
            // A search restored by the browser; the page stays where it was
            this.performSearch({ fromStart: false });
        }
    }

    searchAction(event) {
        if (event) {
            event.preventDefault();
        }
        if (this.hasPageTarget) {
            this.pageTarget.value = this.pageTarget.value || '1';
        }
        this.performSearch();
    }

    searchInputAction(event) {
        if (event) {
            event.preventDefault();
        }
        if (this.hasPageTarget) {
            this.pageTarget.value = '1';
        }
        clearTimeout(this.debounceTimer);
        this.debounceTimer = window.setTimeout(() => this.performSearch(), 400);
    }

    paginateAction(event) {
        if (event) {
            event.preventDefault();
        }
        const page = event?.currentTarget?.dataset.page || null;
        if (page && this.hasPageTarget) {
            this.pageTarget.value = page;
        }
        this.performSearch();
    }

    performSearch({ fromStart = true } = {}) {
        if (!this.hasSearchFormTarget || !this.hasTableTarget) {
            return;
        }
        const url = this.searchUrlValue || this.searchFormTarget.dataset.searchUrl || null;
        if (!url) {
            return;
        }
        const data = new FormData(this.searchFormTarget);
        if (this.hasPageTarget) {
            data.set('page', this.pageTarget.value || '1');
        }
        httpRequest({
            url,
            method: 'POST',
            data,
            target: this.tableTarget,
            onSuccess: (response) => {
                this.tableTarget.innerHTML = response;
                if (fromStart) {
                    showListStart(this.tableTarget);
                }
            },
        });
    }
}
