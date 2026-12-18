const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const base = process.env.PERMIT_RECORDING_URL;
const output = process.env.PERMIT_RECORDING_DIR;
const fixture = JSON.parse(fs.readFileSync(path.join(output, 'renewal-fixture.json')));
const password = 'RecordingOnly2026!';
const button = (page, text) => page.getByRole('button', { name: text });
const field = (page, name) => page.locator(`[name="${name}"]`);
const messages = new Map();
async function login(browser, path, email) {
    const page = await browser.newPage();
    page.setDefaultTimeout(15000);
    messages.set(page, []);
    page.on('response', (response) => {
        if (response.status() >= 500) messages.get(page).push(response.url());
    });
    await page.route('**/*', (route) =>
        new URL(route.request().url()).origin === base ? route.continue() : route.abort()
    );
    assert.equal((await page.goto(base + path)).status(), 200);
    await field(page, 'email').fill(email);
    await field(page, 'password').fill(password);
    await button(page, /Sign In/i)
        .first()
        .click();
    await page.waitForURL((u) => !u.pathname.endsWith('/login'));
    return page;
}
const broader =
    process.env.PERMIT_RECORDING_PROFILE === 'riverglen-broader-renewal'
        ? require('../Fixtures/blank-store-commissioning/riverglen/broader-renewal-register.json')
        : null;
const imported = broader || process.env.PERMIT_RECORDING_PROFILE === 'riverglen-prior-renewal';
const riverglen =
    imported || process.env.PERMIT_RECORDING_PROFILE === 'riverglen-renewal'
        ? require('../Fixtures/blank-store-commissioning/riverglen/manifest.json')
        : null;
const editor = riverglen || process.env.PERMIT_RECORDING_PROFILE === 'renewal-fee-editor';
const correction = process.env.PERMIT_RECORDING_PROFILE === 'renewal-correction';
const supplemental = process.env.PERMIT_RECORDING_PROFILE === 'renewal-supplemental-receipt';
const issuedQr = process.env.PERMIT_RECORDING_PROFILE === 'renewal-issued-qr';
const treasuryDecrease = process.env.PERMIT_RECORDING_PROFILE === 'renewal-treasury-decrease';
const scenario = require('../Fixtures/renewal-browser-cases.json')[
    riverglen
        ? 'riverglen-renewal'
        : editor || correction
          ? 'paired-renewal'
          : supplemental || issuedQr || treasuryDecrease
            ? 'fresh-fish-renewal'
            : process.env.PERMIT_RECORDING_PROFILE
];
const evidence = scenario.lines;
const activities = Object.values(scenario.activities || { [scenario.sku]: scenario.classification });
const receipts = Object.entries(scenario.grossByActivity || { [scenario.sku]: scenario.grossMinor });
const amount = (scenario.totalMinor / 100).toFixed(2);
const formatted = (value) =>
    Number(value).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const totalLabel = '₱' + formatted(amount);
const sharedMinor = scenario.sharedMinor ?? 250000;
const replacementShared = ((scenario.replacementSharedMinor ?? 275000) / 100).toFixed(2);
const replacementTotal = ((scenario.replacementTotalMinor ?? 2136850) / 100).toFixed(2);

async function commissionRiverglenTemplate(page) {
    await page.goto(base + '/admin/permit-workflow/templates');
    await page.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    await page.locator('#permit-template-name').fill(riverglen.templateName);
    await page.locator('#permit-template-background').setInputFiles(riverglen.permitArtwork);
    await button(page, 'Save draft').click();
    await page
        .getByRole('row')
        .filter({ hasText: riverglen.templateName })
        .getByText('Draft', { exact: true })
        .waitFor();
    await page.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    const specimen = await page.getByRole('link', { name: /Open specimen PDF/ }).getAttribute('href');
    const response = await page.request.get(new URL(specimen, base).href);
    assert.equal(response.status(), 200);
    const bytes = await response.body();
    assert.equal(bytes.subarray(0, 5).toString(), '%PDF-');
    fs.writeFileSync(path.join(output, 'Riverglen template specimen.pdf'), bytes);
    await field(page, 'reviewed').check();
    await button(page, /^Publish$/).click();
    await button(page, /Use for issuance/).click();
    await page.getByText('Template selected for new permit issuance.').waitFor();
    await page.screenshot({ path: path.join(output, '00-riverglen-template.png'), fullPage: true });
}
async function downloadPdf(page, name, filename) {
    const link = page.getByRole('link', { name, exact: true });
    await link.waitFor();
    const response = await page.request.get(new URL(await link.getAttribute('href'), base).href);
    assert.equal(response.status(), 200);
    const bytes = await response.body();
    assert.equal(bytes.subarray(0, 5).toString(), '%PDF-');
    const file = path.join(output, filename);
    fs.writeFileSync(file, bytes);
    return file;
}

async function issueQr(owner, approver, edit, capture = '05-simulated-qr.png') {
    await button(approver, 'Prepare payment request').click();
    await approver.getByText('Payment request prepared for the approved assessment.').waitFor();
    await owner.goto(edit);
    await owner.getByRole('link', { name: /Review assessment and payment/ }).click();
    await owner.getByText('Development simulation. No money will be collected.').waitFor();
    const payment = Number(new URL(owner.url()).pathname.split('/').at(-1));
    assert.ok(payment > 0);
    await button(owner, /Generate QR Ph/).click();
    await owner.getByRole('img', { name: 'QR Ph payment instructions' }).waitFor();
    await owner.screenshot({ path: path.join(output, capture), fullPage: true });
    return payment;
}

async function verifyInvoice(
    owner,
    approver,
    expectedTotal,
    capture = '06-paid-bagisto-invoice.png',
    expectedLines = evidence
) {
    const invoiceTotal = new RegExp(expectedTotal.replace('.', '\\.'));
    const orderLink = owner.getByRole('link', { name: 'View Bagisto order' });
    const orderId = new URL(await orderLink.getAttribute('href'), base).pathname.split('/').at(-1);
    assert.ok(Number(orderId) > 0);
    await approver.goto(base + '/admin/sales/orders/view/' + orderId);
    await approver.getByText(invoiceTotal).first().waitFor();
    const invoiceLink = approver.locator('a[href*="/sales/invoices/view/"]');
    if (!(await invoiceLink.isVisible())) {
        await approver.getByText(/Invoices\s*\(1\)/i).click();
    }
    await invoiceLink.click();
    await approver.getByText(invoiceTotal).first().waitFor();
    const invoiceSkus = Object.keys(expectedLines).map((code) => code.split(' / ').at(-1).toUpperCase());
    for (const sku of new Set(invoiceSkus)) {
        const items = approver.getByText('SKU - DEV-RENEWAL-' + sku, { exact: true });
        await items.first().waitFor();
        assert.equal(await items.count(), invoiceSkus.filter((code) => code === sku).length);
    }
    await approver.screenshot({ path: path.join(output, capture), fullPage: true });
    console.log('Verified exact simulated QR Ph and opened the native Bagisto invoice.');
    return approver.url();
}

