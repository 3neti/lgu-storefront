const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const crypto = require('node:crypto');

const base = process.env.PERMIT_RECORDING_URL || 'http://127.0.0.1:8765';
const password = 'RecordingOnly2026!';

async function customer(browser, email, start) {
    const context = await browser.newContext({ acceptDownloads: true });
    await context.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    const fill = (name, value) => page.locator(`[name="${name}"]`).first().fill(value);
    const button = name => page.getByRole('button', { name }).first();
    let applicationUrl;
    if (start) {
        await page.goto(base);
        await page.getByText('Manufacturers, importers and producers', { exact: false }).first().click();
        await page.getByRole('link', { name: /Micro industry/ }).first().click();
        const href = await page.getByRole('link', { name: /Start an application/ }).first().getAttribute('href');
        const application = new URL(href, base);
        assert.equal(application.searchParams.get('fee'), 'MAYOR-MANUFACTURER-1');
        applicationUrl = base + application.pathname + application.search;
    }
    await page.goto(base + '/customer/register');
    await fill('first_name', 'Test');
    await fill('last_name', 'Applicant');
    await fill('email', email);
    await fill('password', password);
    await fill('password_confirmation', password);
    await button(/Register/).click();
    await page.waitForURL('**/customer/login**');
    await fill('email', email);
    await fill('password', password);
    await button(/Sign In/).click();
    await page.waitForURL(url => !url.pathname.endsWith('/login'));
    if (applicationUrl) await page.goto(applicationUrl);
    return { context, page, fill, button };
}

async function download(page, name) {
    const link = page.getByRole('link', { name, exact: true });
    const href = await link.getAttribute('href');
    const [file] = await Promise.all([page.waitForEvent('download'), link.click()]);
    const data = await fs.readFile(await file.path());
    assert.equal(data.subarray(0, 5).toString(), '%PDF-');
    assert.match(file.suggestedFilename(), /\.pdf$/);
    return { href, hash: crypto.createHash('sha256').update(data).digest('hex') };
}

(async () => {
    const browser = await chromium.launch();
    try {
        const owner = await customer(browser, 'instant-owner@recording.test', true);
        const { page, fill, button } = owner;
        await page.waitForURL('**/business-permits/new**');
        for (const [name, value] of Object.entries({
            business_name: 'TEST ONLY Instant Checkout', owner_name: 'Test Applicant',
            business_address: 'Test address', nature_of_business: 'Test service', contact_number: '0000000000',
        })) await fill(name, value);
        await button(/Save draft/).click();
        await button(/Submit for review/).click();
        await page.waitForURL('**/permit-payments/*');
        await page.locator('.civic-fee-card__amount').getByText('₱12.34', { exact: true }).waitFor();
        await page.getByRole('region', { name: 'Review your approved assessment' }).getByText('₱12.34', { exact: true }).waitFor();
        await button(/Generate QR Ph/).click();
        await page.getByRole('img', { name: 'QR Ph payment instructions' }).waitFor();
        const tick = async () => {
            const response = await owner.context.request.post(base + '/__instant_tick');
            assert.equal(response.status(), 200);
            return response.json();
        };
        const expected = { payments: 1, receipts: 1, permits: 1, allocations: 1 };
        assert.deepEqual(await tick(), expected);
        await page.reload();
        const permit = await download(page, 'Download permit');
        const receipt = await download(page, 'Download official receipt');
        for (let attempt = 0; attempt < 3; attempt++) {
            await page.reload();
            assert.deepEqual(await download(page, 'Download permit'), permit);
            assert.deepEqual(await download(page, 'Download official receipt'), receipt);
        }
        assert.deepEqual(await tick(), expected);
        const outsider = await customer(browser, 'instant-outsider@recording.test', false);
        for (const document of [permit, receipt]) {
            const response = await outsider.context.request.get(document.href, { maxRedirects: 0 });
            assert.equal(response.status(), 404);
        }
        console.log('PASS: Browser checkout, simulated background QR Ph reconciliation, both PDF downloads, three refreshes, single fulfillment, and cross-account denial.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
