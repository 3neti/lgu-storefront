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
        const employees = calculator.locator('#permit-calculator-form').getByLabel('Employee count');
        const area = calculator.locator('#permit-calculator-form').getByLabel('Business floor area (m²)');
        const altered = calculator.getByRole('group', { name: 'Were the premises altered?' });
        const no = altered.getByRole('radio', { name: 'No', exact: true });
        const submit = calculator.getByRole('button', { name: 'Calculate estimate' });
        const breakdown = calculator.getByRole('region', { name: 'Fee breakdown' });
        const total = async amount => {
            await breakdown.getByText('Estimated total', { exact: false }).waitFor();
            assert.match(await breakdown.innerText(), new RegExp(amount));
        };

        await page.getByText('Publishing saves a revision for commissioning.', { exact: false }).waitFor();
        await calculator.getByText('Complete the fee settings above, then click', { exact: false }).waitFor();
        assert.equal(await submit.isVisible(), false);
        await calculator.getByText('Try a sample estimate', { exact: true }).click();
        assert.equal(await submit.isVisible(), true);
        const picker = calculator.getByLabel('Sample assessment');
        await picker.selectOption({ label: 'Seven-line BPLS assessment' });
        const sample = calculator.locator('#permit-bpls-sample');
        await sample.getByText('Estimated total', { exact: false }).waitFor();
        assert.equal(await sample.locator('tbody tr').count(), 7);
        for (const [label, amount] of [
            ['Engineering certificate', '150.00'], ['Health certificate', '100.00'],
            ['Solid waste fee', '2,500.00'], ['Weights and measures fee', '100.00'],
            ['Laminated ID', '25.00'], ['Occupation fee', '100.00'], ['Mayor’s Permit fee', '1,000.00'],
        ]) {
            const row = sample.getByRole('row').filter({ hasText: label });
            assert.equal(await row.getByRole('cell', { name: '₱' + amount, exact: true }).isVisible(), true);
        }
        assert.equal(await sample.getByText('Estimated total ₱3,975.00', { exact: true }).isVisible(), true);
        assert.equal(await submit.isVisible(), false);
        await picker.selectOption({ label: 'Micro industry' });
        assert.equal(await sample.isVisible(), false);
        assert.equal(await submit.isVisible(), true);
        console.log('PASS: Sample picker shows each of the seven BPLS lines and the ₱3,975.00 total.');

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
        await calculator.getByText(/^All catalogue classifications/).click();
        await calculator.getByRole('region', { name: 'All catalogue classifications' }).getByText('Manufacturers, importers and producers: Cottage industry', { exact: true }).waitFor();

        await sku.selectOption('');
        await employees.fill('');
        await area.fill('');
        await altered.getByRole('radio', { name: 'Yes', exact: true }).evaluate(input => { input.checked = false; });
        await calculator.getByText('Edit draft rules (advanced)', { exact: true }).click();
        await calculator.getByLabel('Draft fee rules (JSON)').fill('');
        assert.equal(await calculator.locator('#permit-calculator-form').evaluate(form => form.checkValidity()), true);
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
        assert.equal(await submit.isVisible(), false);
        await calculator.getByText('Try a sample estimate', { exact: true }).click();
        assert.equal(await area.inputValue(), '25.00');
        if (process.env.PERMIT_RECORDING_DIR) {
            await submit.click();
            await total('₱187[.]34');
            await page.screenshot({ path: process.env.PERMIT_RECORDING_DIR + '/pricing-calculator.png' });
        }
        await page.goto(base + '/admin/permit-workflow/fees');
        const editor = page.locator('#permit-fee-settings');
        assert.equal(await editor.locator('input[type="hidden"][name=municipality]').inputValue(), 'browser-test');
        await editor.getByText('Configured LGU', { exact: true }).waitFor();
        assert.equal(await editor.locator('select[name=municipality]').count(), 0);
        await editor.getByLabel('Approved fee source').fill('Test ordinance, Schedule B');
        await editor.getByLabel('Treasury amount (PHP)', { exact: true }).fill('5.05');
        await editor.getByLabel('Fee group name').fill('Manufacturing Services');
        await editor.getByLabel('Shared Engineering fee').selectOption('no_charge');
        await editor.locator('[name="classifications[0][sku]"]').selectOption('MAYOR-MANUFACTURER-1');
        await editor.getByText('Add another classification').click();
        await editor.locator('[name="classifications[1][sku]"]').selectOption('MAYOR-MANUFACTURER-2');
        await editor.getByLabel('Require an Engineering site visit when premises are altered').last().check();
        await editor.getByRole('button', { name: 'Preview fee rules' }).click();
        assert.equal(await calculator.getByText('Try a sample estimate', { exact: true }).count(), 0);
        await calculator.getByText('These estimates use the fee rules you entered.', { exact: false }).waitFor();
        await calculator.getByRole('region', { name: 'Classifications in this draft' }).getByText('₱5.05 estimated').first().waitFor();
        await total('₱5[.]05');
        await sku.selectOption('MAYOR-MANUFACTURER-2');
        await altered.getByRole('radio', { name: 'Yes', exact: true }).check();
        await submit.click();
        await breakdown.getByText('Required evaluations').waitFor();
        assert.match(await breakdown.innerText(), /₱5[.]05/);
        await page.getByRole('button', { name: 'Review for publication' }).click();
        await page.getByRole('heading', { name: 'Review fees for Browser Test' }).waitFor();
        await page.getByRole('link', { name: /Back to edit/ }).click();
        assert.equal(await editor.getByLabel('Fee group name').inputValue(), 'Manufacturing Services');
        await editor.getByRole('button', { name: 'Preview fee rules' }).click();
        await total('₱5[.]05');
        await page.getByRole('button', { name: 'Review for publication' }).click();
        await page.getByRole('button', { name: 'Publish rule revision' }).click();
        await page.getByRole('status').getByText(/Published rule revision/).waitFor();
        console.log('PASS: Edited, previewed and published the fixed-fee rules in Chromium.');

        await page.goto(base + '/admin/permit-workflow/fees');
        await calculator.getByText('Try a sample estimate', { exact: true }).click();
        await picker.selectOption('multi-lob');
        const multi = calculator.locator('#permit-multi-lob-sample');
        const fish = multi.getByRole('checkbox', { name: 'Fresh Fish Retailer' });
        const egg = multi.getByRole('checkbox', { name: 'Egg Dealer' });
        const calculate = multi.getByRole('button', { name: 'Calculate combined estimate' });
        const verifyBill = async (amount, rowCount) => {
            const bill = multi.getByRole('region', { name: 'Fee breakdown' });
            await bill.getByText('Estimated total ₱' + amount, { exact: true }).waitFor();
            assert.equal(await bill.locator('tbody tr').count(), rowCount);
            assert.equal(await bill.getByRole('row').filter({ hasText: 'Laminated ID' }).count(), 1);
        };
        await egg.uncheck();
        await calculate.click();
        await verifyBill('3,975.00', 7);
        await fish.uncheck();
        await egg.check();
        await calculate.click();
        await verifyBill('3,975.00', 7);
        await fish.check();
        await calculate.click();
        await verifyBill('4,975.00', 8);
        await multi.getByLabel('Employee count').fill('2');
        await calculate.click();
        await verifyBill('5,000.00', 8);
        await multi.getByLabel('Health fee scenario').selectOption('pending');
        await calculate.click();
        await multi.getByText('Known subtotal ₱4,900.00', { exact: true }).waitFor();
        assert.equal(await multi.getByText('Estimated total', { exact: false }).count(), 0);
        console.log('PASS: Fresh Fish Retailer, Egg Dealer, shared charges, employee scaling, and pending Health review.');


        console.log('PASS: Calculator defaults, blank fields, zero employees, exact area bands, stale estimates, and office review in Chromium.');
    } finally {
        await browser.close();
    }
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
