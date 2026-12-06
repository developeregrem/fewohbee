// Images of a room category on a phone (room_category_images_controller.js): HTML drag and drop
// follows the mouse only, so a finger held on a tile lifts it and drags it to its new place; the
// order is saved. A quick swipe scrolls and moves nothing.
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, confirmDeletePopover, signedInPage, uiTest, waitForDialog } from './support/app.mjs';

// The smallest PNG there is, 1 × 1 pixel
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');

let browserPage;
let folder;
before(async () => {
    folder = mkdtempSync(join(tmpdir(), 'fewohbee-images-'));
    browserPage = await signedInPage({ width: 390, height: 844, touch: true });
});
after(async () => {
    await browserPage?.close();
    rmSync(folder, { recursive: true, force: true });
});
const page = () => browserPage;

const tiles = '[data-room-category-images-target="grid"] > [data-image-id]';
const order = (page) => page.evaluate((selector) => [...document.querySelectorAll(selector)].map((tile) => tile.dataset.imageId), tiles);

async function openImages(page) {
    await page.goto(`${baseUrl}/settings/category/`);
    await page.waitFor('[data-row-link-target="link"]');
    await page.tap('[data-row-link-target="link"]');
    await waitForDialog(page);
    await page.tap('#rc-tab-images');
    await page.waitFor('#rc-pane-images.active.show');
}

async function upload(page, names) {
    const files = names.map((name) => {
        const file = join(folder, name);
        writeFileSync(file, png);
        return file;
    });
    const { result } = await page.send('Runtime.evaluate', {
        expression: 'document.querySelector(\'[data-room-category-images-target="fileInput"]\')',
    });
    await page.send('DOM.setFileInputFiles', { objectId: result.objectId, files });
}

uiTest('a long press lifts an image and a drag puts it elsewhere; the order is kept', page, async (page) => {
    await openImages(page);
    const before = (await order(page)).length;
    await upload(page, ['first.png', 'second.png', 'third.png']);
    await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(tiles)}).length === ${before + 3}`,
        { message: 'the uploaded images are not shown' });
    assert.ok(!(await page.evaluate(() => document.querySelector('.rc-img-reorder-hint').hidden)), 'no hint how to reorder');
    const uploaded = await order(page);

    // A quick swipe over the images scrolls; nothing moves
    await page.swipe(`${tiles}:nth-child(1) .rc-image-frame`, { dy: -120 });
    assert.deepEqual(await order(page), uploaded, 'a swipe moved an image');

    // Held and dragged, the first goes behind the third
    const [first, second, third, ...rest] = uploaded;
    await page.longPressDrag(`${tiles}:nth-child(1) .rc-image-frame`, `${tiles}:nth-child(3) .rc-image-frame`);
    assert.deepEqual(await order(page), [second, third, first, ...rest]);
    assert.equal(await page.count(`${tiles}.is-lifted`), 0, 'the image is still lifted');

    // Saved: opened again, the images come in the new order
    await closeDialog(page);
    await openImages(page);
    await page.waitFor(tiles);
    assert.deepEqual(await order(page), [second, third, first, ...rest], 'the new order was not saved');

    // The test images go again
    for (let i = 0; i < 3; i++) {
        const count = (await order(page)).length;
        await page.tap(`${tiles}:last-child [data-popover="delete"]`);
        await confirmDeletePopover(page);
        await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(tiles)}).length === ${count - 1}`);
        // The confirmation fades out over the next tile's trash can; a tap now would land on it
        await page.waitFor(() => !document.querySelector('.popover'));
    }
});
