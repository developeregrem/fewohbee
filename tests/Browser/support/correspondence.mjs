// The documents of a reservation in its dialog: a new one from the details, on to the templates.
import assert from 'node:assert/strict';
import { byText, controllersLoaded } from './app.mjs';

/** The details' tab of documents */
export async function openCorrespondence(page, { tap = false } = {}) {
    await (tap ? page.tap('#modal-content-ajax a[href="#correspondence"]') : page.click('#modal-content-ajax a[href="#correspondence"]'));
    await page.waitFor('#correspondence.active');
}

/** From the details: a new document for the reservation shown alone, on to the templates */
export async function newDocument(page, { tap = false } = {}) {
    const press = (selector) => (tap ? page.tap(selector) : page.click(selector));
    await openCorrespondence(page, { tap });
    await press('#correspondence [data-url$="/correspondence/select/reservation"]');
    const next = '#modal-content-ajax .modal-footer [data-url$="/reservation/select/template"]';
    await page.waitFor(next);
    assert.equal(await page.count('#modal-content-ajax .modal-body .list-group-item'), 1, 'not the reservation alone');
    await press(next);
    await page.waitFor('#modal-content-ajax [data-url*="/reservation/select/template/"]');
}

/** Picks a template of the list by name; resolves once its form is shown */
export async function pickTemplate(page, name, { tap = false } = {}) {
    const template = await byText(page, '#modal-content-ajax .list-group-item[data-url*="/reservation/select/template/"]', name);
    await controllersLoaded(page, 'correspondence');
    await (tap ? page.tap(template) : page.click(template));
    await page.waitFor('#template-form #template-subject');
}
