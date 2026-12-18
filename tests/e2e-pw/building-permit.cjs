const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const base = process.env.PERMIT_RECORDING_URL;
const evidence = process.env.PERMIT_RECORDING_DIR;
const excavationCorrection = process.env.PERMIT_RECORDING_PROFILE === 'excavation-corrections';
const excavationApprovedCorrection = process.env.PERMIT_RECORDING_PROFILE === 'excavation-approved-corrections';
const demolitionCorrection = process.env.PERMIT_RECORDING_PROFILE === 'demolition-corrections';
const demolitionApprovedCorrection = process.env.PERMIT_RECORDING_PROFILE === 'demolition-approved-corrections';
const corrections =
    process.env.PERMIT_RECORDING_PROFILE === 'building-corrections' || excavationCorrection || demolitionCorrection;
const demolitionIssued = process.env.PERMIT_RECORDING_PROFILE === 'demolition-issued-qr';
const issuedOutcome = ['building-issued-qr', 'excavation-issued-qr', 'demolition-issued-qr'].includes(process.env.PERMIT_RECORDING_PROFILE)
    ? process.env.PERMIT_RECORDING_BUILDING_OUTCOME
    : null;
const approvedCorrections =
    process.env.PERMIT_RECORDING_PROFILE === 'building-approved-corrections' ||
    excavationApprovedCorrection ||
    demolitionApprovedCorrection ||
    issuedOutcome === 'final_unpaid';
const demolitionTreasury = process.env.PERMIT_RECORDING_PROFILE === 'demolition-treasury';
const treasuryCase = ['building-treasury', 'excavation-treasury', 'demolition-treasury'].includes(process.env.PERMIT_RECORDING_PROFILE)
    ? process.env.PERMIT_RECORDING_BUILDING_TREASURY
    : null;
const fixture = JSON.parse(fs.readFileSync(path.join(evidence, 'Building rehearsal fixture.json')));
const riverglen = process.env.PERMIT_RECORDING_PROFILE === 'riverglen-building';
const excavationHandoff = process.env.PERMIT_RECORDING_PROFILE === 'excavation-permit';
const excavation =
    excavationApprovedCorrection ||
    excavationCorrection ||
    ['excavation-permit', 'excavation-issued-qr', 'excavation-treasury'].includes(process.env.PERMIT_RECORDING_PROFILE);
const demolition =
    demolitionTreasury ||
    demolitionIssued ||
    demolitionApprovedCorrection ||
    demolitionCorrection ||
    process.env.PERMIT_RECORDING_PROFILE === 'demolition-permit';
const fourServices = process.env.PERMIT_RECORDING_FOUR_SERVICES === '1' &&
    process.env.PERMIT_RECORDING_PROFILE === 'demolition-permit';
const fulfillAll = fourServices && process.env.PERMIT_RECORDING_FULFILL_ALL === '1';
const renewBusiness = fulfillAll && process.env.PERMIT_RECORDING_RENEW_BUSINESS === '1';
const treasuryHandoff = renewBusiness && process.env.PERMIT_RECORDING_TREASURY_HANDOFF === '1';
const treasuryExceptions = treasuryHandoff && process.env.PERMIT_RECORDING_TREASURY_EXCEPTIONS === '1';
const restrictedTreasury = treasuryExceptions && process.env.PERMIT_RECORDING_TREASURY_ROLES === '1';
const service = demolition ? 'Demolition Permit' : excavation ? 'Excavation Permit' : 'Building Permit';
const servicePath = '/services/' + service.toLowerCase().replace(' ', '-');
const primaryDocument = demolition
    ? ['Demolition plan', 'demolition_plan.pdf']
    : excavation
      ? ['Excavation plan', 'excavation_plan.pdf']
      : ['Site plan', 'site_plan.pdf'];
const amount = (fixture.amountMinor / 100).toFixed(2);
const replacementAmount = (fixture.replacementMinor / 100).toFixed(2);
const secondaryDocument = demolition
    ? ['Debris management plan', 'debris_management_plan.pdf']
    : excavation
      ? ['Site restoration plan', 'site_restoration_plan.pdf']
      : riverglen
        ? ['Construction scope and specifications', 'construction_scope.pdf']
        : ['Proof of authority to build on the site', 'proof_of_site_authority.pdf'];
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

async function submitWrite(page, endpoint, form, headers = {}) {
    const cookie = (await page.context().cookies(base)).find(({ name }) => name === 'XSRF-TOKEN');
    assert.ok(cookie, 'The browser session must have a CSRF cookie');
    return page.request.post(base + endpoint, {
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(cookie.value), ...headers },
        form,
    });
}

async function rejectWrite(page, endpoint, message, status = 422, form, headers) {
    const result = await submitWrite(page, endpoint, form, headers);
    assert.equal(result.status(), status);
    assert.match(await result.text(), message);
}

async function reconcileProjectTreasury(treasury, officer, customer, edit, application, payment) {
    assert.ok(['increase', 'credit', 'refund'].includes(treasuryCase));
    const increase = treasuryCase === 'increase';
    const correctedFee = ((fixture.amountMinor + (increase ? 5000 : -5000)) / 100).toFixed(2);
    const prefix = excavation ? 'TEST-EXCAVATION-' : 'TEST-BUILDING-';
    const authority = prefix + 'TREASURY-AUTH';
    const reference = prefix + (increase ? 'SUPPLEMENT-OR' : treasuryCase.toUpperCase());
    const treasuryPath = '/admin/permit-treasury/' + payment;
    const releasePath = '/admin/permit-release/' + application;
    const hold = new RegExp('Permit release is on hold for an? ' + service + ' Treasury correction', 'i');
    const assertHold = async () => {
        await officer.goto(base + releasePath);
        await officer.getByText(hold).waitFor();
        assert.equal(await button(officer, 'Record authorization').count(), 0);
        await rejectWrite(officer, releasePath + '/authorize', hold, 422, {
            authorization_reference: 'TEST-BLOCKED',
            requirements_confirmed: '1',
        });
        await customer.goto(edit);
        await customer.getByText(hold).waitFor();
        assert.equal(await customer.getByRole('link', { name: 'Download permit PDF' }).count(), 0);
        await customer.getByRole('link', { name: 'Download official receipt', exact: true }).waitFor();
    };
    const retry = async (suffix, data) => {
        const response = await submitWrite(treasury, treasuryPath + suffix, data);
        assert.ok(response.ok(), 'Retry failed: ' + response.status() + ' ' + suffix);
    };

    await treasury.goto(base + treasuryPath);
    await field(treasury, 'corrected_fee').fill(correctedFee);
    await field(treasury, 'authority').fill(authority);
    await field(treasury, 'reason').fill('Development audit corrected the receipted ' + service + ' fee.');
    await button(treasury, 'Record Treasury correction').click();
    await treasury.getByText('Permit release is on hold.', { exact: true }).waitFor();
    await assertHold();

    if (increase) {
        await button(treasury, 'Generate supplemental simulated QR Ph').click();
        await treasury.getByAltText('Simulated supplemental QR Ph').waitFor();
        await retry('/renewal-supplement/qr');
        await rejectWrite(
            treasury,
            treasuryPath + '/renewal-supplement/reconcile',
            /exact supplemental amount/,
            422,
            undefined,
            { 'X-Permit-Rehearsal-Short-Supplement': '1' }
        );
        await assertHold();
        await screenshot(treasury, '05a-supplemental-qr.png');
        await button(treasury, 'Check supplemental payment').click();
        await treasury.getByText(/Supplemental receipting is pending/).waitFor();
        await retry('/renewal-supplement/reconcile');
        await assertHold();
        await field(treasury, 'receipt_number').fill(reference);
        await treasury.getByLabel('Supplemental receipt date').fill(fixture.today);
        await button(treasury, 'Record supplemental receipt').click();
        await retry('/renewal-supplement/receipt', { receipt_number: reference, receipt_date: fixture.today });
    } else {
        const decision = { disposition: treasuryCase, reference, amount: '50.00', confirmed: '1' };
        await rejectWrite(treasury, treasuryPath + '/renewal-decrease/resolve', /overpayment|exact/i, 422, {
            ...decision,
            amount: '49.99',
        });
        await assertHold();
        await field(treasury, 'disposition').selectOption(treasuryCase);
        await field(treasury, 'reference').fill(reference);
        await field(treasury, 'amount').fill(decision.amount);
        await field(treasury, 'confirmed').check();
        await button(treasury, 'Record Treasury decision').click();
        await retry('/renewal-decrease/resolve', decision);
    }
    await treasury.getByText('Reconciled total ₱' + correctedFee, { exact: true }).waitFor();
    await screenshot(treasury, '05b-treasury-reconciled.png');
    return { mode: treasuryCase, reference, authority, correctedFee };
}

async function replaceProjectDocument(
    admin,
    engineer,
    customer,
    otherCustomer,
    application,
    officeUrl,
    paymentLink,
    project
) {
    const reason = demolition
        ? 'Add the debris sorting and hauling details to the debris management plan.'
        : excavation
          ? 'Add pavement reinstatement details to the site restoration plan.'
          : 'Show the lot dimensions on the site plan.';
    const [documentLabel, filename] = demolition || excavation ? secondaryDocument : primaryDocument;
    const kind = path.basename(filename, '.pdf');
    const originalFile = kind + '.pdf';
    const replacementFile = kind + '_revised.pdf';
    await field(engineer, 'kind').selectOption(kind);
    await engineer.getByLabel('Reason for replacement', { exact: true }).fill(reason);
    await button(
        engineer,
        approvedCorrections ? 'Return approved ' + service + ' for document correction' : 'Request document replacement'
    ).click();
    await engineer
        .getByText(
            approvedCorrections
                ? 'Approved assessment superseded. Document correction requested.'
                : 'Document correction requested.',
            { exact: true }
        )
        .waitFor();
    const history = engineer.getByRole('region', { name: 'Document correction history' });
    await history.getByText('Awaiting applicant replacement', { exact: true }).waitFor();
    await history.getByText(reason, { exact: true }).waitFor();
    await history.getByText(new RegExp(documentLabel + '.*Requested by Recorder Approver')).waitFor();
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
    await prompt.getByLabel('Replacement PDF (up to 2 MB)').setInputFiles(path.join(evidence, replacementFile));
    await button(prompt, 'Submit replacement to Engineering').click();
    await customer.getByText('Replacement document submitted for Engineering review.', { exact: true }).waitFor();
    await customer.getByText(/Waiting for Engineering.*Payment is unavailable/).waitFor();
    assert.equal(await paymentLink.count(), 0);
    await rejectWrite(admin, '/admin/permit-assessments/applications/' + application, /office|assessment/i);

    await engineer.goto(base + '/admin/permit-office-inbox');
    await engineer.getByRole('link', { name: project + ' · Engineering', exact: true }).click();
    await engineer.waitForURL(officeUrl);
    for (const [label, expected] of [
        ['Original PDF', originalFile],
        ['Replacement PDF', replacementFile],
    ]) {
        const url = await history.getByRole('link', { name: label, exact: true }).getAttribute('href');
        const response = await engineer.request.get(url);
        assert.equal(response.status(), 200);
        assert.deepEqual(await response.body(), fs.readFileSync(path.join(evidence, expected)));
    }
    const current = await engineer
        .getByRole('link', { name: documentLabel + ' (PDF)', exact: true })
        .getAttribute('href');
    const currentPdf = await engineer.request.get(current);
    assert.equal(currentPdf.status(), 200);
    assert.deepEqual(await currentPdf.body(), fs.readFileSync(path.join(evidence, replacementFile)));
    await screenshot(engineer, '02b-building-correction-audit.png');
    return correction;
}