async function payAndVerifyInvoice(
    owner,
    approver,
    edit,
    expectedTotal = totalLabel,
    capture,
    invoiceCapture,
    expectedLines
) {
    const payment = await issueQr(owner, approver, edit, capture);
    await button(owner, /Check payment status/).click();
    await owner.getByText(/Payment confirmed by the provider/).waitFor();
    await verifyInvoice(owner, approver, expectedTotal, invoiceCapture, expectedLines);
    return payment;
}

async function reconcileSupplement(approver, owner, edit, application, payment, today) {
    const treasury = base + '/admin/permit-treasury/' + payment;
    await approver.goto(treasury);
    await field(approver, 'gross_receipts').fill('1400000.00');
    await field(approver, 'reason').fill('Revised Fresh Fish Retailer receipts.');
    await button(approver, 'Record Treasury correction').click();
    await approver.getByText('Permit release is on hold.', { exact: true }).waitFor();
    await button(approver, 'Generate supplemental simulated QR Ph').click();
    await approver.getByRole('img', { name: 'Simulated supplemental QR Ph' }).waitFor();
    await button(approver, 'Check supplemental payment').click();
    await approver.getByText(/Supplemental receipting is pending/).waitFor();
    await owner.goto(edit);
    await owner.getByText('Permit release is on hold for a Treasury renewal correction.').waitFor();
    await approver.goto(base + '/admin/permit-release/' + application);
    await approver.getByText('Permit release is on hold for a Treasury renewal correction.').waitFor();
    assert.equal(await button(approver, 'Record authorization').count(), 0);

    await approver.goto(treasury);
    const number = 'TEST-SUPPLEMENTAL-OR';
    const form = approver.locator('form[action$="/renewal-supplement/receipt"]');
    const endpoint = await form.getAttribute('action');
    const token = await field(form, '_token').inputValue();
    await field(form, 'receipt_number').fill(number);
    await field(form, 'receipt_date').fill(today);
    await button(form, 'Record supplemental receipt').click();
    await approver.getByText('Reconciled total ₱15,165.00', { exact: true }).waitFor();
    const replay = await approver.request.post(endpoint, {
        form: { _token: token, receipt_number: number, receipt_date: today },
    });
    assert.equal(replay.status(), 200);
    assert.match(await replay.text(), /Supplemental receipt recorded\. Permit release hold cleared\./);
    await approver.reload();
    await approver.getByText('Reconciled. Permit release can proceed.').waitFor();
    await approver.screenshot({ path: path.join(output, '08-supplement-reconciled.png'), fullPage: true });
    return number;
}

async function resolveTreasuryDecrease(approver, owner, edit, application, payment) {
    const disposition = process.env.PERMIT_RECORDING_TREASURY_DECISION;
    assert.ok(['credit', 'refund'].includes(disposition));
    const treasury = base + '/admin/permit-treasury/' + payment;
    const releasePage = base + '/admin/permit-release/' + application;
    await approver.goto(treasury);
    await field(approver, 'gross_receipts').fill('1200000.00');
    await field(approver, 'reason').fill('Correct the confirmed Fresh Fish Retailer assessment after receipt.');
    await button(approver, 'Record Treasury correction').click();
    await approver.getByText('Awaiting Treasury decision on the overpayment.').waitFor();

    const form = approver.locator('form[action$="/renewal-decrease/resolve"]');
    const endpoint = await form.getAttribute('action');
    const token = await field(form, '_token').inputValue();
    const reference = 'TEST-RENEWAL-' + disposition.toUpperCase();
    async function enterDecision(amount) {
        await field(form, 'disposition').selectOption(disposition);
        await field(form, 'reference').fill(reference);
        await field(form, 'amount').fill(amount);
        await field(form, 'confirmed').check();
        await button(form, 'Record Treasury decision').click();
    }
    await enterDecision('629.99');
    await approver.getByText('The Treasury decision must equal the confirmed overpayment.').waitFor();
    await approver.getByText('Permit release is on hold.', { exact: true }).waitFor();
    await approver.screenshot({ path: path.join(output, '08-wrong-amount-hold.png'), fullPage: true });
    await owner.goto(edit);
    await owner.getByText('Permit release is on hold for a Treasury renewal correction.').waitFor();
    await approver.goto(releasePage);
    await approver.getByText('Permit release is on hold for a Treasury renewal correction.').waitFor();
    assert.equal(await button(approver, 'Record authorization').count(), 0);
    const blocked = await approver.request.post(releasePage + '/authorize', {
        headers: { referer: releasePage },
        form: { _token: token, authorization_reference: 'TEST-BLOCKED-AUTH', requirements_confirmed: '1' },
    });
    assert.equal(blocked.status(), 200);
    assert.match(await blocked.text(), /Permit release is on hold for a Treasury renewal correction/);

    await approver.goto(treasury);
    await enterDecision('630.00');
    await approver.getByText('Reconciled total ₱13,905.00', { exact: true }).waitFor();
    const decision = { _token: token, disposition, reference, amount: '630.00', confirmed: '1' };
    const replay = await approver.request.post(endpoint, { form: decision });
    assert.equal(replay.status(), 200);
    assert.match(await replay.text(), /Treasury decision recorded\. Permit release hold cleared\./);
    const conflict = await approver.request.post(endpoint, {
        headers: { referer: treasury },
        form: { ...decision, reference: 'TEST-CONFLICTING-DECISION' },
    });
    assert.equal(conflict.status(), 200);
    assert.match(await conflict.text(), /A different Treasury decision is already recorded/);
    await approver.reload();
    await approver.getByText('Reconciled. Permit release can proceed.').waitFor();
    await approver.getByText('Simulated ' + disposition + ' ₱630.00 · ' + reference).waitFor();
    await approver.screenshot({ path: path.join(output, '09-treasury-decision.png'), fullPage: true });
    return { disposition, reference };
}

