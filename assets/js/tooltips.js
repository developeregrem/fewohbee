/**
 * Bootstrap tooltips ([data-bs-toggle="tooltip"]) for the whole app: set up for whatever comes
 * into the page – the page itself, a dialog, a list loaded anew, the next page of Turbo – and taken
 * down with the element that carries one, so no tooltip stays on screen after its element went
 * away. Controllers do not set tooltips up themselves.
 */
import { Tooltip } from 'bootstrap';

const SELECTOR = '[data-bs-toggle="tooltip"]';

// Fade of a tooltip (.fade, 150 ms) and a little more: a transition still running calls into its
// tooltip when it ends, which must not have been disposed by then
const AFTER_TRANSITION = 300;

function eachTooltip(node, callback) {
    if (!(node instanceof Element)) {
        return;
    }
    if (node.matches(SELECTOR)) {
        callback(node);
    }
    node.querySelectorAll(SELECTOR).forEach(callback);
}

function create(element) {
    Tooltip.getOrCreateInstance(element);
}

function dispose(element) {
    const tooltip = Tooltip.getInstance(element);
    if (!tooltip) {
        return;
    }
    // Off the screen at once; the instance goes once a transition has ended. An element that came
    // back (moved within the page) keeps it, hidden, so it shows again on the next hover.
    tooltip.tip?.remove();
    setTimeout(() => {
        if (element.isConnected) {
            tooltip.hide();
        } else {
            tooltip.dispose();
        }
    }, AFTER_TRANSITION);
}

/** Watches `root` from now on (app.js: once, for the document); returns a function that stops it */
export function watchTooltips(root = document.documentElement) {
    eachTooltip(root, create);
    const observer = new MutationObserver((mutations) => {
        mutations.forEach(({ addedNodes, removedNodes }) => {
            removedNodes.forEach((node) => eachTooltip(node, dispose));
            addedNodes.forEach((node) => {
                if (node.isConnected) {
                    eachTooltip(node, create);
                }
            });
        });
    });
    observer.observe(root, { childList: true, subtree: true });

    return () => observer.disconnect();
}
