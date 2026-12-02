// Theme and colour scheme (theme_controller.js, App\Twig\ThemeExtension): the page starts in the
// chosen scheme as rendered by the server, and "automatic" follows the device.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, signedInPage, uiTest } from './support/app.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1280, height: 900 });
});
after(async () => {
    // The test admin keeps the light scheme for the other tests
    await saveAppearance(browserPage, { scheme: 'light', theme: '' }).catch(() => {});
    await browserPage?.close();
});
const page = () => browserPage;

async function saveAppearance(page, { scheme, theme }) {
    await page.goto(`${baseUrl}/profile/`);
    await page.evaluate((scheme, theme) => {
        document.querySelector('[name="profile_appearance[themePreference]"]').value = scheme;
        document.querySelector(`[name="profile_appearance[theme]"][value="${theme}"]`).checked = true;
    }, scheme, theme);
    const loaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.click('form[name="profile_appearance"] button[type="submit"]');
    await loaded;
}

/** The scheme the server put into the page, before any script could change it */
function servedScheme(page) {
    return page.evaluate(async () => {
        const html = await (await fetch(location.href)).text();
        return html.match(/<html[^>]*data-bs-theme="(\w+)"/)[1];
    });
}

uiTest('a theme chosen in the profile applies to every page', page, async (page) => {
    await saveAppearance(page, { scheme: 'light', theme: 'forest' });

    await page.goto(`${baseUrl}/customers/`);
    assert.equal(await page.attribute('html', 'data-theme'), 'forest');
    assert.equal(await page.attribute('html', 'data-bs-theme'), 'light');
});

uiTest('"automatic" follows the device, also on the next page from the server', page, async (page) => {
    await page.setColorScheme('dark');
    await saveAppearance(page, { scheme: 'auto', theme: '' });

    await page.goto(`${baseUrl}/customers/`);
    assert.equal(await page.attribute('html', 'data-bs-theme'), 'dark');
    assert.equal(await servedScheme(page), 'dark', 'the server did not render the remembered scheme');

    // The device switches while the page is open
    await page.setColorScheme('light');
    await page.waitFor(() => document.documentElement.dataset.bsTheme === 'light');
    assert.equal(await servedScheme(page), 'light');
    await page.setColorScheme('');
});