async function receiptAndRelease(browser, owner, approver, edit, application, payment) {
    const receipt = 'TEST-RENEWAL-OR';
    const permit = 'TEST-RENEWED-PERMIT';
    const { today, validFrom, validUntil } = fixture;
    await approver.goto(base + '/admin/permit-treasury/' + payment);
    await button(approver, 'Record collection').click();
    await field(approver, 'receipt_number').fill(receipt);
    await field(approver, 'receipt_date').fill(today);
    await button(approver, 'Record receipt details').click();
    await approver.getByText('Receipt ' + receipt + ' · ' + today).waitFor();
    await owner.goto(edit);
    await owner.getByText('Waiting for municipal authorization.').waitFor();
    const receiptFile = await downloadPdf(owner, 'Download official receipt', 'Treasury receipt.pdf');
    const receiptText = execFileSync('pdftotext', ['-layout', receiptFile, '-'], { encoding: 'utf8' });
    assert.ok(receiptText.includes(receipt) && receiptText.includes('PHP ' + amount));
    assert.equal(await owner.getByRole('link', { name: 'Download permit PDF' }).count(), 0);

    const supplementalReceipt = supplemental
        ? await reconcileSupplement(approver, owner, edit, application, payment, today)
        : null;
    const resolution = treasuryDecrease
        ? await resolveTreasuryDecrease(approver, owner, edit, application, payment)
        : null;
    await approver.goto(base + '/admin/permit-release/' + application);
    await field(approver, 'authorization_reference').fill('TEST-RENEWAL-AUTH');
    await field(approver, 'requirements_confirmed').check();
    await button(approver, 'Record authorization').click();
    const fields = {
        permit_number: permit,
        municipality: riverglen?.municipalityName ?? 'Development Rehearsal',
        signatory_name: 'TEST ONLY',
        signatory_title: 'Development only',
        heading: 'TEST BUSINESS PERMIT RENEWAL',
        issued_on: today,
        valid_from: validFrom,
        valid_until: validUntil,
        statement: 'REHEARSAL ONLY - NOT VALID FOR USE.',
    };
    for (const [name, value] of Object.entries(fields)) {
        await field(approver, name).fill(value);
    }
    await field(approver, 'issue_confirmed').check();
    await button(approver, 'Issue permit PDF').click();
    await field(approver, 'released_to').fill(fixture.details.owner_name);
    await field(approver, 'handover_confirmed').check();
    await button(approver, 'Record release').click();
    const publicLink = await approver.getByRole('link', { name: 'View public verification' }).getAttribute('href');
    await owner.goto(edit);
    const permitFile = await downloadPdf(owner, 'Download permit PDF', 'Renewed business permit.pdf');
    const permitText = execFileSync('pdftotext', ['-layout', permitFile, '-'], { encoding: 'utf8' });
    for (const value of [permit, fixture.permit, ...activities, receipt, today, validFrom + ' to ' + validUntil]) {
        assert.ok(permitText.includes(value), 'Released permit is missing ' + value);
    }
    if (riverglen) assert.ok(permitText.includes(riverglen.templateMarker));
    if (supplementalReceipt) assert.ok(permitText.includes(supplementalReceipt));
    const qrImage = path.join(output, 'Permit QR check');
    execFileSync('pdftoppm', ['-r', '220', '-png', '-f', '1', '-l', '1', '-singlefile', permitFile, qrImage]);
    const qr = execFileSync('zbarimg', ['--quiet', '--raw', qrImage + '.png'], { encoding: 'utf8' }).trim();
    const verification = new URL(qr);
    assert.equal(verification.origin, base);
    assert.match(verification.pathname, /^\/permits\/verify\/[a-f0-9]{32}$/);
    assert.equal(qr, publicLink);
    const anonymous = await browser.newPage();
    await anonymous.route('**/*', (route) =>
        new URL(route.request().url()).origin === base ? route.continue() : route.abort()
    );
    assert.equal((await anonymous.goto(qr)).status(), 200);
    const card = anonymous.locator('.civic-fee-card');
    await card.getByText('Validity has not started').waitFor();
    await card.getByText('Classification: ' + activities.join(', '), { exact: true }).waitFor();
    for (const value of [permit, fixture.permit, today, validFrom + ' to ' + validUntil]) {
        await card.getByText(value, { exact: false }).waitFor();
    }
    await anonymous.screenshot({ path: path.join(output, '07-public-verification.png'), fullPage: true });
    console.log('Verified the Treasury receipt, released permit, prior permit, dates, and anonymous QR lookup.');
    if (resolution) {
        await owner.goto(edit);
        const originalAgain = await downloadPdf(
            owner,
            'Download official receipt',
            'Original Treasury receipt after release.pdf'
        );
        assert.equal(execFileSync('pdftotext', ['-layout', originalAgain, '-'], { encoding: 'utf8' }), receiptText);
    }
    return { receipt, supplementalReceipt, permit, validFrom, validUntil, qr, resolution };
}

