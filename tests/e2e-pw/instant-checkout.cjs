const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const crypto = require('node:crypto');
const publishWorkflow = require('./workflow-publication.cjs');

const base = process.env.PERMIT_RECORDING_URL || 'http://127.0.0.1:8765';
const password = 'RecordingOnly2026!';
const profile = process.env.PERMIT_RECORDING_PROFILE;
const recordingDir = ['development', 'commissioned'].includes(profile) ? process.env.PERMIT_RECORDING_DIR : undefined;

async function customer(browser, email, start) {
    const video = start && recordingDir ? { viewport: { width: 1280, height: 800 }, recordVideo: { dir: recordingDir } } : {};
    const context = await browser.newContext({ acceptDownloads: true, ...video });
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

async function download(page, name, outputName) {
    const link = page.getByRole('link', { name, exact: true });
    const href = await link.getAttribute('href');
    const [file] = await Promise.all([page.waitForEvent('download'), link.click()]);
    const data = await fs.readFile(await file.path());
    if (recordingDir && outputName) await file.saveAs(recordingDir + '/' + outputName);
    assert.equal(data.subarray(0, 5).toString(), '%PDF-');
    assert.match(file.suggestedFilename(), /\.pdf$/);
    return { href, hash: crypto.createHash('sha256').update(data).digest('hex') };
}

async function staff(browser, role) {
    const context = await browser.newContext();
    await context.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const tab = await context.newPage();
    await tab.goto(base + '/admin/login');
    await tab.locator('[name="email"]').fill(role + '@recording.test');
    await tab.locator('[name="password"]').fill(password);
    await tab.getByRole('button', { name: /Sign In/ }).first().click();
    await tab.waitForURL(url => !url.pathname.endsWith('/login'));
    return tab;
}

const click = (tab, name) => tab.getByRole('button', { name }).first().click();

async function activatePilot(admin, revision, definition, checkBlocked = false) {
    await admin.goto(base + '/admin/permit-workflow');
    await admin.getByLabel('Published rule revision').selectOption(String(revision));
    if (checkBlocked) {
        await click(admin, /Check pilot readiness/);
        await admin.getByText('Select a published office workflow for this municipality.', { exact: true }).waitFor();
        assert.equal(await admin.getByRole('button', { name: 'Activate pilot' }).count(), 0);
    }
    if (definition) await admin.getByLabel('Pilot office workflow').selectOption(String(definition));
    await click(admin, /Check pilot readiness/);
    await admin.getByLabel('Municipal sign-off reference').fill('SIMULATED-SIGNOFF');
    await admin.locator('[name="pilot_confirmed"]').check();
    await click(admin, /^Activate pilot$/);
    await admin.getByRole('status').getByText(/active for new submissions/).waitFor();
    const activated = admin.getByText(new RegExp('Active rule revision #' + revision + ' ·'));
    await activated.waitFor();
    return Number((await activated.innerText()).match(/Activation #(\d+)/)[1]);
}

function verifyOfficeDefinition(row, office) {
    assert.equal(Number(row.definition_id), office.definition);
    assert.equal(row.published_yaml.replaceAll('\r\n', '\n'), office.yaml);
    assert.equal(row.definition_hash, crypto.createHash('sha256').update(row.published_yaml).digest('hex'));
}

async function publishFeeRules(admin, replacement = false) {
    await admin.goto(base + '/admin/permit-workflow/fees');
    await admin.getByLabel('Municipality key').fill('browser-test');
    await admin.getByLabel('Fee authority reference').fill('TEST ONLY');
    await admin.getByLabel('Category key').fill('manufacturing');
    await admin.getByLabel('Treasury fixed fee (PHP)').fill('5.00');
    await admin.getByLabel('Engineering fee outcome').selectOption('no_charge');
    await admin.locator('select[name="classifications[0][sku]"]').selectOption('MAYOR-MANUFACTURER-1');
    await admin.locator('select[name="classifications[1][sku]"]').selectOption('MAYOR-MANUFACTURER-2');
    await admin.locator('select[name="classifications[1][outcome]"]').selectOption('fixed');
    await admin.locator('input[name="classifications[1][fee]"]').fill('7.50');
    await admin.getByRole('checkbox', { name: /Require an Engineering site visit/ }).nth(1).check();
    if (replacement) {
        await admin.locator('select[name="classifications[0][outcome]"]').selectOption('fixed');
        await admin.locator('input[name="classifications[0][fee]"]').fill('5.00');
    }

    await click(admin, /^Preview fee rules$/);
    const ordinary = admin.locator('section').filter({ has: admin.getByRole('heading', { name: 'MAYOR-MANUFACTURER-1', exact: true }) });
    const exception = admin.locator('section').filter({ has: admin.getByRole('heading', { name: 'MAYOR-MANUFACTURER-2', exact: true }) });
    await ordinary.getByText('Configured fees: ₱5.00', { exact: true }).first().waitFor();
    await ordinary.getByText(/Engineering · No charge/).first().waitFor();
    await exception.getByText('Configured fees: ₱7.50', { exact: true }).waitFor();
    await exception.getByText('Engineering · Site visit', { exact: true }).waitFor();
    if (recordingDir) {
        const filename = replacement ? 'Replacement fee rule review.png' : 'Two-SKU fee rule review.png';
        await admin.screenshot({ path: recordingDir + '/' + filename, fullPage: true });
    }

    await click(admin, /^Publish rule revision$/);
    const published = admin.getByRole('status').getByText(/Published rule revision #/);
    await published.waitFor();
    return Number((await published.innerText()).match(/#(\d+)/)[1]);
}

async function commissioned(browser, owner, outsider, pilot) {
    const state = async () => {
        const response = await owner.context.request.get(base + '/__commissioned_state');
        assert.equal(response.status(), 200);
        return response.json();
    };
    const [ordinary] = await state();
    assert.equal(ordinary.revision_id, pilot.fixture.revision);
    assert.ok(ordinary.pilot_activation_id);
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

    const preparer = pilot.admin;
    const reviewResponse = await preparer.goto(base + '/admin/business-permits/' + id);
    assert.equal(reviewResponse.status(), 200, await preparer.locator('body').innerText());
    assert.ok(await preparer.getByRole('button', { name: /Start review/ }).count(), await preparer.locator('body').innerText());
    await click(preparer, /Start review/);
    await click(preparer, /Complete review/);

    const [, pending] = await state();
    verifyOfficeDefinition(pending, pilot.office);
    assert.equal(pending.completed_at, null);
    assert.equal(pending.fee_sku, 'MAYOR-MANUFACTURER-2');
    assert.equal(pending.revision_id, ordinary.revision_id);
    assert.equal(pending.pilot_activation_id, ordinary.pilot_activation_id);
    pilot.fixture.replacement = await publishFeeRules(preparer, true);
    assert.notEqual(pilot.fixture.replacement, pilot.fixture.revision);
    await activatePilot(preparer, pilot.fixture.replacement, pilot.fixture.officeDefinition);
    const [stillOrdinary, stillPending] = await state();
    for (const pinned of [stillOrdinary, stillPending]) {
        assert.equal(pinned.revision_id, pilot.fixture.revision);
        assert.equal(pinned.pilot_activation_id, ordinary.pilot_activation_id);
    }
    assert.equal(pending.office_name, 'Engineering');
    assert.equal(pending.assignment, 'office');
    assert.equal(pending.ordered_at, null);
    assert.equal(pending.payment_status, null);
    await page.reload();
    assert.equal(await page.getByRole('link', { name: /Review assessment and payment/ }).count(), 0);
    await preparer.goto(base + '/admin/permit-assessments');
    const blockedAssessment = preparer.getByRole('row', { name: /TEST ONLY Altered Premises/ });
    await blockedAssessment.getByText('Waiting for Engineering', { exact: true }).waitFor();
    assert.equal(await blockedAssessment.getByRole('button', { name: 'Start assessment' }).count(), 0);

    const engineer = await staff(browser, 'approver');
    await engineer.goto(base + '/admin/permit-office-inbox');
    await engineer.getByRole('link', { name: /TEST ONLY Altered Premises · Engineering/ }).click();
    await engineer.getByText('Site visit:', { exact: false }).waitFor();
    const correctionReason = 'Site visit confirmed the business qualifies as a micro industry.';
    await engineer.getByLabel('Corrected classification').selectOption('MAYOR-MANUFACTURER-1');
    await engineer.getByLabel('Reason for correction').fill(correctionReason);
    await click(engineer, /Record classification correction/);
    await engineer.getByText(correctionReason, { exact: false }).waitFor();
    const [, corrected] = await state();
    assert.equal(corrected.fee_sku, 'MAYOR-MANUFACTURER-2');
    assert.equal(Number(corrected.premises_altered), 1);
    assert.equal(corrected.corrected_sku, 'MAYOR-MANUFACTURER-1');
    assert.equal(corrected.correction_reason, correctionReason);
    assert.equal(corrected.ordered_at, null);
    assert.equal(corrected.payment_status, null);
    await page.goto(application);
    await page.getByText(/MAYOR-MANUFACTURER-2/).waitFor();
    await page.getByText(/MAYOR-MANUFACTURER-1/).waitFor();
    await page.getByText(correctionReason, { exact: true }).waitFor();
    assert.equal(await page.getByRole('link', { name: /Review assessment and payment/ }).count(), 0);

    await engineer.locator('[name="amount"]').fill('0.00');
    await engineer.locator('[name="reference"]').fill('Simulated site visit completed');
    await click(engineer, /Record office outcome/);
    await engineer.getByText('Office work recorded.').waitFor();
    await preparer.goto(base + '/admin/permit-assessments');
    await click(preparer, /Start assessment/);
    await preparer.getByText('Revised charge classification', { exact: true }).waitFor();
    const revisedClassification = await preparer.locator('p').filter({ hasText: 'Revised charge classification' }).locator('span').innerText();
    await click(preparer, /Submit and lock/);
    await preparer.getByText('Submitted for verification', { exact: false }).first().waitFor();
    const [, submitted] = await state();
    assert.equal(Number(submitted.submitted_total), 5);
    assert.equal(submitted.assessment_status, 'submitted');
    assert.equal(submitted.payment_status, null);
    assert.equal(await preparer.getByRole('button', { name: /Prepare payment request/ }).count(), 0);
    await page.reload();
    assert.equal(await page.getByRole('link', { name: /Review assessment and payment/ }).count(), 0);
    const assessment = preparer.url();
    const verifier = await staff(browser, 'verifier');
    await verifier.goto(assessment);
    await click(verifier, /Verify snapshot/);
    const [, verified] = await state();
    assert.equal(verified.assessment_status, 'verified');
    assert.equal(verified.payment_status, null);
    await engineer.goto(assessment);
    await click(engineer, /Approve assessment/);
    await preparer.goto(assessment);
    await click(preparer, /Prepare payment request/);

    await page.goto(application);
    await page.getByRole('link', { name: /Review assessment and payment/ }).click();
    await page.getByRole('region', { name: 'Review your approved assessment' }).getByText(revisedClassification, { exact: true }).waitFor();
    assert.equal(await page.locator('.civic-fee-card__amount').innerText(), '₱5.00');
    await click(page, /Generate QR Ph/);
    await page.getByRole('img', { name: 'QR Ph payment instructions' }).waitFor();
    await click(page, /Check payment status/);
    await page.getByText('Payment confirmed by the provider', { exact: false }).waitFor();
    const rows = await state();
    assert.equal(rows.length, 2);
    assert.ok(rows[1].ordered_at);
    assert.equal(rows[1].assessment_status, 'approved');
    assert.equal(Number(rows[1].submitted_total), 5);
    console.log('PASS: Engineering corrected the classification, preserved the declaration, and QR Ph used the approved revised amount.');
    assert.equal(rows[1].payment_status, 'provider_confirmed');
    assert.equal(Number(rows[1].provider_collected_minor), 500);
    verifyOfficeDefinition(rows[1], pilot.office);
    const receiptUrl = base + '/business-permits/' + id + '/receipt';
    const permitUrl = base + '/business-permits/' + id + '/document';
    const expectUnavailable = async (customer, url) => {
        const response = await customer.context.request.get(url, { maxRedirects: 0 });
        assert.equal(response.status(), 404);
    };
    await expectUnavailable(owner, receiptUrl);
    await expectUnavailable(owner, permitUrl);

    await preparer.goto(base + '/admin/permit-treasury');
    await preparer.getByRole('row', { name: /TEST ONLY Altered Premises/ }).getByRole('link', { name: 'View' }).click();
    await click(preparer, /Record collection/);
    await preparer.locator('[name="receipt_number"]').fill('TEST-OR-ENGINEERING');
    const today = await preparer.locator('[name="receipt_date"]').getAttribute('max') || new Date().toISOString().slice(0, 10);
    await preparer.locator('[name="receipt_date"]').fill(today);
    await click(preparer, /Record receipt details/);

    await page.goto(application);
    await page.getByText('Waiting for post-payment certification from Engineering.', { exact: true }).waitFor();
    const officeReceipt = await download(page, 'Download official receipt', 'Office coordination receipt.pdf');
    assert.equal(officeReceipt.href, receiptUrl);
    const [, receipted] = await state();
    verifyOfficeDefinition(receipted, pilot.office);
    assert.equal(receipted.certified_at, null);
    assert.equal(receipted.completed_at, null);
    assert.equal(await page.getByRole('link', { name: 'Download permit PDF' }).count(), 0);
    await expectUnavailable(owner, permitUrl);
    await expectUnavailable(outsider, receiptUrl);

    const release = base + '/admin/permit-release/' + id;
    await engineer.goto(base + '/admin/permit-office-inbox');
    await engineer.getByRole('link', { name: /TEST ONLY Altered Premises · Engineering/ }).click();
    await engineer.locator('[name="note"]').fill('Simulated post-payment certification');
    await click(engineer, /Certify office work/);
    await engineer.getByText('Office work recorded.').waitFor();
    await page.reload();
    await page.getByText('Waiting for municipal authorization.', { exact: true }).waitFor();

    await preparer.goto(release);
    await preparer.locator('[name="authorization_reference"]').fill('TEST-ENGINEERING-AUTH');
    await preparer.locator('[name="requirements_confirmed"]').check();
    await click(preparer, /Record authorization/);
    await preparer.getByText('Permit authorization recorded.').waitFor();
    await page.reload();
    await page.getByText('Waiting for the permitting office to issue the permit.', { exact: true }).waitFor();
    for (const [field, value] of Object.entries({
        permit_number: 'TEST-ENGINEERING-PERMIT', municipality: 'Test Municipality',
        signatory_name: 'Test Mayor', signatory_title: 'Mayor', heading: 'Test Permit',
        issued_on: today, valid_from: today, valid_until: '2099-12-31',
        statement: 'Simulated browser test for permit issuance.',
    })) await preparer.locator(`[name="${field}"]`).fill(value);
    await preparer.locator('[name="issue_confirmed"]').check();
    await click(preparer, /Issue permit PDF/);
    await preparer.getByText(/Permit issued. Print the document/).waitFor();
    await page.reload();
    await page.getByText('Waiting for the permitting office to release the permit.', { exact: true }).waitFor();
    await expectUnavailable(owner, permitUrl);

    await preparer.locator('[name="released_to"]').fill('Test Applicant');
    await preparer.locator('[name="handover_confirmed"]').check();
    await click(preparer, /Record release/);
    await preparer.getByText('Permit release recorded.').waitFor();
    await page.reload();
    const officePermit = await download(page, 'Download permit PDF', 'Office coordination permit.pdf');
    assert.equal(officePermit.href, permitUrl);
    assert.notEqual(officePermit.hash, officeReceipt.hash);
    await download(page, 'Download official receipt');
    await expectUnavailable(outsider, receiptUrl);
    await expectUnavailable(outsider, permitUrl);
    const [, released] = await state();
    verifyOfficeDefinition(released, pilot.office);
    assert.ok(released.certified_at);
    assert.ok(released.completed_at);
    if (recordingDir) await fs.writeFile(recordingDir + '/Office coordination v2.yaml', released.published_yaml);
    console.log('PASS: The paid and released office run used the Admin-published YAML ID and hash, including at Engineering routing and after receipt recording.');
    console.log('PASS: Applicant downloaded the receipt during certification and the permit after release; another customer was denied both.');

    const options = base + '/admin/permit-workflow/offices?municipality=browser-test';
    const assignments = base + '/admin/permit-workflow/assignments?municipality=browser-test';
    const engineeringStaff = () => preparer.locator('section').filter({ has: preparer.getByRole('heading', { name: /Recorder Approver/ }) });
    const engineeringMembership = () => engineeringStaff().locator('li').filter({ hasText: 'Engineering' });
    await preparer.goto(assignments);
    await engineeringMembership().getByRole('button', { name: 'Remove membership' }).click();
    await preparer.getByRole('status').getByText('Office membership saved.').waitFor();
    await preparer.goto(options);
    await preparer.getByLabel('Site-visit delegate when Engineering is unstaffed').selectOption({ label: 'Recorder Verifier' });
    await preparer.getByLabel('Authority reference').fill('TEST-DELEGATION-1');
    await click(preparer, /Save delegation/);
    await preparer.getByText('Engineering delegation saved.').waitFor();

    const submitAltered = async (name) => {
        await page.goto(base + '/business-permits/new?fee=MAYOR-MANUFACTURER-2');
        for (const [field, value] of Object.entries({ business_name: name, owner_name: 'Test Applicant',
            business_address: 'Test address', nature_of_business: 'Test service', contact_number: '0000000000' })) {
            await fill(field, value);
        }
        await button(/Save draft/).click();
        const current = page.url();
        const applicationId = current.match(/business-permits\/(\d+)\/edit/)[1];
        await page.getByRole('radio', { name: 'Yes', exact: true }).check();
        await button(/Submit for review/).click();
        await page.getByText('Your application has been submitted for review.').waitFor();
        await preparer.goto(base + '/admin/business-permits/' + applicationId);
        await click(preparer, /Start review/);
        await click(preparer, /Complete review/);
        return { current, officeUrl: base + '/admin/business-permits/' + applicationId + '/offices' };
    };

    await submitAltered('TEST Delegate');
    let latest = (await state()).at(-1);
    assert.equal(latest.revision_id, pilot.fixture.replacement);
    assert.notEqual(latest.pilot_activation_id, ordinary.pilot_activation_id);
    console.log('PASS: Admin activated both revisions. Existing applications retained their pins and a new application used the replacement.');
    assert.equal(latest.assignment, 'delegate');
    assert.equal(latest.assignee_id, 2);
    assert.equal(latest.payment_status, null);
    await verifier.goto(base + '/admin/permit-office-inbox');
    await verifier.getByRole('link', { name: /TEST Delegate · Engineering/ }).click();
    await verifier.getByText('Routing: Authorized delegate').waitFor();
    await verifier.locator('[name="amount"]').fill('0.00');
    await verifier.locator('[name="reference"]').fill('Simulated visit under TEST-DELEGATION-1');
    await click(verifier, /Record office outcome/);
    await verifier.getByText('Office work recorded.').waitFor();
    assert.ok((await state()).at(-1).ordered_at);

    await preparer.goto(options);
    await preparer.getByLabel('Site-visit delegate when Engineering is unstaffed').selectOption('');
    await click(preparer, /Save delegation/);
    await preparer.getByText('Engineering delegation saved.').waitFor();
    const held = await submitAltered('TEST Hold');
    latest = (await state()).at(-1);
    assert.equal(latest.assignment, 'hold');
    assert.equal(latest.payment_status, null);
    await preparer.goto(held.officeUrl);
    await preparer.getByText('Waiting for an authorized assignment', { exact: false }).waitFor();
    assert.equal(await preparer.getByRole('button', { name: /Record office outcome/ }).count(), 0);
    await page.goto(held.current);
    await page.getByText('Waiting for an authorized office assignment.', { exact: false }).waitFor();
    assert.equal(await page.getByRole('link', { name: /Review assessment and payment/ }).count(), 0);

    await preparer.goto(assignments);
    await engineeringMembership().getByRole('button', { name: 'Assign membership', exact: true }).click();
    await preparer.getByText('Office membership saved.').waitFor();
    await engineer.goto(base + '/admin/permit-office-inbox');
    assert.equal(await engineer.getByRole('link', { name: /TEST Hold · Engineering/ }).count(), 0);
    await preparer.goto(held.officeUrl);
    await preparer.getByLabel('Assignee').selectOption({ label: 'Recorder Approver' });
    await preparer.getByLabel('Reason for reassignment').fill('Engineering staffing restored');
    await click(preparer, /Reassign task/);
    await preparer.getByText('Engineering staffing restored', { exact: false }).waitFor();
    latest = (await state()).at(-1);
    assert.equal(latest.assignment, 'officer');
    assert.equal(latest.assignee_id, 3);
    assert.equal(latest.reason, 'Engineering staffing restored');
    await engineer.goto(base + '/admin/permit-office-inbox');
    await engineer.getByRole('link', { name: /TEST Hold · Engineering/ }).waitFor();
    console.log('PASS: Engineering inbox, authorized delegate, unstaffed hold, and audited reassignment.');
    console.log('PASS: Ordinary SKU had no office work; altered premises waited for Engineering before assessment and simulated QR Ph payment.');
}

(async () => {
    if (recordingDir) await fs.mkdir(recordingDir, { recursive: true });
    const browser = await chromium.launch(recordingDir ? { slowMo: 150 } : {});
    try {
        let pilot;
        let development;
        if (profile === 'development') {
            const admin = await staff(browser, 'preparer');
            const response = await admin.context().request.get(base + '/__development_fixture');
            assert.equal(response.status(), 200);
            const { revision } = await response.json();

            const { definition, yaml } = await publishWorkflow(admin, base, 'Self-service with municipal system actor', 'instant_permit', 2, recordingDir);
            const activation = await activatePilot(admin, revision);
            development = { revision, activation, definition, yaml };
        }
        if (profile === 'commissioned') {
            const admin = await staff(browser, 'preparer');
            const office = await publishWorkflow(admin, base, 'Office coordination', 'office_permit', 1, recordingDir);
            const fixture = { revision: await publishFeeRules(admin), officeDefinition: office.definition };
            await activatePilot(admin, fixture.revision, office.definition, true);
            pilot = { admin, fixture, office };
        }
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
        const amount = development || pilot ? '₱5.00' : '₱12.34';
        await page.locator('.civic-fee-card__amount').getByText(amount, { exact: true }).waitFor();
        await page.getByRole('region', { name: 'Review your approved assessment' }).getByText(amount, { exact: true }).waitFor();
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
        const permit = await download(page, 'Download permit', 'Test business permit.pdf');
        const receipt = await download(page, 'Download official receipt', 'Test official receipt.pdf');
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
        if (development) {
            const response = await owner.context.request.get(base + '/__development_result');
            assert.equal(response.status(), 200);
            const { publishedYaml, ...result } = await response.json();
            assert.equal(publishedYaml.replaceAll('\r\n', '\n'), development.yaml);
            const definitionHash = crypto.createHash('sha256').update(publishedYaml).digest('hex');
            assert.deepEqual(result, {
                amount: 500, status: 'provider_confirmed', actor: 'municipal-permit-system',
                revision: development.revision, activation: development.activation,
                definition: development.definition, definitionHash,
                workflowCompleted: true, receipt: 'TEST-001',
            });
            if (recordingDir) await fs.writeFile(recordingDir + '/Self-service v3.yaml', publishedYaml);
            console.log('PASS: The completed workflow matched the Admin-published definition and YAML hash, reconciled PHP 5.00, and issued TEST-001.');
        }
        if (pilot) await commissioned(browser, owner, outsider, pilot);
        if (recordingDir) {
            const video = page.video();
            await owner.context.close();
            await fs.rename(await video.path(), recordingDir + '/Applicant walkthrough.webm');
            console.log('Recording and test PDFs saved in ' + recordingDir);
        }
        console.log('PASS: Browser checkout, simulated background QR Ph reconciliation, both PDF downloads, three refreshes, single fulfillment, and cross-account denial.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
