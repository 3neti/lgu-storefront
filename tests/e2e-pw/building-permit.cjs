const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const base = process.env.PERMIT_RECORDING_URL;
const evidence = process.env.PERMIT_RECORDING_DIR;
const corrections = process.env.PERMIT_RECORDING_PROFILE === 'building-corrections';
const fixture = JSON.parse(fs.readFileSync(path.join(evidence, 'Building rehearsal fixture.json')));
const button = (page, name) => page.getByRole('button', { name });
const field = (page, name) => page.locator(`[name="${name}"]`);
const screenshot = (page, name) => page.screenshot({ path: path.join(evidence, name), fullPage: true });

async function capturePdf(page, label, fileName) {
    const link = page.getByRole('link', { name: label, exact: true });
    const url = new URL(await link.getAttribute('href'), base).href;
    const response = await page.request.get(url);
    assert.equal(response.status(), 200);
    assert.match(response.headers()['content-type'], /^application\/pdf/);
    const bytes = await response.body();
    assert.equal(bytes.subarray(0, 5).toString(), '%PDF-');
    const file = path.join(evidence, fileName);
    fs.writeFileSync(file, bytes);
    return { url, file, text: execFileSync('pdftotext', ['-layout', file, '-'], { encoding: 'utf8' }) };
}

async function rejectWrite(page, endpoint, message) {
    const cookie = (await page.context().cookies(base)).find(({ name }) => name === 'XSRF-TOKEN');
    assert.ok(cookie, 'The browser session must have a CSRF cookie');
    const result = await page.request.post(base + endpoint, {
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(cookie.value) },
    });
    assert.equal(result.status(), 422);
    assert.match(await result.text(), message);
}

async function replaceSitePlan(admin, engineer, customer, otherCustomer, application, officeUrl, paymentLink) {
    const reason = 'Show the lot dimensions on the site plan.';
    await field(engineer, 'kind').selectOption('site_plan');
    await engineer.getByLabel('Reason for replacement', { exact: true }).fill(reason);
    await button(engineer, 'Request document replacement').click();
    await engineer.getByText('Document correction requested.', { exact: true }).waitFor();
    const history = engineer.getByRole('region', { name: 'Document correction history' });
    await history.getByText('Awaiting applicant replacement', { exact: true }).waitFor();
    await history.getByText(reason, { exact: true }).waitFor();
    assert.equal(await button(engineer, 'Record office outcome').count(), 0);
    await rejectWrite(admin, '/admin/permit-assessments/applications/' + application, /office|assessment/i);

    await customer.reload();
    const prompt = customer.getByRole('region', { name: 'Engineering requested a replacement' });
    await prompt.getByText(new RegExp(reason.replace('.', '\\.'))).waitFor();
    assert.equal(await paymentLink.count(), 0);
    await screenshot(customer, '02a-building-correction-request.png');
    const form = prompt.locator('form');
    const action = await form.getAttribute('action');
    const correction = Number(await field(form, 'correction').inputValue());
    const outsiderToken = await otherCustomer.locator('input[name="_token"]').first().inputValue();
    assert.equal((await otherCustomer.request.post(action, { form: { _token: outsiderToken } })).status(), 404);
    await prompt.getByLabel('Replacement PDF (up to 2 MB)').setInputFiles(path.join(evidence, 'site_plan_revised.pdf'));
    await button(prompt, 'Submit replacement to Engineering').click();
    await customer.getByText('Replacement document submitted for Engineering review.', { exact: true }).waitFor();
    await customer.getByText(/Waiting for Engineering.*Payment is unavailable/).waitFor();
    assert.equal(await paymentLink.count(), 0);
    await rejectWrite(admin, '/admin/permit-assessments/applications/' + application, /office|assessment/i);

    await engineer.goto(base + '/admin/permit-office-inbox');
    await engineer.getByRole('link', { name: 'Building smoke project · Engineering', exact: true }).click();
    await engineer.waitForURL(officeUrl);
    for (const [label, expected] of [
        ['Original PDF', 'site_plan.pdf'],
        ['Replacement PDF', 'site_plan_revised.pdf'],
    ]) {
        const url = await history.getByRole('link', { name: label, exact: true }).getAttribute('href');
        const response = await engineer.request.get(url);
        assert.equal(response.status(), 200);
        assert.deepEqual(await response.body(), fs.readFileSync(path.join(evidence, expected)));
    }
    const current = await engineer.getByRole('link', { name: 'Site plan (PDF)', exact: true }).getAttribute('href');
    const currentPdf = await engineer.request.get(current);
    assert.equal(currentPdf.status(), 200);
    assert.deepEqual(await currentPdf.body(), fs.readFileSync(path.join(evidence, 'site_plan_revised.pdf')));
    await screenshot(engineer, '02b-building-correction-audit.png');
    return correction;
}

