import { Controller } from '@hotwired/stimulus';
import { send } from '../js/http.js';

/**
 * Pages a server-rendered list in place, e.g. the MCP log or a guest's reservation history in
 * the guest dialog: the links of paginator.html.twig inside the element reload the fragment
 * from `url` with their page instead of leaving the page.
 *
 *   <div data-controller="fragment-pagination"
 *        data-fragment-pagination-url-value="{{ path('customers.reservations', {id: customer.id}) }}"
 *        data-action="click->fragment-pagination#paginate">
 *       {% include 'Customers/_reservation_history_list.html.twig' %}
 *   </div>
 */
export default class extends Controller {
    static values = {
        url: String,
    };

    paginate(event) {
        const link = event.target.closest('a[data-page]');
        if (!link || !this.element.contains(link)) return;
        event.preventDefault();
        const page = Number.parseInt(link.dataset.page, 10);
        if (!Number.isInteger(page) || page < 1) return;
        const separator = this.urlValue.includes('?') ? '&' : '?';
        const query = new URLSearchParams({ page: String(page) });
        this._load(`${this.urlValue}${separator}${query}`);
    }

    _load(url) {
        // `url` is the server-rendered route plus a validated numeric page, never a URL derived
        // from document.location. The returned fragment is Twig-rendered with autoescaping.
        send(url)
            .then(r => (r.ok ? r.text() : Promise.reject(r)))
            .then(html => { this.element.innerHTML = html; })
            .catch(() => {});
    }
}
