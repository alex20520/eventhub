import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(new URL('../../frontend/package.json', import.meta.url));
const { chromium } = require('playwright');
const base = process.env.BITRIX_UI_URL || 'http://localhost:8088';
const id = process.env.BITRIX_UI_EVENT_ID || '1';
const block = process.env.BITRIX_UI_BLOCK_ID || '1';
const browser = await chromium.launch({ headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    await page.goto(`${base}/bitrix/admin/login.php`);
    const sessid = await page.locator('input[name="sessid"]').first().inputValue();
    await page.request.post(`${base}/bitrix/admin/login.php`, {
        form: {
            AUTH_FORM: 'Y', TYPE: 'AUTH', Login: '1', sessid,
            USER_LOGIN: process.env.BITRIX_ORGANIZER_LOGIN || 'organizer',
            USER_PASSWORD: process.env.BITRIX_ORGANIZER_PASSWORD || 'EventHub-organizer-2026!',
        },
    });
    await page.goto(`${base}/bitrix/admin/iblock_element_edit.php?lang=ru&type=eventhub&IBLOCK_ID=${encodeURIComponent(block)}&ID=${encodeURIComponent(id)}`);
    const editor = page.locator('[data-programme-editor]');
    await editor.waitFor({ state: 'attached' });
    await page.waitForFunction(() => document.querySelector('[data-programme-editor]')?.dataset.ready === '1');
    // The CMS may keep the properties tab hidden until it is selected.
    const tab = page.locator('.adm-detail-tab').filter({ hasText: 'Свойства' });
    if (await tab.count()) await tab.first().click();
    await editor.locator('[data-programme-state]').selectOption('items');
    const rows = editor.locator('[data-programme-rows] > [data-programme-row]');
    // Only browser-local edits: no save is performed and source data stays intact.
    while (await rows.count()) await rows.last().locator('[data-programme-remove]').click();
    const count = editor.locator('[data-programme-count]');
    assert.equal(await count.inputValue(), '0');
    await editor.locator('[data-programme-add]').click();
    await editor.locator('[data-programme-add]').click();
    assert.equal(await count.inputValue(), '2');
    await rows.nth(0).locator('textarea[name$="[ru][title]"]').fill('First');
    await rows.nth(1).locator('textarea[name$="[ru][title]"]').fill('Second');
    assert.equal(await rows.nth(0).locator('[data-programme-up]').isDisabled(), true);
    assert.equal(await rows.nth(1).locator('[data-programme-down]').isDisabled(), true);
    await rows.nth(1).locator('[data-programme-up]').click();
    assert.equal(await count.inputValue(), '2');
    assert.equal(await rows.nth(0).locator('textarea[name$="[ru][title]"]').inputValue(), 'Second');
    await rows.nth(0).locator('[data-programme-down]').click();
    assert.equal(await rows.nth(0).locator('textarea[name$="[ru][title]"]').inputValue(), 'First');
    await rows.nth(0).locator('[data-programme-remove]').click();
    assert.equal(await count.inputValue(), '1');
    await editor.locator('[data-programme-add]').click();
    assert.equal(await count.inputValue(), '2');
    const names = await rows.locator('input[name$="[id]"]').evaluateAll(nodes => nodes.map(node => node.name));
    assert.equal(new Set(names).size, names.length);
    await editor.locator('[data-programme-state]').selectOption('null');
    assert.equal(await count.inputValue(), '2');
    assert.equal(await editor.locator('[data-programme-add]').isDisabled(), true);
    assert.equal(await rows.first().locator('textarea').first().isDisabled(), true);
    await editor.locator('[data-programme-state]').selectOption('items');
    assert.equal(await rows.first().locator('textarea').first().isDisabled(), false);
    await page.screenshot({ path: '/tmp/eventhub-programme-editor.png', fullPage: true });
    console.log('PASS: real CMS browser controls (add, up/down, remove, row count, unique names, null/items); no data saved');
} finally {
    await browser.close();
}