async function importRiverglenPriorPermit(browser, admin, owner) {
    await admin.goto(base + '/admin/permit-workflow/guide');
    await admin.getByRole('link', { name: 'Import prior permits' }).click();
    const columns = [
        'permit_number',
        'customer_email',
        'source_reference',
        'issued_on',
        'valid_until',
        ...Object.keys(fixture.details),
        'activities',
    ];
    const upload = async (email) => {
        const entries = [
            [fixture.permit, email, 'Riverglen register TEST-001', Object.keys(scenario.activities)],
            [
                fixture.alreadyMatchedPermit,
                fixture.otherCustomer,
                'Riverglen register TEST-002',
                broader ? [broader.single.sku] : Object.keys(scenario.activities),
            ],
        ];
        if (broader) {
            entries.push(
                [broader.missingSchedule.permit, '', 'Riverglen register TEST-003', [broader.missingSchedule.sku]],
                [
                    broader.missingGroup.permit,
                    fixture.otherCustomer,
                    'Riverglen register TEST-004',
                    broader.missingGroup.skus,
                ]
            );
        }
        const rows = entries.map(([permit, email, reference, codes]) => [
            permit,
            email,
            reference,
            fixture.today,
            fixture.priorValidUntil,
            ...Object.values(fixture.details),
            codes.join('|'),
        ]);
        const csv =
            [
                columns.join(','),
                ...rows.map((row) => row.map((value) => '"' + value.replaceAll('"', '""') + '"').join(',')),
            ].join('\n') + '\n';
        await admin.getByLabel('Prior permits CSV').setInputFiles({
            name: 'riverglen-prior-permits.csv',
            mimeType: 'text/csv',
            buffer: Buffer.from(csv),
        });
        await button(admin, 'Preview matches').click();
    };
    const unmatchedEmail = 'unmatched@recording.test';
    await upload(unmatchedEmail);
    await admin.getByRole('heading', { name: 'Review prior permits' }).waitFor();
    await admin
        .getByRole('row')
        .filter({ hasText: fixture.permit })
        .getByText('Pending match', { exact: true })
        .waitFor();
    await admin
        .getByRole('row')
        .filter({ hasText: fixture.alreadyMatchedPermit })
        .getByText(new RegExp(fixture.otherCustomer))
        .waitFor();
    await admin.screenshot({ path: path.join(output, '00-mixed-prior-import.png'), fullPage: true });
    await field(admin, 'confirmed').check();
    await button(admin, 'Import prior permits').click();
    await admin
        .getByText(
            broader
                ? 'Prior permits imported: 4. Pending matches: 2.'
                : 'Prior permits imported: 2. Pending matches: 1.',
            { exact: true }
        )
        .waitFor();
    await upload(unmatchedEmail);
    await admin
        .getByRole('alert')
        .getByText(/permit number already on file/)
        .waitFor();
    const reviewer = await login(browser, '/admin/login', fixture.staff.verifier.email);
    await reviewer.goto(base + '/admin/permit-workflow/guide');
    await reviewer.getByRole('link', { name: 'Import prior permits' }).click();
    const queue = reviewer.getByRole('region', { name: 'Pending matches' });
    const row = queue.getByRole('row').filter({ hasText: fixture.permit });
    assert.equal(await row.count(), 1);
    const reviewUrl = await row.locator('form').getAttribute('action');
    const prior = Number(new URL(reviewUrl).pathname.split('/').at(-3));
    const action = base + '/business-permits/prior/' + prior + '/renew';
    const other = await login(browser, '/customer/login', fixture.otherCustomer);
    for (const customer of [owner, other]) {
        await customer.goto(base + '/business-permits');
        assert.equal(await customer.getByText(new RegExp(fixture.permit)).count(), 0);
        const csrf = await customer.locator('input[name="_token"]').first().inputValue();
        assert.equal((await customer.request.post(action, { form: { _token: csrf } })).status(), 404);
    }
    await other.getByText(new RegExp(fixture.alreadyMatchedPermit)).waitFor();
    assert.equal(await owner.getByText(new RegExp(fixture.alreadyMatchedPermit)).count(), 0);
    await row.getByLabel('Verified account email').fill(fixture.customer);
    await button(row, 'Review customer').click();
    await reviewer.getByRole('heading', { name: 'Review customer match' }).waitFor();
    await reviewer.getByText(new RegExp(fixture.customer)).waitFor();
    await owner.reload();
    assert.equal(await owner.getByText(new RegExp(fixture.permit)).count(), 0);
    await reviewer.screenshot({ path: path.join(output, '00-pending-prior-permit-match.png'), fullPage: true });

    const approve = reviewer.locator('form[action$="/match/approve"]');
    const approveUrl = await approve.getAttribute('action');
    const approval = {
        _token: await field(approve, '_token').inputValue(),
        token: await field(approve, 'token').inputValue(),
        confirmed: '1',
    };
    await field(approve, 'confirmed').check();
    await button(approve, 'Approve customer match').click();
    await reviewer.getByText('Customer match approved.', { exact: true }).waitFor();
    if (broader) {
        await queue.getByRole('row', { name: new RegExp(broader.missingSchedule.permit) }).waitFor();
        assert.equal(await row.count(), 0);
    } else {
        await queue.getByText('No permits are waiting for a customer match.').waitFor();
    }
    const replay = await reviewer.request.post(approveUrl, { form: approval });
    assert.equal(replay.status(), 200);
    assert.match(await replay.text(), /This customer match was already approved/);

    const approvals = reviewer.getByRole('region', { name: 'Recent match approvals' });
    const approvedRow = approvals.getByRole('row').filter({ hasText: fixture.permit });
    await approvedRow.getByRole('cell', { name: 'Recorder Preparer', exact: true }).waitFor();
    await approvedRow.getByRole('cell', { name: 'Recorder Verifier', exact: true }).waitFor();
    const alreadyMatchedRow = approvals.getByRole('row').filter({ hasText: fixture.alreadyMatchedPermit });
    assert.equal(await alreadyMatchedRow.getByRole('cell', { name: 'Recorder Preparer', exact: true }).count(), 2);
    await reviewer.screenshot({ path: path.join(output, '00-prior-permit-handoff-approved.png'), fullPage: true });

    await owner.goto(base + '/business-permits');
    const matched = owner.getByRole('region', { name: 'Imported prior permits' });
    await matched.getByText(new RegExp(fixture.permit)).waitFor();
    assert.equal(await matched.locator('form').count(), 1);
    await other.reload();
    assert.equal(await other.getByText(new RegExp(fixture.permit)).count(), 0);
    const csrf = await other.locator('input[name="_token"]').first().inputValue();
    assert.equal((await other.request.post(action, { form: { _token: csrf } })).status(), 404);
    await button(matched, 'Renew this permit').click();
    await owner.waitForURL(/\/business-permits\/\d+\/edit$/);
    const draft = owner.url();
    const ownerCsrf = await owner.locator('input[name="_token"]').first().inputValue();
    assert.equal((await owner.request.post(action, { form: { _token: ownerCsrf } })).url(), draft);
    assert.equal((await other.request.get(draft)).status(), 404);
    console.log(
        'Verified mixed import, staff handoff, separate import and approval attribution, and owner-only renewal.'
    );
    return prior;
}

async function signRenewal(owner, source, priorPermit, capture) {
    await owner.goto(base + source);
    await owner.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    await owner.getByText(new RegExp('Permit ' + priorPermit + ' was recorded as released', 'i')).waitFor();
    if (capture && scenario.activities) {
        const file = await downloadPdf(owner, 'Download permit PDF', 'Prior business permit.pdf');
        const text = execFileSync('pdftotext', ['-layout', file, '-'], { encoding: 'utf8' });
        for (const activity of activities) {
            assert.ok(text.includes(activity), 'Prior permit is missing ' + activity);
        }
    }
    await button(owner, 'Renew this permit').click();
    await owner.waitForURL((u) => u.pathname !== source && u.pathname.endsWith('/edit'));
    return signRenewalDraft(owner, priorPermit, capture);
}

