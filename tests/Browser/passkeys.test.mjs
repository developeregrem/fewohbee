// Passkeys (webauthn_controller.js, login_controller.js): one is made in the profile and signs in
// on the login page; the field for the user name offers it to the browser's suggestions. The
// browser's own authenticator is a virtual one of the DevTools protocol, which answers without
// asking. Passkeys belong to a domain, never to an IP address: these tests reach the server as
// localhost, the relying party of the test environment (RELYING_PARTY_ID in .env.test).
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { admin, baseUrl as serverUrl, closeDialog, confirmDeletePopover, signedInPage, uiTest } from './support/app.mjs';
import { openPlan } from './support/plan.mjs';
import { createReservation, deleteReservation, showsReservation } from './support/reservation.mjs';

const baseUrl = serverUrl.replace('//127.0.0.1', '//localhost');

let browserPage;
let reservation;
before(async () => {
    // The reservation a link leads to is made and deleted at the server's own address, where the
    // browser keeps a session apart from the one on localhost
    browserPage = await signedInPage({ width: 1440, height: 900 });
    reservation = await createReservation(browserPage);
    await signInWithPassword(browserPage);
    await browserPage.send('WebAuthn.enable');
    await browserPage.send('WebAuthn.addVirtualAuthenticator', {
        options: {
            protocol: 'ctap2',
            transport: 'internal',
            hasResidentKey: true,
            hasUserVerification: true,
            isUserVerified: true,
            automaticPresenceSimulation: true,
        },
    });
});
after(async () => {
    try {
        if (reservation) {
            await openPlan(browserPage);
            await deleteReservation(browserPage, reservation.id);
        }
    } finally {
        await browserPage?.close();
    }
});
const page = () => browserPage;

const passkeyRows = 'section[aria-labelledby="profile-passkeys"] tbody tr';
const loginError = '#login-error';

async function signInWithPassword(page) {
    await page.goto(`${baseUrl}/login`);
    await page.fill('[name="_username"]', admin.username);
    await page.fill('[name="_password"]', admin.password);
    await page.click('form button[type="submit"]');
    await page.waitFor(() => !location.pathname.endsWith('/login'), { timeout: 30000, message: 'The test admin could not sign in.' });
}

/**
 * Resolves once a page other than the login has loaded and its requests are done. The test
 * environment keeps sessions in files without a lock: a request of the start page still running
 * would write back its session over the next page's, CSRF tokens included.
 */
function signedIn(page, message) {
    let loaderId = null;
    const off = page.on('Page.frameNavigated', ({ frame }) => {
        if (!frame.parentId && !new URL(frame.url).pathname.endsWith('/login')) {
            loaderId = frame.loaderId;
        }
    });
    return page.waitForEvent('Page.lifecycleEvent', (event) => event.name === 'networkIdle' && event.loaderId === loaderId, 30000)
        .catch(() => { throw new Error(message); })
        .finally(off);
}

/** Signs out and opens the login; `signingIn` is started before, so it misses no navigation */
async function openLogin(page, signingIn = null) {
    await page.goto(`${baseUrl}/logout`);
    const landing = signingIn?.();
    await page.goto(`${baseUrl}/login`);
    return landing;
}

uiTest('a passkey made in the profile signs in, and one the server no longer knows is refused', page, async (page) => {
    await page.goto(`${baseUrl}/profile/`);
    await page.waitFor('[data-action*="webauthn#register"]');
    const before = await page.count(passkeyRows);
    await page.click('[data-action*="webauthn#register"]');
    await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(passkeyRows)}).length === ${before + 1}`,
        { timeout: 15000, message: 'the profile does not list the new passkey' });

    // The login offers the passkeys to the browser's suggestions in the user name field and waits
    // for one to be picked; the virtual authenticator picks it at once
    await openLogin(page, () => signedIn(page, 'the passkey offered in the suggestions did not sign in'));

    // A browser without those suggestions: the button signs in
    const { identifier } = await page.send('Page.addScriptToEvaluateOnNewDocument', {
        source: 'PublicKeyCredential.isConditionalMediationAvailable = async () => false;',
    });
    await openLogin(page);
    await page.waitFor('[data-action*="webauthn#authenticate"]');
    const landing = signedIn(page, 'the passkey button did not sign in');
    await page.click('[data-action*="webauthn#authenticate"]');
    await landing;

    // Sent to the login by a page: the sign-in leads back to it, not to the start page
    await page.goto(`${baseUrl}/logout`);
    await page.goto(`${baseUrl}/profile/`);
    await page.waitFor('[data-action*="webauthn#authenticate"]');
    const back = signedIn(page, 'the passkey button did not sign in from a linked page');
    await page.click('[data-action*="webauthn#authenticate"]');
    await back;
    assert.equal(await page.evaluate(() => location.pathname), '/profile/');

    // A link to a reservation (email, notification bell) while signed out: after the sign-in the
    // plan opens that reservation
    await page.goto(`${baseUrl}/logout`);
    await page.goto(`${baseUrl}/reservation/?reservation=${reservation.id}`);
    assert.ok(await page.evaluate(() => location.pathname.endsWith('/login')), 'the link did not lead to the login');
    await page.waitFor('[data-action*="webauthn#authenticate"]');
    const linked = signedIn(page, 'the passkey button did not sign in from a link to a reservation');
    await page.click('[data-action*="webauthn#authenticate"]');
    await linked;
    await showsReservation(page, reservation.id);
    await closeDialog(page);
    await page.send('Page.removeScriptToEvaluateOnNewDocument', { identifier });

    // Deleted in the profile, the authenticator still has it: the server refuses it, the login says so
    await page.goto(`${baseUrl}/profile/`);
    await page.waitFor(passkeyRows);
    await page.click(`${passkeyRows}:last-child [data-popover="delete"]`);
    await confirmDeletePopover(page);
    await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(passkeyRows)}).length === ${before}`,
        { message: 'the passkey is still listed' });

    await openLogin(page);
    await page.waitFor(`() => !document.querySelector(${JSON.stringify(loginError)}).classList.contains('d-none')`,
        { message: 'the refused passkey shows no error' });
    assert.ok(await page.evaluate(() => location.pathname.endsWith('/login')), 'the refused passkey signed in');
    assert.equal(await page.attribute('[name="_username"]', 'autocomplete'), 'username webauthn');
});
