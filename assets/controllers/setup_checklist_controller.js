/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { send, serializeForm } from '../js/http.js';

const COOKIE = 'feb_setup';
// One movement for everything that changes its size while the checklist folds
const FOLDING = { duration: 280, easing: 'cubic-bezier(.4, 0, .2, 1)' };
// Steps settled when the checklist was last shown in this tab
const SEEN = 'setup-settled-steps';

/**
 * The setup checklist of the start page (templates/Setup/_checklist.html.twig). It keeps the
 * operator on the start page: what a step adds is saved in the shared dialog, skipping a step
 * exchanges the checklist in place. Progress made since it was last shown is played: the ring
 * around the bee fills and the steps that are new on the list of done ones light up.
 *
 * Without this controller every link and form still works, with a page load.
 */
export default class extends Controller {
    static targets = ['details', 'hero', 'ring', 'step'];

    connect() {
        this.playProgress();
    }

    disconnect() {
        this.dialog?.abort();
    }

    /**
     * Folds or unfolds, and remembers it for the browser session. Left to itself the browser would
     * take the content away at once, so the card stays open until it has folded, looking folded
     * (is-folded) all along. Clicked again on the way, it turns round where it is.
     */
    fold(event) {
        event.preventDefault();
        const card = this.detailsTarget;
        const open = card.classList.contains('is-folded');
        this.keepOpen(open);

        const before = this.sizes();
        this.folding?.forEach((animation) => animation.cancel());
        card.classList.toggle('is-folded', !open);
        card.open = open;
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }
        const after = this.sizes();
        card.open = true;
        this.folding = before.map(({ element, size }, index) => element.animate([size, after[index].size], FOLDING));
        this.folding[0].onfinish = () => {
            card.open = open;
        };
    }

    /** What changes between folded and open, as it is right now; the card comes first */
    sizes() {
        const hero = this.heroTarget;

        return [
            [this.detailsTarget, 'height'],
            [hero, 'height'],
            [hero.querySelector('.setup-ring'), 'width', 'height'],
            [hero.querySelector('.setup-title'), 'fontSize'],
            [hero.querySelector('.setup-lead'), 'height', 'marginTop', 'opacity'],
        ].map(([element, ...properties]) => {
            const style = getComputedStyle(element);

            return { element, size: Object.fromEntries(properties.map((property) => [property, style[property]])) };
        });
    }

    /** The form just opened in the dialog leads back here once saved, not to its own list */
    stayAfterSaving() {
        this.keepOpen(true);
        const { signal } = this.watchDialog();
        document.addEventListener('ajax-form:saved', (event) => {
            event.preventDefault();
            // The whole page: a new room belongs into the plan, and the message is shown
            window.location.reload();
        }, { signal });
    }

    /** The dialog saves on its own, as often as one likes: look again once it closes */
    refreshAfterDialog() {
        this.keepOpen(true);
        this.watchDialog(() => window.location.reload());
    }

    /** Skips a step, takes it up again or puts the checklist away */
    async decide(event) {
        event.preventDefault();
        const form = event.target;
        // Before the request: the answer comes folded or open accordingly
        this.keepOpen(true);
        let html;
        try {
            const response = await send(form.action, { method: 'POST', data: serializeForm(form) });
            if (!response.ok) {
                throw new Error(response.statusText);
            }
            html = await response.text();
        } catch {
            // The plain way shows what is wrong
            form.submit();
            return;
        }
        if (html.trim() === '') {
            document.cookie = `${COOKIE}=; path=${this.cookiePath}; max-age=0; samesite=lax`;
            this.element.remove();
            return;
        }
        const step = form.closest('[data-setup-step]')?.dataset.setupStep;
        const template = document.createElement('template');
        template.innerHTML = html;
        const next = template.content.firstElementChild;
        this.element.replaceWith(next);
        // The button pressed is gone; its successor keeps the place for the keyboard
        next.querySelector(`[data-setup-step="${step}"] button`)?.focus({ preventScroll: true });
    }

    /** Calls `closed` when the open dialog closes; the signal ends with it. */
    watchDialog(closed = () => {}) {
        this.dialog?.abort();
        const dialog = new AbortController();
        this.dialog = dialog;
        document.getElementById('modalCenter')?.addEventListener('hidden.bs.modal', () => {
            dialog.abort();
            // The pause lets the dialog take its back-button history entry off first
            window.setTimeout(closed, 100);
        }, { once: true, signal: dialog.signal });

        return dialog;
    }

    playProgress() {
        const settled = this.stepTargets.filter((step) => step.dataset.setupState !== 'open').map((step) => step.dataset.setupStep);
        const seen = JSON.parse(sessionStorage.getItem(SEEN) || '[]');
        sessionStorage.setItem(SEEN, JSON.stringify(settled));
        const fresh = this.stepTargets.filter((step) => step.dataset.setupState === 'done' && !seen.includes(step.dataset.setupStep));
        if (seen.length === settled.length && fresh.length === 0) {
            return;
        }

        // From where the ring stood to where it stands now
        const ring = this.ringTarget;
        const progress = ring.style.getPropertyValue('--setup-progress');
        ring.style.transition = 'none';
        ring.style.setProperty('--setup-progress', String((seen.length / this.stepTargets.length) * 100));
        ring.getBoundingClientRect();
        ring.style.transition = '';
        ring.style.setProperty('--setup-progress', progress);
        // On the first visit nothing has just been done
        if (seen.length > 0) {
            fresh.forEach((step) => step.classList.add('is-fresh'));
            this.element.classList.toggle('is-cheering', fresh.length > 0);
        }
    }

    keepOpen(open) {
        document.cookie = `${COOKIE}=${open ? 'open' : 'closed'}; path=${this.cookiePath}; samesite=lax`;
    }

    get cookiePath() {
        return document.documentElement.dataset.basePath || '/';
    }
}