async function commissionNewBusiness(page) {
    const root = path.resolve(__dirname, '../..');
    await page.goto(base + '/admin/permit-workflow/lines-of-business');
    await field(page, 'workbook').setInputFiles(path.join(root, 'tests/Fixtures/blank-store-commissioning/classifications.xlsx'));
    await button(page, 'Preview workbook').click();
    await button(page, 'Apply reviewed import').click();
    await page.getByText('Reviewed classifications imported.', { exact: true }).waitFor();
    await page.goto(base + '/admin/permit-workflow/questions');
    await field(page, 'workbook').setInputFiles(path.join(root, 'resources/catalog/permit-questions-all-60-classifications.xlsx'));
    await field(page, 'name').fill('Four-service applicant questions');
    await button(page, 'Import as draft').click();
    await field(page, 'reviewed').check();
    await button(page, 'Publish question revision').click();
    await button(page, 'Use on storefront').click();
    await page.getByText('Selected for the storefront.', { exact: true }).waitFor();

    await page.goto(base + '/admin/permit-workflow/fees');
    await page.getByText('Import a fee draft', { exact: true }).click();
    await field(page, 'draft_name').fill('Riverglen four-service business fee');
    await field(page, 'draft_yaml').fill(fs.readFileSync(path.join(root, 'tests/Fixtures/blank-store-commissioning/riverglen/fees.yaml'), 'utf8'));
    await button(page, 'Save for preview').click();
    await page.getByRole('link', { name: /Review draft.*fixed-fee publication/ }).click();
    await button(page, 'Publish fixed-fee revision').click();
    const message = await page.getByText(/Published fixed-fee revision #\d+\./).innerText();
    const revision = message.match(/#(\d+)/)[1];
    await field(page, 'revision').selectOption(revision);
    await button(page, 'Use for new applications').click();
    await page.getByText('Fixed-fee revision #' + revision + ' selected for new staff-reviewed applications.', { exact: true }).first().waitFor();
    if (fulfillAll) {
        await page.goto(base + '/admin/permit-workflow');
        await field(page, 'default[mode]').selectOption('multiple_officers');
        await field(page, 'default[definition_id]').selectOption(String(fixture.staffDefinition));
        await button(page, 'Review workflow settings').click();
        await button(page, 'Publish for new applications').click();
        await page.getByText(/Workflow settings published for new applications/i).waitFor();
    }
    return Number(revision);
}

async function verifyServiceCards(page, demolitionVisible, suffix) {
    for (const [url, selector, name] of [
        ['/', '.civic-hero .civic-actions', 'homepage'],
        ['/business-permits', '[aria-label="Business permit services"]', 'applications'],
    ]) {
        await page.goto(base + url);
        const links = page.locator(selector).getByRole('link');
        for (const label of ['New Business Permit', 'Building Permit', 'Excavation Permit']) {
            await links.filter({ hasText: new RegExp('^' + label) }).waitFor();
        }
        const demolitionCard = links.filter({ hasText: /^Demolition Permit/ });
        if (demolitionVisible) await demolitionCard.waitFor();
        else assert.equal(await demolitionCard.count(), 0);
        await screenshot(page, 'four-services-' + name + '-' + suffix + '.png');
    }
}

async function submitNewBusiness(page) {
    await page.goto(base + '/');
    await page.getByRole('link', { name: /^New Business Permit/ }).click();
    await page.locator('input[name="classifications[]"][value="MAYOR-MANUFACTURER-1"]').check();
    await button(page, 'Continue to questions').click();
    await field(page, 'answers[employee_count]').fill('3');
    await button(page, /Continue application/).click();
    await page.getByRole('link', { name: /Untitled application/ }).click();
    for (const [name, value] of Object.entries({
        business_name: 'Riverglen Test Manufacturer', owner_name: 'Test applicant',
        business_address: 'Riverglen Civic Annex', nature_of_business: 'Food manufacturing',
        contact_number: '09000000000',
    })) await field(page, name).fill(value);
    const id = Number(page.url().match(/business-permits\/(\d+)\/edit/)[1]);
    await button(page, /Save draft/).click();
    await page.getByText(/Your draft has been saved/).waitFor();
    await button(page, /Review and sign/).click();
    await field(page, 'undertaking').check();
    const canvas = page.locator('#permit-signature');
    await canvas.scrollIntoViewIfNeeded();
    const box = await canvas.boundingBox();
    await page.mouse.move(box.x + 30, box.y + 35);
    await page.mouse.down();
    await page.mouse.move(box.x + 75, box.y + 65, { steps: 6 });
    await page.mouse.move(box.x + 130, box.y + 30, { steps: 8 });
    await page.mouse.up();
    await button(page, /Sign and submit/).click();
    await page.getByText('Your application has been submitted for review.', { exact: true }).waitFor();
    await screenshot(page, 'four-services-new-business-submitted.png');
    return id;
}

async function publishBuilding(page, minor, amount, template = null, visible = true) {
    await page.goto(base + '/admin/permit-workflow/guide');
    await page.getByText('Live pilot inactive', { exact: true }).waitFor();
    const building = page.getByRole('region', { name: service + ' commissioning' });
    await building.getByLabel('Published office workflow').selectOption(String(fixture.definition));
    await building.getByLabel('Fixed development fee (centavos)').fill(String(minor));
    if (!excavation && !demolition) {
        await building.getByLabel('Proof of authority to build on the site', { exact: true }).setChecked(!template);
        await building
            .getByLabel('Construction scope and specifications', { exact: true })
            .setChecked(Boolean(template));
    }
    await building.getByLabel('Published ' + service + ' template').selectOption(template ? String(template) : '');
    if (demolition) {
        await building.getByLabel('Storefront service label').fill(fixture.storefrontLabel);
        await building.getByLabel('Accept new applications on the storefront').setChecked(visible);
    }
    await field(building, 'confirmed').check();
    await button(building, 'Publish ' + service + ' configuration').click();
    const selection = building.getByText(new RegExp('Selected revision #\\d+.*₱' + amount.replace('.', '\\.')));
    return Number((await selection.innerText()).match(/revision #(\d+)/)[1]);
}

async function saveRiverglenTemplateDraft(page) {
    await page.goto(base + '/admin/permit-workflow/templates');
    await page.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    await page.locator('#permit-template-name').fill(fixture.templateName);
    await page.locator('#permit-template-background').setInputFiles(fixture.artwork);
    await button(page, 'Save draft').click();
    await page.getByRole('row').filter({ hasText: fixture.templateName }).getByText('Draft', { exact: true }).waitFor();
    await screenshot(page, '00a-operator-one-saved-draft.png');
}

async function handoffRiverglenTemplate(page) {
    await page.goto(base + '/admin/permit-workflow/guide');
    await page.getByText('Live pilot inactive', { exact: true }).waitFor();
    const guide = page.getByRole('region', { name: service + ' commissioning' });
    const draft = guide
        .getByLabel('Published ' + service + ' template')
        .locator('option')
        .filter({ hasText: fixture.templateName });
    assert.match(await draft.innerText(), /draft/);
    assert.ok(await draft.isDisabled());
    assert.equal(await guide.getByText(/Selected revision #/).count(), 0);
    const templateId = Number(await draft.getAttribute('value'));
    const endpoint = new URL(await guide.locator('form').getAttribute('action'), base).pathname;
    await rejectWrite(page, endpoint, new RegExp('Publish the ' + service + ' template before selecting it'), 422, {
        definition: fixture.definition,
        fee_minor: fixture.amountMinor,
        confirmed: '1',
        template: templateId,
    });
    await guide
        .getByText(fixture.templateName + ' · Draft, awaiting review and publication', { exact: true })
        .waitFor();
    await guide.screenshot({ path: path.join(evidence, '00b-operator-two-draft-blocker.png') });
    await guide.getByRole('link', { name: 'open Permit PDF templates' }).click();
    const draftRow = page.getByRole('row').filter({ hasText: fixture.templateName });
    const specimen = await draftRow.getByRole('link', { name: /Open specimen PDF/ }).getAttribute('href');
    const preview = await page.request.get(new URL(specimen, base).href);
    assert.equal(preview.status(), 200);
    const bytes = await preview.body();
    assert.equal(bytes.subarray(0, 5).toString(), '%PDF-');
    fs.writeFileSync(
        path.join(
            evidence,
            excavation || demolition ? service + ' template specimen.pdf' : 'Riverglen template specimen.pdf'
        ),
        bytes
    );
    await field(page, 'reviewed').check();
    await button(page, /^Publish$/).click();
    const row = page.getByRole('row').filter({ hasText: fixture.templateName });
    await row.getByText('Published', { exact: true }).waitFor();
    await screenshot(page, '00-riverglen-template.png');
    await page.goto(base + '/admin/permit-workflow/guide');
    const option = page
        .getByLabel('Published ' + service + ' template')
        .locator('option')
        .filter({ hasText: fixture.templateName });
    assert.ok(await option.isEnabled());
    assert.equal(Number(await option.getAttribute('value')), templateId);
    return templateId;
}

async function verifyGuardedFlowchart(admin) {
    const graph = (page) => page.locator('[data-workflow-canvas] svg');
    const expected = {
        document_requested: 'orders',
        document_replaced: 'orders',
        payment_reconciliation_started: 'payment',
        payment_closed_unpaid: 'payment',
        superseded_for_document_correction: 'orders',
        treasury_correction_opened: 'authorization',
        treasury_correction_reconciled: 'authorization',
    };
    const assertGraph = async () => {
        await graph(admin).waitFor();
        for (const [event, target] of Object.entries(expected)) {
            const rule = graph(admin).locator(
                '[data-workflow-guard="' + event + '"][data-workflow-target="' + target + '"]'
            );
            assert.match(await rule.textContent(), /Requires/);
        }
    };
    await admin.goto(base + '/admin/permit-workflow/definitions/create?template=office-guarded');
    await assertGraph();
    await admin.getByRole('status').filter({ hasText: 'Validation passed' }).waitFor();
    await screenshot(admin, '00-guarded-workflow-live-editor.png');
    await admin.goto(base + '/admin/permit-workflow/definitions/' + fixture.definition);
    await assertGraph();
    await admin.getByText('Published', { exact: true }).waitFor();
    await screenshot(admin, '00-guarded-workflow-published.png');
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
async function reconcileIssuedProject(customer, engineer, treasury, edit, officeUrl, paymentLink, project) {
    await customer.goto(edit);
    await paymentLink.click();
    await button(customer, /Generate QR Ph/).click();
    const qr = customer.getByRole('img', { name: 'QR Ph payment instructions' });
    await qr.waitFor();
    const checkout = customer.url();
    const payment = Number(new URL(checkout).pathname.split('/').at(-1));
    await screenshot(customer, '03a-original-issued-qr.png');

    await engineer.goto(officeUrl);
    const returnButton = button(engineer, 'Return approved ' + service + ' for document correction');
    assert.equal(await returnButton.count(), 0);
    const denyReturn = () =>
        rejectWrite(engineer, new URL(officeUrl).pathname, /Treasury must reconcile any issued QR Ph/i, 422, {
            action: 'correct-approved-document',
            kind: demolition ? 'debris_management_plan' : excavation ? 'site_restoration_plan' : 'site_plan',
            reason: 'Test attempted return before final unpaid confirmation.',
        });
    await denyReturn();
    const treasuryPath = '/admin/permit-treasury/' + payment;
    await treasury.goto(base + '/admin/permit-treasury');
    await treasury
        .getByRole('row')
        .filter({ hasText: project })
        .locator('a[href$="' + treasuryPath + '"]')
        .click();
    const form = treasury.locator('form[action$="' + servicePath + '/reconcile"]');
    const endpoint = await form.getAttribute('action');
    const token = await field(form, '_token').inputValue();
    await button(form, 'Reconcile original QR for correction').click();
    const message = {
        confirmed: 'Original payment confirmed.',
        final_unpaid: 'Provider closed the original request unpaid.',
        pending: 'Original payment is pending or requires review.',
    }[issuedOutcome];
    assert.ok(message);
    await treasury.getByRole('status').filter({ hasText: message }).waitFor();
    const retry = await treasury.request.post(endpoint, { form: { _token: token } });
    assert.equal(retry.status(), 200);
    assert.ok((await retry.text()).includes(message));
    await treasury.reload();
    await screenshot(treasury, '03b-issued-qr-treasury-status.png');

    await customer.goto(checkout);
    assert.equal(await qr.count(), 0);
    assert.equal(await button(customer, /Generate QR Ph/).count(), 0);
    await engineer.goto(officeUrl);
    if (issuedOutcome === 'final_unpaid') {
        await customer.getByText(/original QR Ph request was closed unpaid/).waitFor();
        await returnButton.waitFor();
    } else {
        assert.equal(await returnButton.count(), 0);
        await denyReturn();
        if (issuedOutcome === 'pending') {
            await customer.getByText(/Treasury is reconciling this QR Ph request/).waitFor();
            await screenshot(customer, '03c-applicant-payment-hold.png');
        } else {
            await customer.getByText(/Payment confirmed by the provider/).waitFor();
        }
    }
    return { checkout, payment };
}

async function approveBuildingAssessment(admin, verifier, approver, customer, project, paymentLink, fee = { line: service + ' fee', amount }) {
    await admin.goto(base + '/admin/permit-assessments');
    const row = admin.getByRole('row').filter({ hasText: project });
    await button(row, 'Start assessment').click();
    await admin.waitForURL('**/admin/permit-assessments/*');
    const assessmentUrl = admin.url();
    const assessment = Number(new URL(assessmentUrl).pathname.split('/').at(-1));
    const paymentEndpoint = '/admin/permit-assessments/' + assessment + '/payment';
    await admin
        .getByRole('row')
        .filter({ hasText: fee.line })
        .getByText('₱' + fee.amount, { exact: true })
        .waitFor();
    if (fee.splitReceipts) {
        const group = admin.getByRole('row').filter({ hasText: 'Renewal processing fee' });
        await field(group, 'receipt_group').fill('processing');
        await button(group, 'Save group').click();
        await admin.getByText('Receipt group saved on the draft charge.', { exact: true }).waitFor();
    }
    assert.equal(await button(admin, 'Prepare payment request').count(), 0);
    await rejectWrite(admin, paymentEndpoint, /approved assessment|approved/i);
    await button(admin, /Submit and lock/).click();
    await verifier.goto(assessmentUrl);
    await button(verifier, 'Verify snapshot').click();
    await verifier.getByText(/Verified · Awaiting approval/).waitFor();
    if (fee.restrictedRoles) {
        assert.equal((await submitWrite(verifier, paymentEndpoint)).status(), 401);
    } else {
        await rejectWrite(verifier, paymentEndpoint, /approved assessment|approved/i);
    }
    await customer.reload();
    assert.equal(await paymentLink.count(), 0);
    await screenshot(verifier, '03-payment-held-for-approval.png');

    await approver.goto(assessmentUrl);
    await button(approver, 'Approve assessment').click();
    await approver.getByText('Submitted total: ₱' + (fee.total || fee.amount), { exact: true }).waitFor();
    await button(approver, 'Prepare payment request').click();
    await approver.getByText('Payment request prepared for the approved assessment.', { exact: true }).waitFor();
    return { assessment, assessmentUrl, paymentEndpoint };
}

async function expectInbox(page, project, notification) {
    await page.goto(base + '/business-permits/inbox');
    const message = page.getByRole('article').filter({ hasText: project }).filter({ has: page.getByRole('heading', { name: notification, exact: true }) });
    await message.first().waitFor();
    await message.first().getByText(new RegExp(project + ' · (Unread|Read)')).waitFor();
}

async function fulfillBaseline(pages, scenario) {
    const { admin, verifier, engineer, customer, otherCustomer, assessmentApprover = engineer } = pages;
    const { id, project, code, fee, line, engineering } = scenario;
    const edit = base + '/business-permits/' + id + '/edit';
    const officeUrl = base + '/admin/business-permits/' + id + '/offices';
    const paymentLink = customer.getByRole('link', { name: /Review assessment and payment/ });
    await admin.goto(base + '/admin/business-permits/' + id);
    await button(admin, 'Start review').click();
    await button(admin, 'Complete review').click();
    if (engineering) {
        await engineer.goto(officeUrl);
        if (pages.handoffTreasury) {
            const office = await field(engineer, 'office').first().inputValue();
            const action = new URL(officeUrl).pathname;
            const data = { action: 'order', office, amount: '0.00', reference: 'Out-of-role rehearsal' };
            assert.equal((await submitWrite(pages.handoffTreasury, action, data)).status(), 401);
            assert.equal((await submitWrite(admin, action, data)).status(), 403);
        }
        await field(engineer, 'amount').fill('0.00');
        await field(engineer, 'reference').fill('TEST-FOUR-SERVICES Engineering review complete');
        await button(engineer, 'Record office outcome').click();
        await engineer.getByText(/Office outcome.*TEST-FOUR-SERVICES/).waitFor();
    }
    await customer.goto(edit);
    const approved = await approveBuildingAssessment(admin, verifier, assessmentApprover, customer, project, paymentLink, { line, amount: scenario.splitReceipts ? '500.00' : fee, total: fee, splitReceipts: scenario.splitReceipts, restrictedRoles: Boolean(pages.handoffTreasury) });
    await expectInbox(customer, project, 'Assessment ready');
    await customer.goto(edit);
    await paymentLink.click();
    await customer.getByText('Development simulation. No money will be collected.', { exact: true }).waitFor();
    assert.equal(await customer.locator('.civic-fee-card__amount').innerText(), '₱' + fee);
    const payment = new URL(customer.url()).pathname.split('/').at(-1);
    await button(customer, /Generate QR Ph/).click();
    await customer.getByRole('img', { name: 'QR Ph payment instructions' }).waitFor();
    await screenshot(customer, code + '-simulated-qr.png');
    if (scenario.pending) return { payment, assessmentUrl: approved.assessmentUrl };
    await button(customer, /Check payment status/).click();
    return settleBaseline({ verifier, engineer, customer, otherCustomer }, scenario, payment);
}

async function settleBaseline({ verifier, engineer, customer, otherCustomer, observer = engineer, releaseOfficer = engineer }, scenario, payment) {
    const { id, project, code, fee, sku, engineering, priorPermit, dates } = scenario;
    const edit = base + '/business-permits/' + id + '/edit';
    const officeUrl = base + '/admin/business-permits/' + id + '/offices';
    await customer.getByText(/Payment confirmed by the provider/).waitFor();
    const link = await customer.getByRole('link', { name: 'View Bagisto order' }).getAttribute('href');
    const order = new URL(link, base).pathname.split('/').at(-1);
    await observer.goto(base + '/admin/sales/orders/view/' + order);
    const invoice = observer.locator('a[href*="/sales/invoices/view/"]');
    if (!(await invoice.isVisible())) await observer.getByText(/Invoices\s*\(1\)/i).click();
    await invoice.click();
    await observer.getByText('SKU - ' + sku, { exact: true }).waitFor();
    await observer.getByText('₱' + fee, { exact: true }).first().waitFor();
    await screenshot(observer, code + '-invoice.png');

    const prefix = scenario.referencePrefix ?? code.toUpperCase();
    const receipt = 'TEST-' + prefix + '-OR-' + id;
    await verifier.goto(base + '/admin/permit-treasury/' + payment);
    await button(verifier, 'Record collection').click();
    const receiptUrl = verifier.url();
    async function recordReceipt(group, number, operator = verifier) {
        await operator.goto(receiptUrl);
        const form = group === 'general' && !scenario.splitReceipts ? operator : operator.locator('form').filter({
            has: operator.locator('[name="receipt_group"][value="' + group + '"]'),
        });
        await field(form, 'receipt_number').fill(number);
        await field(form, 'receipt_date').fill(fixture.today);
        await button(form, 'Record receipt details').click();
        await operator.getByText('Receipt ' + number + ' · ' + fixture.today).waitFor();
    }
    await recordReceipt('general', receipt, scenario.splitReceipts ? scenario.preparer : verifier);
    if (scenario.splitReceipts) {
        const exception = await openException(verifier, id, 'Incomplete receipt groups');
        assert.ok(exception.text.includes(receipt + ' · ₱500.00'));
        await screenshot(verifier, 'treasury-exception-incomplete-receipts.png');
        await customer.goto(edit);
        assert.equal(await customer.getByRole('link', { name: 'Download official receipt', exact: true }).count(), 0);
        await engineer.goto(base + '/admin/permit-treasury');
        await rejectWrite(engineer, '/admin/permit-release/' + id + '/authorize', /official receipts for all approved groups/i, 422, {
            authorization_reference: 'TEST-RECEIPT-HOLD', requirements_confirmed: '1',
        });
        await recordReceipt('processing', receipt + '-PROCESSING');
        await verifier.getByText(/Recorded by Recorder Verifier/).first().waitFor();
        await assertExceptionCleared(verifier, id);
    }
    if (scenario.receiptRecorded) await scenario.receiptRecorded({ payment, receipt });
    await expectInbox(customer, project, 'Official receipt available');
    await customer.goto(edit);
    const receiptPdf = await capturePdf(customer, 'Download official receipt', code + ' receipt.pdf');
    assert.ok(receiptPdf.text.includes(receipt));
    if (scenario.splitReceipts) {
        for (const value of [receipt + '-PROCESSING', 'PHP 500.00', 'PHP 25.00']) assert.ok(receiptPdf.text.includes(value));
    } else {
        assert.ok(receiptPdf.text.includes('PHP ' + fee));
    }
    assert.equal(await customer.getByRole('link', { name: 'Download permit PDF' }).count(), 0);
    if (engineering) {
        await engineer.goto(officeUrl);
        await field(engineer, 'note').fill('TEST-FOUR-SERVICES certification');
        await button(engineer, 'Certify office work').click();
        await engineer.getByText(/Certified.*TEST-FOUR-SERVICES/).waitFor();
    }
    await releaseOfficer.goto(base + '/admin/permit-release/' + id);
    await field(releaseOfficer, 'authorization_reference').fill('TEST-FOUR-SERVICES-AUTH');
    await field(releaseOfficer, 'requirements_confirmed').check();
    if (releaseOfficer !== engineer) {
        const route = '/admin/permit-release/' + id + '/authorize';
        const authorization = { authorization_reference: 'TEST-BLOCKED', requirements_confirmed: '1' };
        assert.equal((await submitWrite(verifier, route, authorization)).status(), 401);
        assert.equal((await submitWrite(engineer, route, authorization)).status(), 401);
        assert.equal((await submitWrite(releaseOfficer, '/admin/permit-treasury/' + payment + '/receipt', {
            receipt_number: 'TEST-BLOCKED', receipt_date: fixture.today, receipt_group: 'general',
        })).status(), 401);
        await screenshot(releaseOfficer, 'treasury-role-authorized-release.png');
    }
    await button(releaseOfficer, 'Record authorization').click();
    const permit = 'TEST-' + prefix + '-' + id;
    for (const [name, value] of Object.entries({
        permit_number: permit, municipality: 'Riverglen Development', signatory_name: 'Test Municipal Signatory',
        signatory_title: 'Development only', issued_on: fixture.today, valid_from: fixture.today,
        valid_until: fixture.today, ...dates, statement: 'Rehearsal only.',
    })) await field(releaseOfficer, name).fill(value);
    if (await field(releaseOfficer, 'heading').isVisible()) await field(releaseOfficer, 'heading').fill('Business Permit');
    await field(releaseOfficer, 'issue_confirmed').check();
    const issueForm = button(releaseOfficer, 'Issue permit PDF');
    const [issuanceResponse] = await Promise.all([
        releaseOfficer.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith('/issue')),
        issueForm.click(),
    ]);
    assert.equal(issuanceResponse.status(), 302, 'Permit issuance did not redirect');
    try {
        await field(releaseOfficer, 'released_to').fill('Test applicant');
    } catch (error) {
        await screenshot(releaseOfficer, code + '-issuance-failure.png');
        throw new Error('Permit issuance did not open release: ' + (await releaseOfficer.locator('main').innerText().catch(() => releaseOfficer.locator('body').innerText())).slice(-4000), { cause: error });
    }
    await field(releaseOfficer, 'handover_confirmed').check();
    if (releaseOfficer !== engineer) {
        const release = { permit_number: permit, released_to: 'Test applicant', handover_confirmed: '1' };
        assert.equal((await submitWrite(verifier, '/admin/permit-release/' + id + '/release', release)).status(), 401);
        assert.equal((await submitWrite(engineer, '/admin/permit-release/' + id + '/release', release)).status(), 401);
    }
    if (releaseOfficer !== engineer) {
        const endpoint = '/admin/permit-release/' + id + '/release';
        const outcome = await submitWrite(releaseOfficer, endpoint, {
            permit_number: permit, released_to: 'Test applicant', handover_confirmed: '1',
        }, { Referer: releaseOfficer.url() });
        assert.equal(outcome.status(), 200, 'Release officer could not release the permit: ' + (await outcome.text()).slice(0, 250));
        await releaseOfficer.goto(base + '/admin/permit-release/' + id);
        await releaseOfficer.getByText('Permit ' + permit + ' · Released to Test applicant', { exact: true }).waitFor();
        await screenshot(releaseOfficer, 'treasury-role-permit-released.png');
        await customer.goto(base + '/business-permits/inbox');
        const releasedMessages = await customer.locator('article').allTextContents();
        assert.ok(releasedMessages.some(text => text.includes('Business permit released') && text.includes(project)));
    } else {
        await button(releaseOfficer, 'Record release').click();
        await expectInbox(customer, project, 'Business permit released');
    }
    await customer.goto(edit);
    const permitPdf = await capturePdf(customer, 'Download permit PDF', code + ' permit.pdf');
    for (const value of [receipt, permit, project]) assert.ok(permitPdf.text.includes(value), 'Missing ' + value);
    if (priorPermit) {
        for (const value of [priorPermit, dates.valid_from + ' to ' + dates.valid_until]) {
            assert.ok(permitPdf.text.includes(value), 'Missing ' + value);
        }
    }
    for (const pdf of [receiptPdf, permitPdf]) {
        assert.equal((await otherCustomer.request.get(pdf.url)).status(), 404);
    }
    console.log('Verified release and private downloads for ' + project);
    return permit;
}

async function verifyReconciliation(page, customer, expected, capture = 'cross-service-admin-reconciliation.png') {
    await page.goto(base + '/admin/permit-treasury');
    await page.getByRole('link', { name: 'Cross-service reconciliation', exact: true }).click();
    await page.getByRole('heading', { name: 'Cross-service reconciliation', exact: true }).waitFor();
    assert.equal(await page.locator('tbody tr').count(), expected.length);
    const detailUrls = new Set();
    for (const entry of expected) {
        const row = page.getByRole('row').filter({ hasText: new RegExp('Application #' + entry.id + '\\b') });
        await row.getByText(entry.service + ' · Application #' + entry.id, { exact: true }).waitFor();
        const assessment = row.getByRole('cell').nth(0);
        await assessment.getByText('Fee revision #' + entry.revision, { exact: true }).waitFor();
        await assessment.getByText('₱' + entry.amount + ' · Approved', { exact: true }).waitFor();
        await assessment.getByText(/^Snapshot [a-f0-9]{12}$/).waitFor();
        const qr = row.getByRole('cell').nth(1);
        await qr.getByText('₱' + entry.amount + ' requested', { exact: true }).waitFor();
        const invoice = row.getByRole('cell').nth(2);
        if (entry.pending) {
            await qr.getByText('QR Ph awaiting payment', { exact: true }).waitFor();
            await invoice.getByText('Invoice pending', { exact: true }).waitFor();
            await row.getByText('Official receipt pending', { exact: true }).waitFor();
            await row.getByText('Release pending payment', { exact: true }).waitFor();
            assert.equal(await row.getByRole('link', { name: 'Release record' }).count(), 0);
            continue;
        }
        await qr.getByText('₱' + entry.amount + ' confirmed', { exact: true }).waitFor();
        const invoiceLink = invoice.getByRole('link', { name: /^Invoice #/ });
        await invoiceLink.waitFor();
        await invoice.getByText('₱' + entry.amount + ' · Paid', { exact: true }).waitFor();
        const receipts = entry.receipts || [[entry.receipt, entry.amount]];
        for (const [receipt, amount] of receipts) await row.getByText(receipt + ' · ₱' + amount, { exact: true }).waitFor();
        await row.getByText('Permit released', { exact: true }).waitFor();
        await row.getByText(entry.permit, { exact: true }).waitFor();
        const urls = await row.locator('a[href]').evaluateAll(links => links.map(link => link.href));
        for (const pattern of [/\/permit-assessments\/\d+$/, /\/sales\/invoices\/view\/\d+$/,
            /\/permit-treasury\/\d+$/, new RegExp('/permit-release/' + entry.id + '$')]) {
            const url = urls.find(value => pattern.test(value));
            assert.ok(url, 'Missing reconciliation detail link for application ' + entry.id + ': ' + pattern);
            detailUrls.add(url);
        }
    }
    await screenshot(page, capture);
    for (const url of detailUrls) {
        assert.equal((await page.request.get(url, { maxRedirects: 0 })).status(), 200, url);
    }
    const customerRequest = await customer.request.get(page.url(), { maxRedirects: 0 });
    assert.ok([302, 401, 403].includes(customerRequest.status()));
    console.log('Verified ' + expected.filter(entry => !entry.pending).length + ' released records in Admin reconciliation.');
}

async function reconciliationRows(page) {
    const rows = await page.locator('tbody tr').evaluateAll(elements => elements.map(row => ({
        id: row.querySelector('th')?.textContent.match(/Application #(\d+)/)?.[1],
        text: row.innerText,
        links: [...row.querySelectorAll('a[href]')].map(link => link.getAttribute('href')),
        hashes: [...row.querySelectorAll('[title]')].map(element => element.title),
    })));
    return Object.fromEntries(rows.filter(row => row.id).map(row => [row.id, row]));
}

function completedRows(rows, completed) {
    return Object.fromEntries(completed.map(({ id }) => {
        assert.ok(rows[id], 'Missing completed application #' + id);
        return [id, rows[id]];
    }));
}

async function openException(page, id, label) {
    await page.goto(base + '/admin/permit-treasury/exceptions');
    await page.getByRole('heading', { name: 'Treasury exceptions', exact: true }).waitFor();
    const rows = await reconciliationRows(page);
    const row = rows[id];
    assert.ok(row?.text.includes(label), 'Missing ' + label + ' for #' + id + ': ' + JSON.stringify(rows));
    return row;
}

async function assertExceptionCleared(page, id) {
    await page.goto(base + '/admin/permit-treasury/exceptions');
    await page.getByRole('heading', { name: 'Treasury exceptions', exact: true }).waitFor();
    assert.equal((await reconciliationRows(page))[id], undefined);
}

async function rehearsePaymentExceptions(pages, application, payment, assessmentUrl) {
    const { admin, verifier, customer } = pages;
    const treasuryCheck = '/admin/permit-treasury/' + payment + '/recheck';
    const paymentCheck = '/admin/permit-payments/' + payment + '/reconcile';
    const collection = '/admin/permit-treasury/' + payment + '/collection';
    await admin.goto(assessmentUrl);
    const held = await submitWrite(admin, paymentCheck, {}, {
        'X-Permit-Rehearsal-Short-Payment': '1', Referer: assessmentUrl,
    });
    assert.equal(held.status(), 200, 'The assessment operator could not check the issued QR');

    const mismatch = await openException(verifier, application, 'Payment evidence mismatch');
    if (restrictedTreasury) {
        assert.equal((await submitWrite(admin, treasuryCheck)).status(), 401);
        assert.equal((await submitWrite(admin, paymentCheck)).status(), 401);
        assert.equal((await submitWrite(pages.engineer, treasuryCheck)).status(), 401);
        assert.equal((await submitWrite(pages.releaseOfficer, treasuryCheck)).status(), 401);
        assert.equal((await submitWrite(pages.engineer, collection)).status(), 401);
        assert.equal((await submitWrite(admin, collection)).status(), 401);
        assert.equal((await submitWrite(verifier, '/admin/permit-assessments/applications/' + application)).status(), 401);
    }
    assert.ok(mismatch.text.includes('₱924.99 reported by provider'));
    assert.ok(mismatch.text.includes('Invoice pending'));
    await rejectWrite(verifier, collection, /fully provider-confirmed payment/i);
    await customer.reload();
    assert.equal(await customer.getByRole('img', { name: 'QR Ph payment instructions' }).count(), 0);
    await screenshot(verifier, 'treasury-exception-payment-mismatch.png');

    await verifier.goto(base + '/admin/permit-treasury/' + payment);
    const recheck = button(verifier, 'Recheck provider evidence');
    await verifier.route('**' + treasuryCheck, route => route.continue({
        headers: { ...route.request().headers(), 'X-Permit-Rehearsal-Invoice-Unavailable': '1' },
    }));
    await recheck.click();
    await verifier.unroute('**' + treasuryCheck);
    const missing = await openException(verifier, application, 'Paid invoice missing or invalid');
    assert.ok(missing.text.includes('₱925.00 confirmed'));
    assert.ok(missing.text.includes('No linked invoice'));
    await rejectWrite(verifier, collection, /recover the paid Bagisto invoice/i);
    await screenshot(verifier, 'treasury-exception-missing-invoice.png');

    await verifier.goto(base + '/admin/permit-treasury/' + payment);
    await button(verifier, 'Recover Bagisto invoice').click();
    const resolverName = restrictedTreasury ? 'Handoff Treasury' : 'Recorder Verifier';
    const preparerName = restrictedTreasury ? 'Handoff Assessment' : 'Recorder Preparer';
    await verifier.getByText(new RegExp('Bagisto invoice recovered · ' + resolverName)).waitFor();
    await verifier.getByText(new RegExp('Provider payment confirmed · ' + resolverName)).waitFor();
    await verifier.getByText(new RegExp('Payment held for review · ' + preparerName)).waitFor();
    assert.ok((await submitWrite(verifier, treasuryCheck)).ok());
    await screenshot(verifier, 'treasury-exception-payment-audit.png');
    await assertExceptionCleared(verifier, application);
}

async function finishTreasuryHandoff(pages, scenario, { payment, assessmentUrl }, completed) {
    const receiver = pages.verifier;
    const report = base + '/admin/permit-treasury/reconciliation';
    await receiver.goto(report);
    const rows = await reconciliationRows(receiver);
    const before = completedRows(rows, completed);
    const pending = rows[scenario.id];
    assert.match(pending?.text || '', /QR Ph awaiting payment/);
    if (treasuryExceptions) {
        await rehearsePaymentExceptions(pages, scenario.id, payment, assessmentUrl);
    } else {
        const assessmentUrl = pending.links.find(url => /\/permit-assessments\/\d+$/.test(url));
        assert.ok(assessmentUrl);
        await receiver.goto(new URL(assessmentUrl, base).href);
        const check = button(receiver, 'Check provider payment status');
        const checkUrl = '/admin/permit-payments/' + payment + '/reconcile';
        await check.click();
        await receiver.getByText('Provider confirmation is recorded.', { exact: false }).waitFor();
        assert.ok((await submitWrite(receiver, checkUrl)).ok());
    }
    await receiver.goto(report);
    const confirmed = (await reconciliationRows(receiver))[scenario.id];
    for (const value of ['₱925.00 confirmed', '₱925.00 · Paid', 'Official receipt pending', 'Release pending receipt']) {
        assert.ok(confirmed?.text.includes(value), 'Missing confirmation state: ' + value);
    }
    await screenshot(receiver, 'treasury-handoff-payment-confirmed.png');

    await pages.customer.reload();
    const permit = await settleBaseline({ ...pages, verifier: receiver }, {
        ...scenario, referencePrefix: 'DEMOLITION',
        receiptRecorded: async ({ receipt }) => {
            const route = '/admin/permit-treasury/' + payment;
            assert.ok((await submitWrite(receiver, route + '/collection')).ok());
            assert.ok((await submitWrite(receiver, route + '/receipt', {
                receipt_number: receipt, receipt_date: fixture.today, receipt_group: 'general',
            })).ok());
            await receiver.goto(report);
            const receipted = (await reconciliationRows(receiver))[scenario.id];
            assert.ok(receipted?.text.includes(receipt + ' · ₱925.00'));
            assert.ok(receipted.text.includes('Awaiting authorization'));
            await screenshot(receiver, 'treasury-handoff-receipt-recorded.png');
        },
    }, payment);
    const receipt = 'TEST-DEMOLITION-OR-' + scenario.id;
    await receiver.goto(report);
    const after = await reconciliationRows(receiver);
    assert.deepEqual(completedRows(after, completed), before);
    assert.ok(after[scenario.id].text.includes('Permit released'));
    await screenshot(receiver, 'treasury-handoff-permit-released.png');
    await verifyReconciliation(pages.observer ?? receiver, pages.otherCustomer, [
        ...completed, {
            id: scenario.id, service: 'Demolition Permit', revision: scenario.revision, amount: '925.00', permit, receipt,
        },
    ], 'treasury-handoff-final-check.png');
    return {
        application: scenario.id, payment: Number(payment), permit, receipt,
        receiver: restrictedTreasury ? 'treasury-handoff@recording.test' : 'verifier@recording.test', unchanged: before,
    };
}

async function commissionHandoffRoles(page) {
    const municipality = 'riverglen-development';
    const assignments = base + '/admin/permit-workflow/assignments?municipality=' + municipality;
    await page.goto(base + '/admin/permit-workflow/starters');
    await field(page, 'municipality').fill(municipality);
    await button(page, 'Preview starter import').click();
    await page.getByText('Create · ' + municipality + ' · Treasury collection and receipts', { exact: false }).waitFor();
    await screenshot(page, 'role-commissioning-starter-preview.png');
    await button(page, 'Confirm starter import').click();
    await page.getByText('Starter records imported. Existing offices and roles were preserved.', { exact: true }).waitFor();
    const staffCard = label => page.locator('section').filter({ has: page.getByRole('heading', { name: label + ' · Active', exact: true }) });
    for (const entry of Object.values(fixture.commissionedRoles)) {
        await page.goto(assignments);
        const card = staffCard(entry.label);
        await card.getByText('Current role: Recording only', { exact: true }).waitFor();
        const roleSelect = field(card, 'role_id');
        const roleOption = roleSelect.getByRole('option', { name: entry.name, exact: true });
        if (entry.edit) {
            const id = await roleOption.getAttribute('value');
            const edit = base + '/admin/settings/roles/edit/' + id;
            await page.goto(edit);
            const form = new URLSearchParams({ _method: 'PUT', name: entry.name,
                description: 'Municipal permit workflow starter role', permission_type: 'custom' });
            for (const permission of entry.permissions) form.append('permissions[]', permission);
            const cookie = (await page.context().cookies(base)).find(({ name }) => name === 'XSRF-TOKEN');
            assert.ok(cookie);
            const save = await page.request.post(edit, {
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-XSRF-TOKEN': decodeURIComponent(cookie.value) },
                data: form.toString(), maxRedirects: 0,
            });
            assert.equal(save.status(), 302);
            await page.goto(assignments);
        }
        await roleSelect.selectOption({ label: entry.name });
        await button(card, 'Save role').click();
        await card.getByText('Current role: ' + entry.name, { exact: true }).waitFor();
    }
    const engineering = staffCard(fixture.commissionedRoles.engineering.label);
    const office = engineering.locator('form').filter({ hasText: 'Engineering · Unassigned' });
    await button(office, 'Assign membership').click();
    await engineering.getByText('Engineering · Assigned', { exact: false }).waitFor();
    await screenshot(page, 'role-commissioning-engineering-membership.png');
}

async function restrictedHandoffPages(browser, pages) {
    const staff = await Promise.all(['assessment', 'assessment-verifier', 'assessment-approver', 'engineering', 'treasury', 'release']
        .map(role => login(browser, 'admin', role + '-handoff@recording.test')));
    const [admin, verifier, assessmentApprover, engineer, handoffTreasury, releaseOfficer] = staff;
    return { ...pages, admin, verifier, assessmentApprover, engineer, handoffTreasury, releaseOfficer, observer: pages.admin };
}

async function selectRenewalFee(admin, minor) {
    await admin.goto(base + '/admin/permit-workflow/renewal-fees');
    await field(admin, 'workflow').selectOption(String(fixture.staffDefinition));
    await field(admin, 'rules').fill([
        'skus:',
        '  MAYOR-MANUFACTURER-1:',
        '    schedule:',
        '      code: RIVERGLEN-SHARED-STORE-DEVELOPMENT',
        '      rounding: half_up',
        '      bands:',
        '        - { min_minor: 0, max_minor: null, base_minor: ' + (treasuryExceptions ? minor - 2500 : minor) + ' }',
        ...(treasuryExceptions ? [
            '    other_fees:',
            '      processing: { label: Renewal processing fee, amount_minor: 2500 }',
        ] : []),
    ].join('\n'));
    await field(admin, 'samples').fill('MAYOR-MANUFACTURER-1: 100000.00');
    await button(admin, 'Preview renewal assessment').click();
    await admin.getByText('Preview total ₱' + (minor / 100).toFixed(2), { exact: true }).waitFor();
    await screenshot(admin, 'shared-store-renewal-preview-' + minor + '.png');
    await button(admin, 'Publish reviewed renewal rules').click();
    const message = await admin.getByText(/Published renewal revision #\d+ for new submissions/).innerText();
    return Number(message.match(/#(\d+)/)[1]);
}

async function renewReleasedBusiness(pages, originalId, priorPermit) {
    const { admin, customer, otherCustomer } = pages;
    const revision = await selectRenewalFee(admin, 52500);
    const source = '/business-permits/' + originalId + '/edit';
    await customer.goto(base + source);
    await customer.getByText(new RegExp('Permit ' + priorPermit + ' was recorded as released')).waitFor();
    await button(customer, 'Renew this permit').click();
    await customer.waitForURL(url => url.pathname !== source && url.pathname.endsWith('/edit'));
    const application = Number(new URL(customer.url()).pathname.split('/').at(-2));
    assert.notEqual(application, originalId);
    for (const [name, value] of Object.entries({
        business_name: 'Riverglen Test Manufacturer', owner_name: 'Test applicant',
        business_address: 'Riverglen Civic Annex', nature_of_business: 'Food manufacturing',
        contact_number: '09000000000',
    })) assert.equal(await field(customer, name).inputValue(), value, name);
    await customer.getByText(/Micro industry/).first().waitFor();
    await field(customer, 'renewal_receipts_year').fill(String(Number(fixture.today.slice(0, 4)) - 1));
    await field(customer, 'renewal_receipts').fill('100000.00');
    await screenshot(customer, 'shared-store-renewal-carried-forward.png');
    await button(customer, /Save draft/).click();
    await customer.getByText(/Your draft has been saved/).waitFor();
    await button(customer, /Review and sign/).click();
    await customer.getByText(priorPermit, { exact: true }).waitFor();
    await customer.getByText('₱100,000.00', { exact: true }).waitFor();
    await field(customer, 'undertaking').check();
    const canvas = customer.locator('#permit-signature');
    await canvas.scrollIntoViewIfNeeded();
    const box = await canvas.boundingBox();
    await customer.mouse.move(box.x + 30, box.y + 35);
    await customer.mouse.down();
    await customer.mouse.move(box.x + 75, box.y + 65, { steps: 6 });
    await customer.mouse.move(box.x + 130, box.y + 30, { steps: 8 });
    await customer.mouse.up();
    await screenshot(customer, 'shared-store-renewal-signed.png');
    await button(customer, /Sign and submit/).click();
    await customer.getByText(/submitted for review/i).waitFor();

    const replacement = await selectRenewalFee(admin, 57500);
    assert.notEqual(replacement, revision);
    const validUntil = new Date(fixture.today + 'T00:00:00Z');
    validUntil.setUTCFullYear(validUntil.getUTCFullYear() + 1);
    const validFrom = new Date(fixture.today + 'T00:00:00Z');
    validFrom.setUTCDate(validFrom.getUTCDate() + 1);
    await fulfillBaseline(pages, {
        id: application, project: 'Riverglen Test Manufacturer', code: 'renewal', fee: '525.00',
        sku: 'DEV-RENEWAL-BUSINESS-TAX', line: /Business tax/i, priorPermit, splitReceipts: treasuryExceptions, preparer: admin,
        dates: { valid_from: validFrom.toISOString().slice(0, 10), valid_until: validUntil.toISOString().slice(0, 10) },
    });
    await customer.goto(base + '/business-permits');
    const originalRow = customer.locator('a[href$="' + source + '"]');
    await originalRow.getByText('Permit released', { exact: true }).waitFor();
    const renewalRow = customer.locator('a[href$="/business-permits/' + application + '/edit"]');
    await renewalRow.getByText('Renewal · Permit released', { exact: true }).waitFor();
    await screenshot(customer, 'shared-store-original-and-renewal.png');
    await customer.goto(base + '/business-permits/inbox');
    const messages = customer.getByRole('article').filter({ hasText: 'Riverglen Test Manufacturer' });
    for (const title of ['Assessment ready', 'Official receipt available', 'Business permit released']) {
        assert.equal(await messages.getByRole('heading', { name: title, exact: true }).count(), 2);
    }
    await screenshot(customer, 'shared-store-renewal-inbox.png');
    await otherCustomer.goto(base + '/business-permits/inbox');
    assert.equal(await otherCustomer.getByRole('article').count(), 0);
    return { application, revision, replacement };
}

(async () => {
    const browser = await chromium.launch();
    try {
        let admin = await login(browser, 'admin', 'preparer@recording.test');
        if (fixture.guardedWorkflow) await verifyGuardedFlowchart(admin);
        let templateId = null;
        let commissioning = admin;
        if (riverglen || excavation || demolition) {
            await saveRiverglenTemplateDraft(admin);
            await admin.context().close();
            commissioning = await login(browser, 'admin', 'verifier@recording.test');
            templateId = await handoffRiverglenTemplate(commissioning);
        }
        const businessRevision = fourServices ? await commissionNewBusiness(commissioning) : null;
        let hiddenRevision;
        if (demolition) {
            hiddenRevision = await publishBuilding(commissioning, fixture.amountMinor, amount, templateId, false);
            const visitor = await browser.newPage();
            await visitor.route('**/*', (route) =>
                new URL(route.request().url()).origin === base ? route.continue() : route.abort()
            );
            await visitor.goto(base + '/');
            await visitor.getByRole('link', { name: /^Building Permit/ }).waitFor();
            await visitor.getByRole('link', { name: /^Excavation Permit/ }).waitFor();
            assert.equal(await visitor.getByRole('link', { name: /^Demolition Permit/ }).count(), 0);
            assert.equal(await visitor.getByRole('link', { name: /^New Business Permit/ }).count(), fourServices ? 1 : 0);
            await screenshot(visitor, '01a-demolition-hidden-on-storefront.png');
            await visitor.close();
        }
        const pinnedRevision = await publishBuilding(commissioning, fixture.amountMinor, amount, templateId);
        if (demolition) assert.equal(pinnedRevision, hiddenRevision);
        await screenshot(commissioning, '01-building-commissioned.png');
        if (riverglen || excavation || demolition) {
            await commissioning.context().close();
            admin = await login(browser, 'admin', 'preparer@recording.test');
        }
        const customer = await browser.newPage();
        customer.setDefaultTimeout(15000);
        await customer.route('**/*', (route) =>
            new URL(route.request().url()).origin === base ? route.continue() : route.abort()
        );
        await customer.goto(base + '/');
        const storefrontLink = customer.getByRole('link', {
            name: new RegExp('^' + (fixture.storefrontLabel || service)),
        });
        if (demolition) {
            await storefrontLink.waitFor();
            await screenshot(customer, '01b-demolition-visible-on-storefront.png');
        }
        await storefrontLink.click();
        await customer.waitForURL('**/customer/login');
        await customer.locator('[name=email]').fill('building@recording.test');
        await customer.locator('[name=password]').fill('RecordingOnly2026!');
        await button(customer, /Sign In/i)
            .first()
            .click();
        await customer.waitForURL('**' + servicePath);
        let business;
        if (fourServices) {
            await verifyServiceCards(customer, true, 'all-visible');
            business = { revision: businessRevision, application: await submitNewBusiness(customer) };
            await customer.goto(base + servicePath);
        }
        const inputs = {
            'Project name': demolition
                ? 'Riverglen Old Annex Demolition'
                : excavation
                  ? 'Riverglen Road Trench'
                  : riverglen
                    ? 'Riverglen Civic Annex'
                    : 'Building smoke project',
            'Applicant or authorized representative': 'Test applicant',
            'Project site address': 'Test site',
            'Proposed work': demolition
                ? 'Remove the former annex and clear debris'
                : excavation
                  ? 'Drainage trench and road restoration'
                  : 'One-storey extension',
            'Contact number': '09000000000',
        };
        for (const [label, value] of Object.entries(inputs))
            await customer.getByLabel(label, { exact: true }).fill(value);
        await customer.locator('form[action$="' + servicePath + '"]').evaluate((form) => (form.noValidate = true));
        await customer
            .getByLabel(primaryDocument[0], { exact: true })
            .setInputFiles(path.join(evidence, primaryDocument[1]));
        await customer.getByRole('checkbox').check();
        await button(customer, 'Submit ' + service + ' application').click();
        await customer
            .getByRole('alert')
            .getByText(
                demolition
                    ? /debris management plan field is required/i
                    : excavation
                      ? /site restoration plan field is required/i
                      : riverglen
                        ? /construction scope field is required/i
                        : /proof of site authority field is required/i
            )
            .waitFor();
        for (const [label, value] of Object.entries(inputs))
            await customer.getByLabel(label, { exact: true }).fill(value);
        await customer
            .getByLabel(primaryDocument[0], { exact: true })
            .setInputFiles(path.join(evidence, primaryDocument[1]));
        await customer
            .getByLabel(secondaryDocument[0], { exact: true })
            .setInputFiles(path.join(evidence, secondaryDocument[1]));
        await customer.getByRole('checkbox').check();
        await button(customer, 'Submit ' + service + ' application').click();
        await customer
            .getByText('Your ' + service + ' application was submitted for review.', { exact: true })
            .waitFor();
        const id = new URL(customer.url()).pathname.split('/').at(-2);
        assert.match(id, /^\d+$/);
        const edit = customer.url();
        const paymentLink = customer.getByRole('link', { name: /Review assessment and payment/ });
        assert.equal(await paymentLink.count(), 0);
        let newApplication;
        if (fourServices) {
            const hiddenReplacement = await publishBuilding(admin, fixture.replacementMinor, replacementAmount, templateId, false);
            await verifyServiceCards(customer, false, 'demolition-hidden');
            assert.equal((await customer.request.get(base + servicePath)).status(), 404);
            assert.equal(await publishBuilding(admin, fixture.replacementMinor, replacementAmount, templateId), hiddenReplacement);
        }
        const replacementRevision = await publishBuilding(admin, fixture.replacementMinor, replacementAmount, fourServices ? templateId : null);
        assert.notEqual(replacementRevision, pinnedRevision);
        if (fourServices) {
            await verifyServiceCards(customer, true, 'demolition-restored');
            await customer.goto(base + servicePath);
            for (const [label, value] of Object.entries(inputs)) {
                await customer.getByLabel(label, { exact: true }).fill(label === 'Project name' ? 'Riverglen replacement fee application' : value);
            }
            for (const [label, filename] of [primaryDocument, secondaryDocument]) {
                await customer.getByLabel(label, { exact: true }).setInputFiles(path.join(evidence, filename));
            }
            await customer.getByRole('checkbox').check();
            await button(customer, 'Submit ' + service + ' application').click();
            await customer.getByText('Your ' + service + ' application was submitted for review.', { exact: true }).waitFor();
            newApplication = Number(new URL(customer.url()).pathname.split('/').at(-2));
            await customer.goto(edit);
        }
        await admin.goto(base + '/admin/business-permits/' + id);
        await button(admin, 'Start review').click();
        await button(admin, 'Complete review').click();
        const engineer = await login(browser, 'admin', 'approver@recording.test');
        await engineer.goto(base + '/admin/business-permits/' + id + '/offices');
        await engineer.getByText(new RegExp('Review the submitted ' + primaryDocument[0].toLowerCase())).waitFor();
        const document = await engineer
            .getByRole('link', { name: primaryDocument[0] + ' (PDF)', exact: true })
            .getAttribute('href');
        const download = await engineer.request.get(document);
        assert.equal(download.status(), 200);
        assert.deepEqual(await download.body(), fs.readFileSync(path.join(evidence, primaryDocument[1])));
        if (excavation || demolition) {
            const other = await engineer
                .getByRole('link', { name: secondaryDocument[0] + ' (PDF)', exact: true })
                .getAttribute('href');
            const uploaded = await engineer.request.get(other);
            assert.equal(uploaded.status(), 200);
            assert.deepEqual(await uploaded.body(), fs.readFileSync(path.join(evidence, secondaryDocument[1])));
            assert.equal(await engineer.getByRole('link', { name: 'Site plan (PDF)', exact: true }).count(), 0);
            await engineer.goto(base + '/admin/permit-workflow/guide');
            const prior = engineer.getByRole('region', { name: 'Building Permit commissioning' });
            await prior.getByText(new RegExp('Selected revision #' + fixture.buildingRevision + '.*₱425')).waitFor();
            assert.equal(
                await prior.getByLabel('Published Building Permit template').inputValue(),
                String(fixture.buildingTemplate)
            );
            if (demolition) {
                const existingExcavation = engineer.getByRole('region', { name: 'Excavation Permit commissioning' });
                await existingExcavation
                    .getByText(new RegExp('Selected revision #' + fixture.excavationRevision + '.*₱650'))
                    .waitFor();
                assert.equal(
                    await existingExcavation.getByLabel('Published Excavation Permit template').inputValue(),
                    String(fixture.excavationTemplate)
                );
            }
            const excavationGuide = engineer.getByRole('region', { name: service + ' commissioning' });
            await excavationGuide
                .getByText(
                    'Selected revision #' +
                        replacementRevision +
                        ' · Workflow #' +
                        fixture.definition +
                        ' · ₱' +
                        replacementAmount,
                    { exact: true }
                )
                .waitFor();
            await screenshot(engineer, '01a-building-revision-unchanged.png');
            await engineer.goto(base + '/admin/business-permits/' + id + '/offices');
        }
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
        if (demolition) {
            const entries = otherCustomer.getByRole('region', { name: 'Business permit services' });
            for (const label of ['Building Permit', 'Excavation Permit', fixture.storefrontLabel]) {
                await entries.getByRole('link', { name: new RegExp('^' + label) }).waitFor();
            }
            assert.equal(await entries.getByRole('link', { name: /^New Business Permit/ }).count(), fourServices ? 1 : 0);
        }
        if (riverglen) {
            const commissionedDocument = engineer.getByRole('link', {
                name: secondaryDocument[0] + ' (PDF)',
                exact: true,
            });
            const submitted = await engineer.request.get(await commissionedDocument.getAttribute('href'));
            assert.equal(submitted.status(), 200);
            assert.deepEqual(await submitted.body(), fs.readFileSync(path.join(evidence, secondaryDocument[1])));
            assert.equal(await engineer.getByRole('link', { name: /Proof of authority to build/ }).count(), 0);
            await otherCustomer.goto(base + '/services/building-permit');
            assert.equal(await otherCustomer.getByLabel(secondaryDocument[0], { exact: true }).count(), 0);
            for (const [label, value] of Object.entries(inputs)) {
                await otherCustomer
                    .getByLabel(label, { exact: true })
                    .fill(label === 'Project name' ? 'Riverglen next application' : value);
            }
            await otherCustomer
                .getByLabel('Site plan', { exact: true })
                .setInputFiles(path.join(evidence, 'site_plan.pdf'));
            await otherCustomer
                .getByLabel('Proof of authority to build on the site', { exact: true })
                .setInputFiles(path.join(evidence, 'proof_of_site_authority.pdf'));
            await otherCustomer.getByRole('checkbox').check();
            await button(otherCustomer, 'Submit ' + service + ' application').click();
            await otherCustomer
                .getByText('Your ' + service + ' application was submitted for review.', { exact: true })
                .waitFor();
            newApplication = Number(new URL(otherCustomer.url()).pathname.split('/').at(-2));
            assert.ok(newApplication > Number(id));
        }
        if (excavationHandoff) {
            await otherCustomer.goto(base + servicePath);
            assert.equal(await otherCustomer.getByLabel('Site plan', { exact: true }).count(), 0);
            for (const [label, value] of Object.entries(inputs)) {
                await otherCustomer
                    .getByLabel(label, { exact: true })
                    .fill(label === 'Project name' ? 'Riverglen next excavation application' : value);
            }
            for (const [label, filename] of [primaryDocument, secondaryDocument]) {
                await otherCustomer.getByLabel(label, { exact: true }).setInputFiles(path.join(evidence, filename));
            }
            await otherCustomer.getByRole('checkbox').check();
            await button(otherCustomer, 'Submit ' + service + ' application').click();
            await otherCustomer
                .getByText('Your ' + service + ' application was submitted for review.', { exact: true })
                .waitFor();
            newApplication = Number(new URL(otherCustomer.url()).pathname.split('/').at(-2));
            assert.ok(newApplication > Number(id));
            await screenshot(otherCustomer, '01b-new-excavation-application.png');
        }
        if (demolitionCorrection) {
            const unauthorized = await submitWrite(unassigned, new URL(officeUrl).pathname, {
                action: 'correct-document',
                kind: 'debris_management_plan',
                reason: 'The unassigned officer must not be able to return the plan.',
            });
            assert.equal(unauthorized.status(), 403);
        }
        let correction =
            corrections || (fixture.guardedWorkflow && treasuryCase)
                ? await replaceProjectDocument(
                      admin,
                      engineer,
                      customer,
                      otherCustomer,
                      id,
                      officeUrl,
                      paymentLink,
                      inputs['Project name']
                  )
                : undefined;

        await field(engineer, 'amount').fill('0.00');
        const reviewReference = demolitionCorrection || demolitionTreasury
            ? 'Revised debris management plan accepted'
            : excavationCorrection
              ? 'Revised restoration plan accepted'
              : 'Site plan and authority reviewed';
        await field(engineer, 'reference').fill('TEST-ENG-REVIEW: ' + reviewReference);
        await button(engineer, 'Record office outcome').click();
        await engineer.getByText(/Office outcome.*TEST-ENG-REVIEW/).waitFor();
        if (demolitionCorrection || excavationCorrection) {
            await engineer
                .getByText(
                    new RegExp('Engineering replacement review recorded.*' + reviewReference + '.*Recorder Approver')
                )
                .waitFor();
            await screenshot(engineer, '02c-project-replacement-reviewed.png');
        }
        let approved = await approveBuildingAssessment(
            admin,
            unassigned,
            engineer,
            customer,
            inputs['Project name'],
            paymentLink
        );
        let oldAssessment;
        let oldPayment;
        let oldCheckout;
        const issued = issuedOutcome
            ? await reconcileIssuedProject(
                  customer,
                  engineer,
                  unassigned,
                  edit,
                  officeUrl,
                  paymentLink,
                  inputs['Project name']
              )
            : null;
        if (issuedOutcome === 'pending') {
            fs.writeFileSync(
                path.join(evidence, 'Building rehearsal result.json'),
                JSON.stringify(
                    {
                        application: Number(id),
                        pinnedRevision,
                        replacementRevision,
                        assessment: approved.assessment,
                        payment: issued.payment,
                        issuedOutcome,
                        issuedPayment: issued.payment,
                    },
                    null,
                    2
                )
            );
            return;
        }
        if (approvedCorrections) {
            await customer.goto(edit);
            await paymentLink.click();
            oldCheckout = customer.url();
            oldPayment = Number(new URL(oldCheckout).pathname.split('/').at(-1));
            oldAssessment = approved.assessment;
            if (!issued) {
                await button(customer, /Generate QR Ph/).waitFor();
                await screenshot(customer, '03a-approved-checkout-before-correction.png');
            }
            await customer.goto(edit);
            await engineer.goto(officeUrl);
            correction = await replaceProjectDocument(
                admin,
                engineer,
                customer,
                otherCustomer,
                id,
                officeUrl,
                paymentLink,
                inputs['Project name']
            );
            assert.equal((await customer.request.get(oldCheckout)).status(), 410);
            await rejectWrite(
                customer,
                new URL(oldCheckout).pathname + '/initiate',
                /replaced after a correction/i,
                410
            );
            await rejectWrite(engineer, approved.paymentEndpoint, /approved assessment|approved/i);
            await field(engineer, 'amount').fill('0.00');
            await field(engineer, 'reference').fill(
                demolition
                    ? 'TEST-ENG-REREVIEW: Revised debris management plan accepted'
                    : excavation
                      ? 'TEST-ENG-REREVIEW: Revised restoration plan accepted'
                      : 'TEST-ENG-REREVIEW: Revised site plan accepted'
            );
            await button(engineer, 'Record Engineering re-review').click();
            await engineer
                .getByText(
                    demolitionApprovedCorrection
                        ? /Engineering re-review recorded.*Revised debris management plan accepted.*Recorder Approver/
                        : /Engineering re-review recorded.*TEST-ENG-REREVIEW/
                )
                .waitFor();
            await screenshot(engineer, '03b-building-engineering-rereview.png');
            approved = await approveBuildingAssessment(
                admin,
                unassigned,
                engineer,
                customer,
                inputs['Project name'],
                paymentLink
            );
            assert.notEqual(approved.assessment, oldAssessment);
        }
        const assessment = approved.assessment;
        await customer.goto(edit);
        await paymentLink.click();
        await customer.getByText('Development simulation. No money will be collected.', { exact: true }).waitFor();
        assert.equal(await customer.locator('.civic-fee-card__amount').innerText(), '₱' + amount);
        const payment = new URL(customer.url()).pathname.split('/').at(-1);
        if (oldCheckout) {
            assert.notEqual(Number(payment), oldPayment);
            assert.equal((await customer.request.get(oldCheckout)).status(), 410);
        }
        if (issuedOutcome !== 'confirmed') {
            await button(customer, /Generate QR Ph/).click();
            await customer.getByRole('img', { name: 'QR Ph payment instructions' }).waitFor();
            if (approvedCorrections) {
                await engineer.goto(officeUrl);
                assert.equal(
                    await button(engineer, 'Return approved ' + service + ' for document correction').count(),
                    0
                );
                await rejectWrite(
                    engineer,
                    new URL(officeUrl).pathname,
                    /Treasury must reconcile any issued QR Ph/i,
                    422,
                    {
                        action: 'correct-approved-document',
                        kind: demolition
                            ? 'debris_management_plan'
                            : excavation
                              ? 'site_restoration_plan'
                              : 'site_plan',
                        reason: 'Late return attempt for the rehearsal.',
                    }
                );
            }
            await screenshot(customer, '04-simulated-qr.png');
            await button(customer, /Check payment status/).click();
        }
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
            .getByText(new RegExp('₱' + amount.replace('.', '\\.')))
            .first()
            .waitFor();
        await engineer
            .getByText('SKU - SERVICE-' + service.toUpperCase().replace(' ', '-'), {
                exact: true,
            })
            .waitFor();
        await screenshot(engineer, '05-paid-bagisto-invoice.png');

        const receipt = 'TEST-' + service.split(' ')[0].toUpperCase() + '-OR-' + id;
        await unassigned.goto(base + '/admin/permit-treasury/' + payment);
        await button(unassigned, 'Record collection').click();
        await field(unassigned, 'receipt_number').fill(receipt);
        await field(unassigned, 'receipt_date').fill(fixture.today);
        await button(unassigned, 'Record receipt details').click();
        await unassigned.getByText('Receipt ' + receipt + ' · ' + fixture.today).waitFor();
        await customer.goto(edit);
        const treasuryPdf = await capturePdf(customer, 'Download official receipt', 'Official receipt.pdf');
        assert.ok(treasuryPdf.text.includes(receipt) && treasuryPdf.text.includes('PHP ' + amount));
        assert.equal(await customer.getByRole('link', { name: 'Download permit PDF' }).count(), 0);
        await engineer.goto(officeUrl);
        await field(engineer, 'note').fill('TEST-ENG-CERT: Building review complete.');
        await button(engineer, 'Certify office work').click();
        await engineer.getByText(/Certified.*TEST-ENG-CERT/).waitFor();

        const treasury = treasuryCase
            ? await reconcileProjectTreasury(unassigned, engineer, customer, edit, id, payment)
            : null;
        if (treasury) {
            const original = await capturePdf(
                customer,
                'Download official receipt',
                'Original official receipt after correction.pdf'
            );
            assert.equal(original.text, treasuryPdf.text);
        }

        await engineer.goto(base + '/admin/permit-release/' + id);
        await field(engineer, 'authorization_reference').fill('TEST-BUILDING-AUTH');
        await field(engineer, 'requirements_confirmed').check();
        await button(engineer, 'Record authorization').click();
        const permitNumber = 'TEST-' + service.split(' ')[0].toUpperCase() + '-' + id;
        for (const [name, value] of Object.entries({
            permit_number: permitNumber,
            municipality: riverglen || excavation || demolition ? 'Riverglen Development' : 'Development Rehearsal',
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
        const issuedPdf = await capturePdf(customer, 'Download permit PDF', service + '.pdf');
        for (const text of [
            service,
            riverglen || excavation || demolition ? fixture.templateMarker : 'Development specimen',
            inputs['Project name'],
            receipt,
            permitNumber,
        ]) {
            assert.ok(issuedPdf.text.includes(text), 'Released PDF is missing ' + text);
        }
        if (treasury) {
            for (const text of [treasury.reference, 'PHP ' + treasury.correctedFee]) {
                assert.ok(issuedPdf.text.includes(text), 'Corrected issued PDF is missing ' + text);
            }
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
        let renewal;
        let handoff;
        if (fulfillAll) {
            await expectInbox(customer, inputs['Project name'], 'Assessment ready');
            await expectInbox(customer, inputs['Project name'], 'Official receipt available');
            await expectInbox(customer, inputs['Project name'], 'Business permit released');
            const cases = [
                { id: business.application, project: 'Riverglen Test Manufacturer', code: 'business', fee: '425.00', sku: 'MAYOR-MANUFACTURER-1', line: /Mayor.s Permit fee/ },
                { id: fixture.buildingApplication, project: 'Building Permit baseline', code: 'building', fee: '425.00', sku: 'SERVICE-BUILDING-PERMIT', line: 'Building Permit fee', engineering: true },
                { id: fixture.excavationApplication, project: 'Excavation Permit baseline', code: 'excavation', fee: '650.00', sku: 'SERVICE-EXCAVATION-PERMIT', line: 'Excavation Permit fee', engineering: true },
            ];
            const pages = { admin, verifier: unassigned, engineer, customer, otherCustomer };
            let priorPermit;
            for (const scenario of cases) {
                const permit = await fulfillBaseline(pages, scenario);
                if (scenario.code === 'business') priorPermit = permit;
            }
            await customer.goto(base + '/business-permits');
            for (const project of [inputs['Project name'], ...cases.map(({ project }) => project)]) {
                await customer.getByRole('link', { name: new RegExp(project + '.*Permit released') }).waitFor();
            }
            await screenshot(customer, 'four-services-released-applications.png');
            await customer.goto(base + '/business-permits/inbox');
            for (const project of [inputs['Project name'], ...cases.map(({ project }) => project)]) {
                const messages = customer.getByRole('article').filter({ hasText: project });
                for (const title of ['Assessment ready', 'Official receipt available', 'Business permit released']) {
                    await messages.getByRole('heading', { name: title, exact: true }).waitFor();
                }
            }
            await screenshot(customer, 'four-services-inbox.png');
            await otherCustomer.goto(base + '/business-permits/inbox');
            assert.equal(await otherCustomer.getByRole('article').count(), 0);
            if (renewBusiness) {
                renewal = await renewReleasedBusiness(pages, business.application, priorPermit);
                const pendingDemolition = {
                    id: newApplication, project: 'Riverglen replacement fee application', code: 'pending-demolition',
                    fee: '925.00', sku: 'SERVICE-DEMOLITION-PERMIT', line: 'Demolition Permit fee', engineering: true,
                    pending: true, revision: replacementRevision,
                };
                if (fixture.commissionedRoles) await commissionHandoffRoles(admin);
                const handoffPages = restrictedTreasury ? await restrictedHandoffPages(browser, pages) : pages;
                const pendingPayment = await fulfillBaseline(handoffPages, pendingDemolition);
                const completed = [
                    { id: business.application, service: 'New Business Permit', revision: business.revision, amount: '425.00', code: 'BUSINESS' },
                    { id: fixture.buildingApplication, service: 'Building Permit', revision: fixture.buildingRevision, amount: '425.00', code: 'BUILDING' },
                    { id: fixture.excavationApplication, service: 'Excavation Permit', revision: fixture.excavationRevision, amount: '650.00', code: 'EXCAVATION' },
                    { id: Number(id), service: 'Demolition Permit', revision: pinnedRevision, amount, code: 'DEMOLITION' },
                    { id: renewal.application, service: 'Business Permit Renewal', revision: renewal.revision, amount: '525.00', code: 'RENEWAL' },
                ].map(entry => ({
                    ...entry, permit: 'TEST-' + entry.code + '-' + entry.id, receipt: 'TEST-' + entry.code + '-OR-' + entry.id,
                    ...(treasuryExceptions && entry.code === 'RENEWAL' ? {
                        receipts: [['TEST-RENEWAL-OR-' + entry.id, '500.00'], ['TEST-RENEWAL-OR-' + entry.id + '-PROCESSING', '25.00']],
                    } : {}),
                }));
                await verifyReconciliation(unassigned, otherCustomer, [
                    ...completed,
                    { id: newApplication, service: 'Demolition Permit', revision: replacementRevision, amount: '925.00', pending: true },
                ]);
                if (treasuryHandoff) {
                    const treasuryPages = { ...handoffPages, verifier: handoffPages.handoffTreasury ?? handoffPages.verifier };
                    handoff = await finishTreasuryHandoff(treasuryPages, pendingDemolition, pendingPayment, completed);
                }
            }
        }
        fs.writeFileSync(
            path.join(evidence, 'Building rehearsal result.json'),
            JSON.stringify(
                {
                    application: Number(id),
                    pinnedRevision,
                    replacementRevision,
                    assessment: Number(assessment),
                    payment: Number(payment),
                    amountMinor: fixture.amountMinor,
                    newApplication,
                    business,
                    renewal,
                    handoff,
                    templateId,
                    correction,
                    oldAssessment,
                    oldPayment,
                    issuedOutcome,
                    issuedPayment: issued?.payment,
                    permitNumber,
                    receipt,
                    treasury,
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
