// The template editor (template_editor_controller.js) in visual mode, where snippets are clicked in
// from the sidebar without seeing their conditions.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, signedInPage, uiTest } from './support/app.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1280, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const snippet = '[data-content*="appliedPriceRuleNames"]';
const visualText = '[data-template-editor-target="editor"] [contenteditable="true"]';

uiTest('the text for a price rule keeps its condition from the visual to the code mode and back', page, async (page) => {
    // Not saved: a new template left again
    await page.goto(`${baseUrl}/settings/templates/new-page`);
    await page.waitFor(visualText);
    await page.evaluate(() => {
        const types = document.querySelector('#template-type');
        types.value = types.querySelector('[data-template-type-name="TEMPLATE_RESERVATION_PDF"]').value;
        types.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await page.waitFor(`() => document.querySelector('${snippet}')`, { message: 'the snippet is not offered' });
    await page.click('[data-template-editor-target="snippetToggle"]');
    await page.click(snippet);
    await page.waitFor(`() => document.querySelector('${visualText}').textContent.includes('besondere Bedingungen')`, { message: 'the text was not inserted' });

    // A lost condition would show the text to every guest
    const expected = `data-if="'Frühbucher' in appliedPriceRuleNames"`;
    const code = () => document.querySelector('[data-template-editor-target="code"]').value;
    const toggleMode = () => page.click('[data-template-editor-target="modeToggle"]');
    await toggleMode();
    assert.ok((await page.evaluate(code)).includes(expected), `the condition is gone: ${await page.evaluate(code)}`);
    await toggleMode();
    await toggleMode();
    assert.ok((await page.evaluate(code)).includes(expected), 'the condition is gone after switching back and forth');
});