async function signRenewalDraft(owner, priorPermit, capture) {
    await owner.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    const application = Number(new URL(owner.url()).pathname.split('/').at(-2));
    const edit = owner.url();
    for (const [key, value] of Object.entries(fixture.details)) {
        assert.equal(await field(owner, key).inputValue(), value, key);
    }
    for (const activity of activities) {
        if (scenario.activities) {
            await owner.getByLabel('Declared gross receipts for ' + activity + ' (₱)', { exact: true }).waitFor();
        } else {
            await owner.getByText(activity, { exact: true }).first().waitFor();
        }
    }
    if (capture) await owner.screenshot({ path: path.join(output, '01-renewal-draft.png'), fullPage: true });
    console.log(
        scenario.classification + ' and five carried-forward business fields verified on renewal #' + application
    );
    await signEdits(owner, priorPermit, capture, receipts);
    return { application, edit };
}

async function signEdits(owner, priorPermit, capture, declaredReceipts, paired = Boolean(scenario.activities)) {
    await field(owner, 'renewal_receipts_year').fill(String(fixture.year));
    if (capture && paired) {
        const [sku, minor] = declaredReceipts[0];
        await field(owner, 'renewal_activity_receipts[' + sku + ']').fill((minor / 100).toFixed(2));
        await button(owner, /Save draft/).click();
        await owner.getByText(/Your draft has been saved/).waitFor();
        await button(owner, /Review and sign/).click();
        await owner.getByText('Enter gross receipts for each line of business before signing.').waitFor();
    }
    for (const [sku, minor] of declaredReceipts) {
        const name = paired ? 'renewal_activity_receipts[' + sku + ']' : 'renewal_receipts';
        await field(owner, name).fill((minor / 100).toFixed(2));
    }
    await button(owner, /Save draft/).click();
    await owner.getByText(/Your draft has been saved/).waitFor();
    await button(owner, /Review and sign/).click();
    await owner.waitForURL((u) => u.pathname.endsWith('/review'));
    await owner.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    await owner.getByText(priorPermit, { exact: true }).waitFor();
    for (const [, minor] of declaredReceipts) {
        await owner.getByText('₱' + formatted(minor / 100), { exact: true }).waitFor();
    }
    await owner.getByText(fixture.details.business_name, { exact: true }).waitFor();
    await field(owner, 'undertaking').check();
    const pad = owner.locator('#permit-signature');
    await pad.scrollIntoViewIfNeeded();
    const box = await pad.boundingBox();
    assert.ok(box);
    await owner.mouse.move(box.x + 20, box.y + 30);
    await owner.mouse.down();
    await owner.mouse.move(box.x + 90, box.y + 65, { steps: 8 });
    await owner.mouse.move(box.x + 155, box.y + 30, { steps: 8 });
    await owner.mouse.up();
    if (capture) await owner.screenshot({ path: path.join(output, '02-signed-declaration.png'), fullPage: true });
    await button(owner, 'Sign and submit').click();
    await owner.getByText(/submitted for review/i).waitFor();
    console.log('Signed renewal submitted in Chromium');
}

async function approveRenewal(browser, application, expectedLines, expectedTotal) {
    const preparer = await login(browser, '/admin/login', fixture.staff.preparer.email);
    await preparer.goto(base + '/admin/business-permits/' + application);
    await button(preparer, 'Start review').click();
    await button(preparer, 'Complete review').click();
    await preparer.getByText(/Review complete · Application/).waitFor();
    await preparer.goto(base + '/admin/permit-assessments');
    const row = preparer
        .getByRole('row')
        .filter({ has: preparer.locator('form[action$="/applications/' + application + '"]') });
    await button(row, 'Start assessment').click();
    await preparer.waitForURL('**/admin/permit-assessments/*');
    const assessmentUrl = preparer.url();
    const assessment = Number(new URL(assessmentUrl).pathname.split('/').at(-1));
    const lines = preparer.locator('table tbody tr');
    assert.equal(await lines.count(), Object.keys(expectedLines).length);
    for (const [code, amount] of Object.entries(expectedLines)) {
        const line = lines.filter({ hasText: 'Renewal fee / ' + code });
        assert.equal(await line.count(), 1, code);
        await line.getByText('₱' + amount, { exact: true }).waitFor();
    }
    await button(preparer, /Submit and lock/).click();
    await preparer.getByText(/Submitted for verification/).waitFor();
    const verifier = await login(browser, '/admin/login', fixture.staff.verifier.email);
    await verifier.goto(assessmentUrl);
    await button(verifier, 'Verify snapshot').click();
    await verifier.getByText(/Verified · Awaiting approval/).waitFor();
    const approver = await login(browser, '/admin/login', fixture.staff.approver.email);
    await approver.goto(assessmentUrl);
    await button(approver, 'Approve assessment').click();
    await approver
        .getByText(/Approved assessment/)
        .first()
        .waitFor();
    await approver.getByText('Submitted total: ₱' + expectedTotal).waitFor();
    await approver.getByRole('heading', { name: 'Signed renewal evidence' }).waitFor();
    return { assessment, approver };
}

