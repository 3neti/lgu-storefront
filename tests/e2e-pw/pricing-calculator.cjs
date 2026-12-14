const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');

async function run() {
    const base = process.env.PERMIT_RECORDING_URL || 'http://127.0.0.1:8765';
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
        await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
        await page.goto(base + '/admin/login');
        await page.locator('[name="email"]').fill('preparer@recording.test');
        await page.locator('[name="password"]').fill('RecordingOnly2026!');
        await page.getByRole('button', { name: /Sign In/ }).first().click();
        await page.waitForURL(url => !url.pathname.endsWith('/login'));
        await page.goto(base + '/admin/permit-workflow/fees');

        const calculator = page.locator('#fee-calculator');
        const sku = calculator.getByLabel('Permit classification');
        const employees = calculator.getByLabel('Employee count');
        const area = calculator.getByLabel('Business floor area (m²)');
        const altered = calculator.getByRole('group', { name: 'Were the premises altered?' });
        const no = altered.getByRole('radio', { name: 'No', exact: true });
        const submit = calculator.getByRole('button', { name: 'Calculate estimate' });
        const breakdown = calculator.getByRole('region', { name: 'Fee breakdown' });
        const total = async amount => {
            await breakdown.getByText('Estimated total', { exact: false }).waitFor();
            assert.match(await breakdown.innerText(), new RegExp(amount));
        };

        assert.equal(await sku.inputValue(), 'MAYOR-MANUFACTURER-1');
        assert.equal(await employees.inputValue(), '1');
        assert.equal(await area.inputValue(), '25.00');
        assert.equal(await no.isChecked(), true);
        assert.match(await sku.locator('option:checked').innerText(), /Micro industry/);
        assert.equal(await calculator.getByLabel('Draft fee rules (JSON)').isVisible(), false);
        await submit.click();
        await total('₱187[.]34');

        await area.fill('100.00');
        await calculator.getByRole('status').getByText('Inputs changed.', { exact: false }).waitFor();
        assert.equal(await breakdown.isVisible(), false);
        await submit.click();
        await total('₱187[.]34');
        await area.fill('100.01');
        await submit.click();
        await total('₱287[.]34');

        await employees.fill('0');
        await submit.click();
        await total('₱262[.]34');
        assert.equal(await employees.inputValue(), '0');

        await sku.selectOption({ label: 'Cottage industry · Manufacturers, importers and producers' });
        assert.equal(await sku.inputValue(), 'MAYOR-MANUFACTURER-2');
        await altered.getByRole('radio', { name: 'Yes', exact: true }).check();
        await submit.click();
        await breakdown.getByText('Required evaluations').waitFor();
        assert.match(await breakdown.innerText(), /Site visit/);
        assert.doesNotMatch(await breakdown.innerText(), /Estimated total/);
        await calculator.getByText(/^Catalogue coverage/).click();
        await calculator.getByRole('region', { name: 'Catalogue pricing coverage' }).getByText('Manufacturers, importers and producers: Cottage industry', { exact: true }).waitFor();

        await sku.selectOption('');
        await employees.fill('');
        await area.fill('');
        await altered.getByRole('radio', { name: 'Yes', exact: true }).evaluate(input => { input.checked = false; });
        await calculator.getByText('Edit draft rules', { exact: true }).click();
        await calculator.getByLabel('Draft fee rules (JSON)').fill('');
        assert.equal(await calculator.locator('form').evaluate(form => form.checkValidity()), true);
        await submit.click();
        await total('₱187[.]34');
        assert.equal(await employees.inputValue(), '1');
        assert.equal(await area.inputValue(), '25.00');

        await area.fill('0.00');
        assert.equal(await area.evaluate(input => input.validity.patternMismatch), true);
        await submit.click();
        assert.equal(await breakdown.isVisible(), false);
        await calculator.getByRole('link', { name: 'Reset sample' }).click();
        await page.waitForURL('**/admin/permit-workflow/fees#fee-calculator');
        assert.equal(await area.inputValue(), '25.00');
        if (process.env.PERMIT_RECORDING_DIR) {
            await submit.click();
            await total('₱187[.]34');
            await page.screenshot({ path: process.env.PERMIT_RECORDING_DIR + '/pricing-calculator.png' });
        }
        console.log('PASS: Calculator defaults, blank fields, zero employees, exact area bands, stale estimates, and office review in Chromium.');
    } finally {
        await browser.close();
    }
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