async function publishBuilding(page, minor, amount) {
    await page.goto(base + '/admin/permit-workflow/guide');
    await page.getByText('Live pilot inactive', { exact: true }).waitFor();
    const building = page.getByRole('region', { name: 'Building Permit commissioning' });
    await building.getByLabel('Published office workflow').selectOption(String(fixture.definition));
    await building.getByLabel('Fixed development fee (centavos)').fill(String(minor));
    await building.getByRole('checkbox').check();
    await button(building, 'Publish Building Permit configuration').click();
    const selection = building.getByText(new RegExp('Selected revision #\\d+.*₱' + amount.replace('.', '\\.')));
    return Number((await selection.innerText()).match(/revision #(\d+)/)[1]);
}

async function login(browser, which, email) {
    const page = await browser.newPage();
    page.setDefaultTimeout(15000);
    await page.route('**/*', (route) =>
        new URL(route.request().url()).origin === base ? route.continue() : route.abort()
    );
    await page.goto(base + '/' + which + '/login');
    await page.locator('[name=email]').fill(email);
    await page.locator('[name=password]').fill('RecordingOnly2026!');
    await button(page, /Sign In/i)
        .first()
        .click();
    await page.waitForURL((url) => !url.pathname.endsWith('/login'));
    return page;
}
(async () => {
    const browser = await chromium.launch();
    try {
        const admin = await login(browser, 'admin', 'preparer@recording.test');
        const pinnedRevision = await publishBuilding(admin, 30030, '300.30');
        await screenshot(admin, '01-building-commissioned.png');
        const customer = await browser.newPage();
        customer.setDefaultTimeout(15000);
        await customer.route('**/*', (route) =>
            new URL(route.request().url()).origin === base ? route.continue() : route.abort()
        );
        await customer.goto(base + '/');
        await customer.getByRole('link', { name: /^Building Permit/ }).click();
        await customer.waitForURL('**/customer/login');
        await customer.locator('[name=email]').fill('building@recording.test');
        await customer.locator('[name=password]').fill('RecordingOnly2026!');
        await button(customer, /Sign In/i)
            .first()
            .click();
        await customer.waitForURL('**/services/building-permit');
        const inputs = {
            'Project name': 'Building smoke project',
            'Applicant or authorized representative': 'Test applicant',
            'Project site address': 'Test site',
            'Proposed work': 'One-storey extension',
            'Contact number': '09000000000',
        };
        for (const [label, value] of Object.entries(inputs))
            await customer.getByLabel(label, { exact: true }).fill(value);
        await customer
            .locator('form[action$="/services/building-permit"]')
            .evaluate((form) => (form.noValidate = true));
        await customer.getByLabel('Site plan', { exact: true }).setInputFiles(path.join(evidence, 'site_plan.pdf'));
        await customer.getByRole('checkbox').check();
        await button(customer, 'Submit Building Permit application').click();
        await customer
            .getByRole('alert')
            .getByText(/proof of site authority field is required/i)
            .waitFor();
        for (const [label, value] of Object.entries(inputs))
            await customer.getByLabel(label, { exact: true }).fill(value);
        await customer.getByLabel('Site plan', { exact: true }).setInputFiles(path.join(evidence, 'site_plan.pdf'));
        await customer
            .getByLabel('Proof of authority to build on the site', { exact: true })
            .setInputFiles(path.join(evidence, 'proof_of_site_authority.pdf'));
        await customer.getByRole('checkbox').check();
        await button(customer, 'Submit Building Permit application').click();
        await customer
            .getByText('Your Building Permit application was submitted for review.', { exact: true })
            .waitFor();
        const id = new URL(customer.url()).pathname.split('/').at(-2);
        assert.match(id, /^\d+$/);
        const edit = customer.url();
        const paymentLink = customer.getByRole('link', { name: /Review assessment and payment/ });
        assert.equal(await paymentLink.count(), 0);
        const replacementRevision = await publishBuilding(admin, 35030, '350.30');
        assert.notEqual(replacementRevision, pinnedRevision);
        await admin.goto(base + '/admin/business-permits/' + id);
        await button(admin, 'Start review').click();
        await button(admin, 'Complete review').click();
        const engineer = await login(browser, 'admin', 'approver@recording.test');
        await engineer.goto(base + '/admin/business-permits/' + id + '/offices');
        await engineer.getByText(/Review the submitted site plan/).waitFor();
        const document = await engineer
            .getByRole('link', { name: 'Site plan (PDF)', exact: true })
            .getAttribute('href');
        const download = await engineer.request.get(document);
        assert.equal(download.status(), 200);
        assert.equal((await download.body()).subarray(0, 5).toString(), '%PDF-');
        const unassigned = await login(browser, 'admin', 'verifier@recording.test');
        assert.equal((await unassigned.request.get(document)).status(), 403);
        const officeUrl = engineer.url();
        await customer.reload();
        await customer.getByText(/Waiting for Engineering.*Payment is unavailable/).waitFor();
        assert.equal(await paymentLink.count(), 0);
        await admin.goto(base + '/admin/permit-assessments');
        await rejectWrite(admin, '/admin/permit-assessments/applications/' + id, /office|assessment/i);
        await screenshot(customer, '02-payment-held-for-engineering.png');

        const otherCustomer = await login(browser, 'customer', 'other-building@recording.test');
        await otherCustomer.goto(base + '/business-permits');
        const correction = corrections
            ? await replaceSitePlan(admin, engineer, customer, otherCustomer, id, officeUrl, paymentLink)
            : undefined;

        await field(engineer, 'amount').fill('0.00');
        await field(engineer, 'reference').fill('TEST-ENG-REVIEW: Site plan and authority reviewed');
        await button(engineer, 'Record office outcome').click();
        await engineer.getByText(/Office outcome.*TEST-ENG-REVIEW/).waitFor();
        await admin.reload();
        const assessmentRow = admin.getByRole('row').filter({ hasText: inputs['Project name'] });
        await button(assessmentRow, 'Start assessment').click();
        await admin.waitForURL('**/admin/permit-assessments/*');
        const assessmentUrl = admin.url();
        const assessment = new URL(assessmentUrl).pathname.split('/').at(-1);
        const paymentEndpoint = '/admin/permit-assessments/' + assessment + '/payment';
        const assessedLine = admin.getByRole('row').filter({ hasText: 'Building Permit fee' });
        await assessedLine.getByText('₱300.30', { exact: true }).waitFor();
        assert.equal(await button(admin, 'Prepare payment request').count(), 0);
        await rejectWrite(admin, paymentEndpoint, /approved assessment|approved/i);
        await button(admin, /Submit and lock/).click();
        await unassigned.goto(assessmentUrl);
        await button(unassigned, 'Verify snapshot').click();
        await unassigned.getByText(/Verified · Awaiting approval/).waitFor();
        await rejectWrite(unassigned, paymentEndpoint, /approved assessment|approved/i);
        await customer.reload();
        assert.equal(await paymentLink.count(), 0);
        await screenshot(unassigned, '03-payment-held-for-approval.png');

        await engineer.goto(assessmentUrl);
        await button(engineer, 'Approve assessment').click();
        await engineer.getByText('Submitted total: ₱300.30', { exact: true }).waitFor();
        await button(engineer, 'Prepare payment request').click();
        await engineer.getByText('Payment request prepared for the approved assessment.', { exact: true }).waitFor();
        await customer.goto(edit);
        await paymentLink.click();
        await customer.getByText('Development simulation. No money will be collected.', { exact: true }).waitFor();
        const payment = new URL(customer.url()).pathname.split('/').at(-1);
        await button(customer, /Generate QR Ph/).click();
        await customer.getByRole('img', { name: 'QR Ph payment instructions' }).waitFor();
        await screenshot(customer, '04-simulated-qr.png');
        await button(customer, /Check payment status/).click();
        await customer.getByText(/Payment confirmed by the provider/).waitFor();
        const orderLink = await customer.getByRole('link', { name: 'View Bagisto order' }).getAttribute('href');
        const order = new URL(orderLink, base).pathname.split('/').at(-1);
        await engineer.goto(base + '/admin/sales/orders/view/' + order);
        const invoiceLink = engineer.locator('a[href*="/sales/invoices/view/"]');
        if (!(await invoiceLink.isVisible())) {
            await engineer.getByText(/Invoices\s*\(1\)/i).click();
        }
        await invoiceLink.click();
        await engineer
            .getByText(/₱300\.30/)
            .first()
            .waitFor();
        await engineer.getByText('SKU - SERVICE-BUILDING-PERMIT', { exact: true }).waitFor();
        await screenshot(engineer, '05-paid-bagisto-invoice.png');

        const receipt = 'TEST-BUILDING-OR-' + id;
        await unassigned.goto(base + '/admin/permit-treasury/' + payment);
        await button(unassigned, 'Record collection').click();
        await field(unassigned, 'receipt_number').fill(receipt);
        await field(unassigned, 'receipt_date').fill(fixture.today);
        await button(unassigned, 'Record receipt details').click();
        await unassigned.getByText('Receipt ' + receipt + ' · ' + fixture.today).waitFor();
        await customer.goto(edit);
        const treasuryPdf = await capturePdf(customer, 'Download official receipt', 'Official receipt.pdf');
        assert.ok(treasuryPdf.text.includes(receipt) && treasuryPdf.text.includes('PHP 300.30'));
        assert.equal(await customer.getByRole('link', { name: 'Download permit PDF' }).count(), 0);
        await engineer.goto(officeUrl);
        await field(engineer, 'note').fill('TEST-ENG-CERT: Building review complete.');
        await button(engineer, 'Certify office work').click();
        await engineer.getByText(/Certified.*TEST-ENG-CERT/).waitFor();

        await engineer.goto(base + '/admin/permit-release/' + id);
        await field(engineer, 'authorization_reference').fill('TEST-BUILDING-AUTH');
        await field(engineer, 'requirements_confirmed').check();
        await button(engineer, 'Record authorization').click();
        const permitNumber = 'TEST-BUILDING-' + id;
        for (const [name, value] of Object.entries({
            permit_number: permitNumber,
            municipality: 'Development Rehearsal',
            signatory_name: 'Test Municipal Signatory',
            signatory_title: 'Development only',
            issued_on: fixture.today,
            valid_from: fixture.today,
            valid_until: fixture.today,
            statement: 'Rehearsal only.',
        })) {
            await field(engineer, name).fill(value);
        }
        await field(engineer, 'issue_confirmed').check();
        await button(engineer, 'Issue permit PDF').click();
        await field(engineer, 'released_to').fill(inputs['Applicant or authorized representative']);
        await field(engineer, 'handover_confirmed').check();
        await button(engineer, 'Record release').click();
        const qrUrl = await engineer.getByRole('link', { name: 'View public verification' }).getAttribute('href');
        await customer.goto(edit);
        const issuedPdf = await capturePdf(customer, 'Download permit PDF', 'Building Permit.pdf');
        for (const text of ['Building Permit', 'Development specimen', inputs['Project name'], receipt, permitNumber]) {
            assert.ok(issuedPdf.text.includes(text), 'Released PDF is missing ' + text);
        }
        const rendered = path.join(evidence, 'Building verification QR');
        execFileSync('pdftoppm', ['-r', '220', '-png', '-f', '1', '-l', '1', '-singlefile', issuedPdf.file, rendered]);
        const qr = execFileSync('zbarimg', ['--quiet', '--raw', rendered + '.png'], { encoding: 'utf8' }).trim();
        assert.equal(qr, qrUrl);
        assert.equal(new URL(qr).origin, base);
        const visitor = await browser.newPage();
        await visitor.route('**/*', (route) =>
            new URL(route.request().url()).origin === base ? route.continue() : route.abort()
        );
        assert.equal((await visitor.goto(qr)).status(), 200);
        await visitor.locator('.civic-fee-card').getByText(permitNumber, { exact: false }).waitFor();
        for (const url of [treasuryPdf.url, issuedPdf.url]) {
            assert.equal((await otherCustomer.request.get(url)).status(), 404);
        }
        await screenshot(customer, '06-applicant-released-documents.png');
        await screenshot(visitor, '07-public-verification.png');
        fs.writeFileSync(
            path.join(evidence, 'Building rehearsal result.json'),
            JSON.stringify(
                {
                    application: Number(id),
                    pinnedRevision,
                    replacementRevision,
                    assessment: Number(assessment),
                    payment: Number(payment),
                    amountMinor: 30030,
                    correction,
                    permitNumber,
                    receipt,
                },
                null,
                2
            )
        );
        console.log(
            'Chromium verified Engineering and approval gates, exact pinned checkout, both protected PDF downloads, and public verification.'
        );
    } finally {
        await browser.close();
    }
})().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