async function publishRules(page, replacement, omitGroup = false) {
    await page.goto(base + '/admin/permit-workflow/renewal-fees');
    await page.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    await field(page, 'workflow').selectOption(String(fixture.definition));
    const yaml = await field(page, 'rules').inputValue();
    const sharedRule = new RegExp('(activity_groups:[\\s\\S]*?amount_minor:) ' + sharedMinor);
    if (replacement) assert.match(yaml, sharedRule);
    let changed = replacement
        ? yaml.replace(sharedRule, `$1 ${scenario.replacementSharedMinor ?? 275000}`)
        : riverglen
          ? fs.readFileSync(
                path.join(__dirname, '../Fixtures/blank-store-commissioning/riverglen/renewal-fees.yaml'),
                'utf8'
            )
          : yaml.replace('IPIL-LEGACY-7146A5128168182B', 'IPIL-LEGACY-7146A5128168182B-ADMIN');
    if (broader && !replacement) {
        const additionalSchedule = fs.readFileSync(
            path.join(__dirname, '../Fixtures/blank-store-commissioning/riverglen/rural-bank-renewal-schedule.yaml'),
            'utf8'
        );
        changed = changed.replace('\nactivity_groups:', '\n' + additionalSchedule + 'activity_groups:');
    }
    assert.notEqual(changed, yaml);
    await field(page, 'rules').fill(omitGroup ? changed.split('\nactivity_groups:')[0] : changed);
    if (omitGroup) await field(page, 'samples').fill('MAYOR-FRESH-FISH-RETAILER: 1300000.00');
    await button(page, 'Preview renewal assessment').click();
    if (omitGroup) {
        await page.getByText('Preview total ₱6,500.00', { exact: true }).waitFor();
    } else {
        await page
            .getByText('Preview total ₱' + formatted(replacement ? replacementTotal : amount), { exact: true })
            .waitFor();
        await page.getByText(riverglen ? /1\/400 of receipts above/ : /231\/80000 of receipts above/).waitFor();
        await page
            .getByRole('row')
            .filter({ hasText: 'Shared premises' })
            .getByText('₱' + (replacement ? replacementShared : (sharedMinor / 100).toFixed(2)))
            .waitFor();
    }
    await page.screenshot({
        path: path.join(
            output,
            omitGroup
                ? '00-incomplete-renewal-preview.png'
                : replacement
                  ? '09-changed-fee-preview.png'
                  : '00-renewal-fee-preview.png'
        ),
        fullPage: true,
    });
    await button(page, 'Publish reviewed renewal rules').click();
    const message = page.getByText(/Published renewal revision #\d+ for new submissions/);
    return Number((await message.innerText()).match(/#(\d+)/)[1]);
}

async function checkRiverglenCoverage(
    page,
    revision,
    missingGroup,
    {
        skus = Object.keys(scenario.activities),
        missingSchedule,
        capture = missingGroup ? '00-renewal-coverage-gap.png' : '00-renewal-coverage-ready.png',
    } = {}
) {
    await page.goto(base + '/admin/permit-workflow/guide');
    await page.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    await page.getByText('Live pilot inactive', { exact: true }).waitFor();
    const readiness = page.getByRole('region', { name: 'Renewal readiness' });
    await readiness.getByText('Revision #' + revision, { exact: true }).waitFor();
    await readiness.getByText('staff_permit v1 (#' + fixture.definition + ')', { exact: true }).waitFor();
    await readiness.getByText(new RegExp(riverglen.templateName + ' · Version #')).waitFor();
    await readiness.getByText('Choose activities to check', { exact: true }).click();
    const checkboxes = field(readiness, 'renewal_activities[]');
    for (const sku of skus) {
        await checkboxes.and(readiness.locator('[value="' + sku + '"]')).check();
    }
    await button(readiness, 'Check renewal coverage').click();
    const status = readiness.getByRole('status');
    if (missingSchedule) {
        await status.getByText('Missing renewal schedule for ' + missingSchedule + '.', { exact: true }).waitFor();
    } else if (missingGroup) {
        await status.getByText(/Missing renewal activity group/).waitFor();
        await status.getByText([...skus].sort().join('+'), { exact: true }).waitFor();
    } else {
        await status.getByText('The selected revision covers these renewal activities.', { exact: true }).waitFor();
    }
    await page.screenshot({
        path: path.join(output, capture),
        fullPage: true,
    });
    if (missingGroup) {
        await readiness.getByRole('link', { name: 'Edit renewal fee rules' }).click();
        await page.getByRole('heading', { name: 'Renewal fee rules', exact: true }).waitFor();
    }
}

async function checkBroaderRegisterCoverage(page, revision) {
    await checkRiverglenCoverage(page, revision, false, {
        skus: [broader.missingSchedule.sku],
        missingSchedule: broader.missingSchedule.name,
        capture: '00-missing-single-schedule.png',
    });
    await checkRiverglenCoverage(page, revision, true, {
        skus: broader.missingGroup.skus,
        capture: '00-missing-activity-combination.png',
    });
    await checkRiverglenCoverage(page, revision, false, {
        skus: [broader.single.sku],
        capture: '00-single-activity-covered.png',
    });
}

async function checkRegisterCoverage(page, revision, fixed = false) {
    await page.goto(base + '/admin/permit-workflow/guide');
    await page.getByText('Live pilot inactive', { exact: true }).waitFor();
    const readiness = page.getByRole('region', { name: 'Renewal readiness' });
    await readiness.getByText('Revision #' + revision, { exact: true }).waitFor();
    const report = readiness.getByRole('region', { name: 'Imported register fee coverage' });
    await report
        .getByText(
            fixed
                ? '4 permits · 4 covered · 0 with fee coverage gaps'
                : '4 permits · 2 covered · 2 with fee coverage gaps',
            { exact: true }
        )
        .waitFor();
    const expected = [
        [
            broader.missingSchedule.name,
            '1',
            fixed ? 'Covered' : 'Missing renewal schedule for ' + broader.missingSchedule.name + '.',
        ],
        [
            broader.single.name + ' + Egg Dealer',
            '0',
            fixed
                ? 'Covered'
                : 'Missing renewal activity group ' + [...broader.missingGroup.skus].sort().join('+') + '.',
        ],
        [broader.single.name, '0', 'Covered'],
        ['Egg Dealer + Fresh Fish Retailer', '0', 'Covered'],
    ];
    await report.locator('tbody tr').last().waitFor();
    assert.equal(await report.locator('tbody tr').count(), expected.length);
    for (const [activity, pending, outcome] of expected) {
        const row = report
            .getByRole('row')
            .filter({ has: page.getByRole('rowheader', { name: activity, exact: true }) });
        assert.deepEqual(
            (await row.getByRole('cell').allTextContents()).map((text) => text.trim()),
            ['1', pending, outcome]
        );
    }
    await report.screenshot({
        path: path.join(output, fixed ? '12-register-coverage-fixed.png' : '00-register-coverage-gaps.png'),
    });
}

async function publishRegisterCoverageFix(page) {
    await page.goto(base + '/admin/permit-workflow/renewal-fees');
    await page.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    await field(page, 'workflow').selectOption(String(fixture.definition));
    const yaml = await field(page, 'rules').inputValue();
    const schedule = fs.readFileSync(
        path.join(__dirname, '../Fixtures/blank-store-commissioning/riverglen/commercial-bank-renewal-schedule.yaml'),
        'utf8'
    );
    const group = [...broader.missingGroup.skus].sort().join('+');
    assert.match(yaml, /\nactivity_groups:\n/);
    await field(page, 'rules').fill(
        yaml.replace(
            '\nactivity_groups:\n',
            '\n' + schedule + 'activity_groups:\n  ' + group + ': {premises_fees: {}}\n'
        )
    );
    await field(page, 'samples').fill('MAYOR-BANK-1: 1250000.00\nMAYOR-EGG-DEALER: 2100000.00');
    await button(page, 'Preview renewal assessment').click();
    await page.getByText('Preview total ₱8,850.00', { exact: true }).waitFor();
    await button(page, 'Publish reviewed renewal rules').click();
    const message = page.getByText(/Published renewal revision #\d+ for new submissions/);
    return Number((await message.innerText()).match(/#(\d+)/)[1]);
}

async function checkoutSingleRegisterPermit(browser) {
    const customer = await login(browser, '/customer/login', fixture.otherCustomer);
    await customer.goto(base + '/business-permits');
    const entry = customer
        .getByRole('region', { name: 'Imported prior permits' })
        .locator('form')
        .filter({ hasText: fixture.alreadyMatchedPermit });
    await button(entry, 'Renew this permit').click();
    await customer.waitForURL(/\/business-permits\/\d+\/edit$/);
    const edit = customer.url();
    const application = Number(new URL(edit).pathname.split('/').at(-2));
    const single = broader.single;
    await signEdits(customer, fixture.alreadyMatchedPermit, false, [[single.sku, single.receiptsMinor]], false);
    const { assessment, approver } = await approveRenewal(
        browser,
        application,
        single.lines,
        (single.totalMinor / 100).toFixed(2)
    );
    const payment = await payAndVerifyInvoice(
        customer,
        approver,
        edit,
        '₱' + formatted(single.totalMinor / 100),
        '10-single-activity-qr.png',
        '11-single-activity-invoice.png',
        single.lines
    );
    console.log(single.name + ' completed single-activity checkout at ₱' + formatted(single.totalMinor / 100));
    return { assessment, payment };
}

async function correctRenewal(browser, owner, approver, edit, application, assessment) {
    await button(approver, 'Prepare payment request').click();
    await approver.getByText('Payment request prepared for the approved assessment.').waitFor();
    await owner.goto(edit);
    await owner.getByRole('link', { name: /Review assessment and payment/ }).click();
    const oldCheckout = owner.url();
    const oldPayment = Number(new URL(oldCheckout).pathname.split('/').at(-1));
    const oldCsrf = await owner.locator('form[action$="/initiate"] input[name="_token"]').inputValue();
    await field(approver, 'reason').fill('Correct Egg Dealer gross receipts to ₱2,000,000.00.');
    await button(approver, 'Return renewal for correction').click();
    await approver.getByText('Renewal returned for correction. Any unpaid checkout was canceled.').waitFor();

    assert.equal((await owner.request.get(oldCheckout)).status(), 410);
    assert.equal((await owner.request.post(oldCheckout + '/initiate', { form: { _token: oldCsrf } })).status(), 410);
    const replacementRevision = await publishRules(approver, true);
    await owner.goto(edit);
    await owner.getByText(/Changes requested:.*Correct Egg Dealer/).waitFor();
    assert.equal(await owner.getByRole('link', { name: /Review assessment and payment/ }).count(), 0);
    const updated = receipts.map(([sku, minor]) => [sku, sku === 'MAYOR-EGG-DEALER' ? 200000000 : minor]);
    await signEdits(owner, fixture.permit, false, updated);

    const lines = { ...evidence, 'MAYOR-EGG-DEALER / business-tax': '6294.75' };
    const revised = await approveRenewal(browser, application, lines, '20829.75');
    assert.notEqual(revised.assessment, assessment);
    await owner.goto(edit);
    await owner.getByText('Approved total ₱20,829.75', { exact: true }).waitFor();
    const payment = await payAndVerifyInvoice(owner, revised.approver, edit, '₱20,829.75');
    assert.notEqual(payment, oldPayment);
    assert.equal((await owner.request.get(oldCheckout)).status(), 410);
    return { application, assessment, oldPayment, revisedAssessment: revised.assessment, payment, replacementRevision };
}

async function reconcileIssuedQr(browser, owner, approver, edit, application, assessment) {
    const outcome = process.env.PERMIT_RECORDING_RENEWAL_OUTCOME;
    const assessmentUrl = approver.url();
    const payment = await issueQr(owner, approver, edit);
    const originalCheckout = owner.url();
    const treasury = base + '/admin/permit-treasury/' + payment;
    await approver.goto(treasury);
    const form = approver.locator('form[action$="/renewal-payment/reconcile"]');
    const endpoint = await form.getAttribute('action');
    const token = await field(form, '_token').inputValue();
    await button(form, 'Reconcile original QR for correction').click();
    const message = {
        confirmed: 'Original payment confirmed.',
        final_unpaid: 'Provider closed the original request unpaid.',
        pending: 'Original payment is pending or requires review.',
    }[outcome];
    assert.ok(message);
    await approver.getByText(message, { exact: false }).waitFor();
    const retry = await approver.request.post(endpoint, { form: { _token: token } });
    assert.equal(retry.status(), 200);
    assert.ok((await retry.text()).includes(message));
    await approver.reload();
    await approver.screenshot({ path: path.join(output, '06-treasury-reconciled.png'), fullPage: true });

    await owner.goto(originalCheckout);
    assert.equal(await owner.getByRole('img', { name: 'QR Ph payment instructions' }).count(), 0);
    await approver.goto(assessmentUrl);

    if (outcome === 'confirmed') {
        await owner.getByText(/Payment confirmed by the provider/).waitFor();
        assert.equal(await button(approver, 'Return renewal for correction').count(), 0);
        await verifyInvoice(owner, approver, totalLabel);
        const release = await receiptAndRelease(browser, owner, approver, edit, application, payment);
        return { application, assessment, payment, ...release };
    }
    if (outcome === 'pending') {
        await owner.getByText(/Treasury is reconciling this QR Ph request/).waitFor();
        await owner.screenshot({ path: path.join(output, '07-applicant-payment-hold.png'), fullPage: true });
        assert.equal(await button(approver, 'Return renewal for correction').count(), 0);
        assert.equal(await button(approver, 'Prepare payment request').count(), 0);
        // Try the action directly as a permitted officer while the payment is still pending.
        const denied = await approver.request.post(assessmentUrl + '/renewal-correction', {
            headers: { referer: assessmentUrl },
            form: { _token: token, reason: 'Attempt correction while payment is pending.' },
        });
        assert.equal(denied.status(), 200);
        assert.match(await denied.text(), /Treasury must reconcile any issued QR Ph/);
        return { application, assessment, payment };
    }

    await owner.getByText(/original QR Ph request was closed unpaid/).waitFor();
    await field(approver, 'reason').fill('Correct declared receipts after the provider closed the original QR unpaid.');
    await button(approver, 'Return renewal for correction').click();
    await approver.getByText(/Renewal returned for correction/).waitFor();
    assert.equal((await owner.request.get(originalCheckout)).status(), 410);
    await owner.goto(edit);
    assert.equal(await owner.getByRole('link', { name: /Review assessment and payment/ }).count(), 0);
    await signEdits(owner, fixture.permit, false, [[scenario.sku, 140000000]]);
    const revised = await approveRenewal(browser, application, { ...evidence, 'business-tax': '11340.00' }, '15165.00');
    const prepare = revised.approver.locator('form[action$="/payment"]');
    const prepareUrl = await prepare.getAttribute('action');
    const prepareToken = await field(prepare, '_token').inputValue();
    const replacement = await payAndVerifyInvoice(owner, revised.approver, edit, '₱15,165.00', '07-replacement-qr.png');
    const prepareRetry = await revised.approver.request.post(prepareUrl, { form: { _token: prepareToken } });
    assert.equal(prepareRetry.status(), 200);
    assert.match(await prepareRetry.text(), /Payment request prepared for the approved assessment/);
    assert.notEqual(replacement, payment);
    assert.equal((await owner.request.get(originalCheckout)).status(), 410);
    return {
        application,
        assessment,
        oldPayment: payment,
        payment: replacement,
        revisedAssessment: revised.assessment,
    };
}

(async () => {
    const browser = await chromium.launch();
    try {
        const owner = await login(browser, '/customer/login', fixture.customer);
        const source = '/business-permits/' + fixture.source + '/edit';
        const editorPage = editor ? await login(browser, '/admin/login', fixture.staff.preparer.email) : null;
        if (riverglen) {
            await commissionRiverglenTemplate(editorPage);
            const incompleteRevision = await publishRules(editorPage, false, true);
            await checkRiverglenCoverage(editorPage, incompleteRevision, true);
        }
        const firstRevision = editor ? await publishRules(editorPage, false) : undefined;
        if (riverglen) {
            await checkRiverglenCoverage(editorPage, firstRevision, false);
            console.log(
                'Guided Commissioning identified the missing Riverglen activity group and verified coverage after publication.'
            );
        }
        if (broader) await checkBroaderRegisterCoverage(editorPage, firstRevision);
        const priorImport = imported ? await importRiverglenPriorPermit(browser, editorPage, owner) : undefined;
        if (broader) await checkRegisterCoverage(editorPage, firstRevision);
        const { application, edit } = imported
            ? await signRenewalDraft(owner, fixture.permit, true)
            : await signRenewal(owner, source, fixture.permit, true);
        const { assessment, approver } = await approveRenewal(browser, application, evidence, amount);
        await approver.screenshot({ path: path.join(output, '03-staff-approved.png'), fullPage: true });
        await owner.goto(edit);
        await owner.getByText('Approved total ' + totalLabel, { exact: true }).waitFor();
        await owner.screenshot({ path: path.join(output, '04-applicant-assessment.png'), fullPage: true });
        if (issuedQr) {
            const result = await reconcileIssuedQr(browser, owner, approver, edit, application, assessment);
            fs.writeFileSync(path.join(output, 'renewal-result.json'), JSON.stringify(result));
            return;
        }
        if (correction) {
            const result = await correctRenewal(browser, owner, approver, edit, application, assessment);
            fs.writeFileSync(path.join(output, 'renewal-result.json'), JSON.stringify(result));
            return;
        }
        const payment = await payAndVerifyInvoice(owner, approver, edit);
        const originalInvoiceUrl = treasuryDecrease ? approver.url() : null;
        const release = await receiptAndRelease(browser, owner, approver, edit, application, payment);
        if (treasuryDecrease) {
            await owner.goto(base + '/permit-payments/' + payment);
            const releasedInvoiceUrl = await verifyInvoice(
                owner,
                approver,
                totalLabel,
                '10-original-invoice-after-release.png'
            );
            assert.equal(releasedInvoiceUrl, originalInvoiceUrl);
        }
        let revisionProof = {};
        if (editor) {
            const replacementRevision = await publishRules(editorPage, true);
            assert.notEqual(replacementRevision, firstRevision);
            const single = broader ? await checkoutSingleRegisterPermit(browser) : undefined;
            const next = await signRenewal(owner, new URL(edit).pathname, release.permit, false);
            const changedEvidence = { ...evidence, 'premises / solid-waste': replacementShared };
            const { assessment: replacementAssessment } = await approveRenewal(
                browser,
                next.application,
                changedEvidence,
                replacementTotal
            );
            await owner.goto(next.edit);
            await owner.getByText('Approved total ₱' + formatted(replacementTotal), { exact: true }).waitFor();
            await owner.goto(edit);
            await owner.getByText('Approved total ' + totalLabel, { exact: true }).waitFor();
            let coverageRevision;
            if (broader) {
                coverageRevision = await publishRegisterCoverageFix(editorPage);
                assert.notEqual(coverageRevision, replacementRevision);
                await checkRegisterCoverage(editorPage, coverageRevision, true);
                await owner.reload();
                await owner.getByText('Approved total ' + totalLabel, { exact: true }).waitFor();
                console.log('Verified register coverage changed from two gaps to zero after publication.');
            }
            revisionProof = { firstRevision, replacementRevision, replacementAssessment, single, coverageRevision };
        }
        fs.writeFileSync(
            path.join(output, 'renewal-result.json'),
            JSON.stringify({
                application,
                assessment,
                evidence,
                payment,
                ...release,
                priorImport,
                ...revisionProof,
            })
        );
        console.log(scenario.classification + ' assessment #' + assessment + ' approved and paid at ' + totalLabel);
    } catch (e) {
        console.error(
            'Browser pages',
            browser
                .contexts()
                .flatMap((c) => c.pages())
                .map((p) => [p.url(), messages.get(p)])
        );
        throw e;
    } finally {
        await browser.close();
    }
})().catch((e) => {
    console.error(e);
    process.exitCode = 1;
});
