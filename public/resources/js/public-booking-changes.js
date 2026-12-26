/**
 * Hides the offer or the summary once it no longer matches what the guest entered.
 *
 * Plain JS on purpose: the public booking page is served without AssetMapper, so no
 * Stimulus controller is available here. Shared by both themes.
 *
 * All steps sit on one page, but steps 2 and 3 are what the server built for the values
 * posted with them. A guest who then picks another accommodation or period would keep
 * reading the old summary above the booking button. So a change in step 1 hides
 * everything below it, a change in step 2 hides the summary, and a hint names the way on.
 * Taking the change back brings the steps back, with whatever was typed in them.
 *
 * The server refuses a submit that does not match its summary either way; this only
 * keeps the guest from getting there.
 *
 * Expected markup: the wrappers `data-fhb-search`, `data-fhb-offer` and, inside the
 * offer, `data-fhb-details`; the button `data-fhb-refresh`; one hint for each scope,
 * `data-fhb-changed-hint="search|selection"`, with its wording in `data-fhb-changed-text`.
 * The step indicator (`.fhb-step`, modern theme only) goes back along with the page.
 */
(function () {
    'use strict';

    /** The value the server rendered, whatever a browser restored or a script set since. */
    function renderedValue(field) {
        if (field.type === 'checkbox') {
            return field.defaultChecked ? field.value : '';
        }
        if (field.tagName === 'SELECT') {
            var options = Array.from(field.options);
            var preset = options.filter(function (option) { return option.defaultSelected; })[0] || options[0];
            return preset ? preset.value : '';
        }
        // For hidden fields this is the current value: they have no other.
        return field.defaultValue;
    }

    function currentValue(field) {
        return field.type === 'checkbox' && !field.checked ? '' : field.value;
    }

    /** Names and values of the fields the server reads from a part of the form. */
    function read(part, except, valueOf) {
        var values = [];
        part.querySelectorAll('input[name], select[name]').forEach(function (field) {
            // The number of beds follows from the guests, which are compared themselves.
            if (field.dataset.pgcTarget === 'personsInput' || (except && except.contains(field))) {
                return;
            }
            values.push([field.name, valueOf(field)]);
        });
        return JSON.stringify(values);
    }

    function init(form) {
        var search = form.querySelector('[data-fhb-search]');
        var offer = form.querySelector('[data-fhb-offer]');
        if (!search || !offer) {
            return;
        }

        var details = offer.querySelector('[data-fhb-details]');
        var refresh = form.querySelector('[data-fhb-refresh]');
        var refreshWasPrimary = refresh !== null && refresh.classList.contains('btn-primary');
        var steps = Array.from(document.querySelectorAll('.fhb-step'));
        var renderedStep = steps.findIndex(function (step) { return step.classList.contains('is-active'); });
        var offeredFor = read(search, null, renderedValue);
        var summarisedFor = details ? read(offer, details, renderedValue) : null;

        function hint(scope, shown) {
            var element = form.querySelector('[data-fhb-changed-hint="' + scope + '"]');
            if (!element) {
                return;
            }
            var text = shown ? element.dataset.fhbChangedText : '';
            // Only on a change: screen readers announce every write to a live region.
            if (element.textContent !== text) {
                element.textContent = text;
            }
        }

        function showStep(current) {
            steps.forEach(function (step, index) {
                step.classList.toggle('is-active', index === current);
                step.classList.toggle('is-done', index < current);
                if (index === current) {
                    step.setAttribute('aria-current', 'step');
                } else {
                    step.removeAttribute('aria-current');
                }
            });
        }

        function render() {
            var searchChanged = read(search, null, currentValue) !== offeredFor;
            var selectionChanged = details !== null && read(offer, details, currentValue) !== summarisedFor;

            offer.hidden = searchChanged;
            hint('search', searchChanged);
            if (details) {
                details.hidden = selectionChanged;
                hint('selection', selectionChanged);
            }

            showStep(searchChanged ? 0 : (selectionChanged ? 1 : renderedStep));

            if (refresh) {
                refresh.classList.toggle('btn-primary', searchChanged || refreshWasPrimary);
                refresh.classList.toggle('btn-outline-primary', !searchChanged && !refreshWasPrimary);
            }
            // The guest details are required for booking, not for getting a new offer or
            // summary. Hidden and still empty, they would block these buttons without a word.
            form.querySelectorAll('[data-fhb-refresh], [data-fhb-continue]').forEach(function (button) {
                button.formNoValidate = details !== null && (searchChanged || selectionChanged);
            });
        }

        form.addEventListener('input', render);
        form.addEventListener('change', render);
        // The calendar sets the accommodation in a hidden field, which fires no event.
        document.addEventListener('fhb:room-changed', render);
        // Browsers put typed values back on reload, after this script has run.
        window.addEventListener('pageshow', render);
        render();
    }

    function boot() {
        document.querySelectorAll('form').forEach(init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot, { once: true });
    } else {
        boot();
    }
})();
