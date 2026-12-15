const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');

const base = process.env.PERMIT_RECORDING_URL;
const fixture = (...args) => JSON.parse(execFileSync('php', ['tests/e2e-pw/permit-commerce-fixture.php', ...args], { encoding: 'utf8' }));

async function run() {
    const data = fixture('seed');
    const browser = await chromium.launch();
    try {
        const login = async (path, email) => {
            const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
            page.setDefaultTimeout(12_000);
            await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
            await page.goto(base + path);
            await page.locator('[name=email]').fill(email);
            await page.locator('[name=password]').fill('RecordingOnly2026!');
            await page.getByRole('button', { name: /Sign In/ }).first().click();
            await page.waitForURL(url => !url.pathname.endsWith('/login'));
            return page;
        };

        const owner = await login('/customer/login', 'commerce-owner@recording.test');
        await owner.goto(base + data.customerOrderUrl);
        await owner.getByText(/₱\s*3,975\.00/).first().waitFor();
        await owner.getByText('FEE-ENGINEERING-CERTIFICATE', { exact: true }).filter({ visible: true }).first().waitFor();
        assert.match(await owner.locator('body').innerText(), /₱\s*150\.00/);

        await owner.goto(base + '/permit-payments/' + data.payment);
        await owner.getByText(/3,?975\.00/).first().waitFor();
        await owner.getByRole('button', { name: /Generate QR Ph/ }).click();
        await owner.getByRole('img', { name: 'QR Ph payment instructions' }).waitFor();
        await owner.getByRole('button', { name: /Check payment status/ }).click();
        await owner.getByText(/Payment confirmed by the provider/).waitFor();
        const invoice = fixture('invoice', data.order, data.payment);
        assert.equal(Number(invoice.total), 3975);
        assert.equal(fixture('invoice', data.order, data.payment).id, invoice.id);

        const admin = await login('/admin/login', 'preparer@recording.test');
        await admin.goto(base + data.adminOrderUrl);
        for (const sku of ['ENGINEERING-CERTIFICATE', 'HEALTH-CERTIFICATE', 'SOLID-WASTE', 'WEIGHTS-MEASURES', 'LAMINATED-ID', 'OCCUPATION', 'MAYORS-PERMIT']) {
            await admin.getByText('FEE-' + sku, { exact: false }).filter({ visible: true }).first().waitFor();
        }
        await admin.getByText(/₱\s*3,975\.00/).first().waitFor();
        const adminInvoice = admin.locator('a[href$="/sales/invoices/view/' + invoice.id + '"]');
        if (! await adminInvoice.isVisible()) {
            await admin.getByText(/^Invoices \(1\)$/).click();
        }
        await adminInvoice.click();
        await admin.getByText(/₱\s*3,975\.00/).first().waitFor();

        await owner.goto(base + data.customerOrderUrl);
        await owner.getByText('Invoices', { exact: true }).filter({ visible: true }).last().click();
        const download = owner.locator('a[href$="/print/Invoice/' + invoice.id + '"]').filter({ visible: true }).first();
        await download.waitFor();
        const pdf = await owner.request.get(new URL(await download.getAttribute('href'), base).href);
        assert.equal(pdf.status(), 200);
        assert.equal((await pdf.body()).subarray(0, 5).toString(), '%PDF-');

        const other = await login('/customer/login', 'commerce-other@recording.test');
        assert.equal((await other.goto(base + data.customerOrderUrl)).status(), 404);
        console.log('PASS: Native Bagisto order and paid invoice, exact simulated QR Ph, and applicant ownership.');
    } finally {
        await browser.close();
    }
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
