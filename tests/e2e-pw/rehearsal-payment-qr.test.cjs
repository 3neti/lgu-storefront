const assert = require('node:assert/strict');
const { test } = require('node:test');
const { chromium } = require('playwright');
const waitForPaymentQr = require('./rehearsal-payment-qr.cjs');

test('the rehearsal reveals the loaded QR after Bagisto replaces the server-rendered image', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({ viewport: { width: 800, height: 600 } });
        const alt = 'QR Ph payment instructions';
        const png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j9ZkAAAAASUVORK5CYII=';
        await page.setContent(`<main id="app" style="padding-top:900px"><img id="server" alt="${alt}" src="${png}" width="240" height="240"></main>`);
        const qr = page.getByRole('img', { name: alt });
        await qr.waitFor();
        const ready = waitForPaymentQr(page, { reveal: true });
        await page.evaluate(({ alt, png }) => {
            const app = document.querySelector('#app');
            app.replaceChildren();
            const image = document.createElement('img');
            image.alt = alt;
            image.id = 'mounted';
            image.width = image.height = 240;
            app.append(image);
            app.setAttribute('data-v-app', '');
            requestAnimationFrame(() => { image.src = png; });
        }, { alt, png });
        await ready;
        assert.equal(await qr.getAttribute('id'), 'mounted');
        const bounds = await qr.boundingBox();
        assert.ok(bounds.y >= 0 && bounds.y + bounds.height <= 600);
    } finally {
        await browser.close();
    }
});
