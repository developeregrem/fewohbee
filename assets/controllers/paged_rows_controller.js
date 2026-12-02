import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */

/**
 * Pages the rows of a table that is loaded whole, e.g. a guest's reservation history in the
 * guest dialog: shows `perPage` rows and a pager below the table when there are more.
 *
 *   <div data-controller="paged-rows" data-paged-rows-per-page-value="10">
 *       <table>… <tbody data-paged-rows-target="rows">…</tbody></table>
 *       <nav data-paged-rows-target="pager"></nav>
 *   </div>
 */
export default class extends Controller {
    static targets = ['rows', 'pager'];
    static values = { perPage: { type: Number, default: 10 } };

    connect() {
        this.show(1);
    }

    get rows() {
        return this.hasRowsTarget ? [...this.rowsTarget.rows] : [];
    }

    get pageCount() {
        return Math.ceil(this.rows.length / this.perPageValue);
    }

    show(page) {
        const first = (page - 1) * this.perPageValue;
        this.rows.forEach((row, index) => {
            row.hidden = index < first || index >= first + this.perPageValue;
        });
        this.renderPager(page);
    }

    goTo(event) {
        event.preventDefault();
        const page = Number(event.currentTarget.dataset.page);
        if (page >= 1 && page <= this.pageCount) {
            this.show(page);
        }
    }

    renderPager(current) {
        if (!this.hasPagerTarget) {
            return;
        }
        const pages = this.pageCount;
        this.pagerTarget.replaceChildren();
        if (pages <= 1) {
            return;
        }
        const list = document.createElement('ul');
        list.className = 'pagination pagination-sm mb-0';
        const item = (label, page, { active = false, disabled = false } = {}) => {
            const li = document.createElement('li');
            li.className = `page-item${active ? ' active' : ''}${disabled ? ' disabled' : ''}`;
            const link = document.createElement('a');
            link.className = 'page-link';
            link.href = '#';
            link.textContent = label;
            link.dataset.page = String(page);
            link.dataset.action = 'click->paged-rows#goTo';
            if (active) {
                link.setAttribute('aria-current', 'page');
            }
            li.append(link);
            list.append(li);
        };
        item('«', current - 1, { disabled: current === 1 });
        for (let page = 1; page <= pages; page++) {
            item(String(page), page, { active: page === current });
        }
        item('»', current + 1, { disabled: current === pages });
        this.pagerTarget.append(list);
    }
}
