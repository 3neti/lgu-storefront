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

async function commissioned(browser, owner) {
    const state = async () => {
        const response = await owner.context.request.get(base + '/__commissioned_state');
        assert.equal(response.status(), 200);
        return response.json();
    };
    const [ordinary] = await state();
    assert.equal(ordinary.fee_sku, 'MAYOR-MANUFACTURER-1');
    assert.equal(ordinary.office_name, null);
    assert.equal(ordinary.payment_status, 'provider_confirmed');

    const { page, fill, button } = owner;
    await page.goto(base + '/business-permits/new?fee=MAYOR-MANUFACTURER-2');
    for (const [name, value] of Object.entries({
        business_name: 'TEST ONLY Altered Premises', owner_name: 'Test Applicant',
        business_address: 'Test address', nature_of_business: 'Test service', contact_number: '0000000000',
    })) await fill(name, value);
    await button(/Save draft/).click();
    const application = page.url();
    const id = application.match(/business-permits\/(\d+)\/edit/)[1];
    await page.getByRole('radio', { name: 'Yes', exact: true }).check();
    const info = await button(/Submit for review/).evaluate(button => ({
        action: button.form?.action, method: button.form?.method, value: button.form?.elements.namedItem('premises_altered')?.value,
        valid: button.form?.checkValidity(),
    }));
    assert.equal(info.value, 'yes', JSON.stringify(info));
    assert.equal(info.valid, true, JSON.stringify(info));
    const [submission] = await Promise.all([
        page.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith('/submit'), { timeout: 8000 }),
        button(/Submit for review/).click(),
    ]);
    assert.equal(submission.status(), 302, await submission.text().catch(() => ''));
    await page.waitForLoadState();
    assert.ok((await page.locator('body').innerText()).includes('Your application has been submitted for review.'), await page.locator('body').innerText());
    assert.equal(await page.getByRole('link', { name: /Review assessment and payment/ }).count(), 0);

    const staff = async (role) => {
        const context = await browser.newContext();
        await context.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
        const tab = await context.newPage();
        await tab.goto(base + '/admin/login');
        await tab.locator('[name="email"]').fill(role + '@recording.test');
        await tab.locator('[name="password"]').fill(password);
        await tab.getByRole('button', { name: /Sign In/ }).first().click();
        await tab.waitForURL(url => !url.pathname.endsWith('/login'));
        return tab;
    };
    const click = (tab, name) => tab.getByRole('button', { name }).first().click();
    const preparer = await staff('preparer');
    const reviewResponse = await preparer.goto(base + '/admin/business-permits/' + id);
    assert.equal(reviewResponse.status(), 200, await preparer.locator('body').innerText());
    assert.ok(await preparer.getByRole('button', { name: /Start review/ }).count(), await preparer.locator('body').innerText());
    await click(preparer, /Start review/);
    await click(preparer, /Complete review/);

    const [, pending] = await state();
    assert.equal(pending.fee_sku, 'MAYOR-MANUFACTURER-2');
    assert.equal(pending.revision_id, ordinary.revision_id);
    assert.equal(pending.office_name, 'Engineering');
    assert.equal(pending.ordered_at, null);
    assert.equal(pending.payment_status, null);
    await page.reload();
    assert.equal(await page.getByRole('link', { name: /Review assessment and payment/ }).count(), 0);
    await preparer.goto(base + '/admin/permit-assessments');
    await click(preparer, /Start assessment/);
    await preparer.getByText('Complete the previous workflow tasks before starting assessment.', { exact: true }).waitFor();

    const engineer = await staff('approver');
    await engineer.goto(base + '/admin/business-permits/' + id + '/offices');
    await engineer.getByText('Site visit:', { exact: false }).waitFor();
    await engineer.locator('[name="amount"]').fill('0.00');
    await engineer.locator('[name="reference"]').fill('Simulated site visit completed');
    await click(engineer, /Record office outcome/);
    await engineer.getByText('Office work recorded.').waitFor();
    await preparer.goto(base + '/admin/permit-assessments');
    await click(preparer, /Start assessment/);
    await click(preparer, /Submit and lock/);
    await preparer.getByText('Submitted for verification', { exact: false }).first().waitFor();
    const assessment = preparer.url();
    const verifier = await staff('verifier');
    await verifier.goto(assessment);
    await click(verifier, /Verify snapshot/);
    await engineer.goto(assessment);
    await click(engineer, /Approve assessment/);
    await preparer.goto(assessment);
    await click(preparer, /Prepare payment request/);

    await page.goto(application);
    await page.getByRole('link', { name: /Review assessment and payment/ }).click();
    await click(page, /Generate QR Ph/);
    await page.getByRole('img', { name: 'QR Ph payment instructions' }).waitFor();
    await click(page, /Check payment status/);
    await page.getByText('Payment confirmed by the provider', { exact: false }).waitFor();
    const rows = await state();
    assert.equal(rows.length, 2);
    assert.ok(rows[1].ordered_at);
    assert.equal(rows[1].payment_status, 'provider_confirmed');
    console.log('PASS: Ordinary SKU had no office work; altered premises waited for Engineering before assessment and simulated QR Ph payment.');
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
        if (process.env.PERMIT_RECORDING_PROFILE === 'commissioned') await commissioned(browser, owner);
        console.log('PASS: Browser checkout, simulated background QR Ph reconciliation, both PDF downloads, three refreshes, single fulfillment, and cross-account denial.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
