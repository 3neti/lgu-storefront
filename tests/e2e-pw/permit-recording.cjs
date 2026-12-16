const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs/promises');
const path = require('node:path');
const publishWorkflow = require('./workflow-publication.cjs');

const base = process.env.PERMIT_RECORDING_URL || 'http://127.0.0.1:8765';
const output = process.env.PERMIT_RECORDING_DIR || '/private/tmp/lgu-permit-recording';
const signed = process.env.PERMIT_RECORDING_PROFILE === 'staff-signed';
const password = 'RecordingOnly2026!';
const button = (page, name) => page.getByRole('button', { name });
const link = (page, name) => page.getByRole('link', { name });
const fill = (page, name, value) => page.locator(`[name="${name}"]`).fill(value);
const status = (page, message) => page.getByRole('status').getByText(message).waitFor();

async function openPage(browser, record = false) {
    const viewport = { width: 1280, height: 800 };
    const context = await browser.newContext({
        viewport, acceptDownloads: true,
        ...(record ? { recordVideo: { dir: output, size: viewport } } : {}),
    });
    await context.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    return context.newPage();
}

async function staff(browser, role, record = false) {
    const page = await openPage(browser, record);
    await page.goto(base + '/admin/login');
    await fill(page, 'email', role + '@recording.test');
    await fill(page, 'password', password);
    await button(page, /Sign In/).first().click();
    await page.waitForURL(url => !url.pathname.endsWith('/login'));
    return page;
}

async function customer(page, email) {
    await page.goto(base + '/customer/register');
    await fill(page, 'first_name', 'Scenario');
    await fill(page, 'last_name', 'Applicant');
    await fill(page, 'email', email);
    await fill(page, 'password', password);
    await fill(page, 'password_confirmation', password);
    await button(page, /Register/).first().click();
    await page.waitForURL('**/customer/login**');
    await fill(page, 'email', email);
    await fill(page, 'password', password);
    await button(page, /Sign In/).first().click();
    await page.waitForURL(url => !url.pathname.endsWith('/login'));
}

async function download(page, name, filename) {
    const anchor = page.getByRole('link', { name, exact: true });
    const [file] = await Promise.all([page.waitForEvent('download'), anchor.click()]);
    const pdf = await fs.readFile(await file.path());
    assert.equal(pdf.subarray(0, 5).toString(), '%PDF-');
    await file.saveAs(output + '/' + filename);
    return { url: file.url(), hash: crypto.createHash('sha256').update(pdf).digest('hex') };
}

(async () => {
    await fs.mkdir(output, { recursive: true });
    const browser = await chromium.launch({ slowMo: 130 });
    try {
        const preparer = await staff(browser, 'preparer', true);
        const publication = await publishWorkflow(preparer, base, 'Staff review', 'staff_permit', 1, output);
        await preparer.locator('select[name="default[mode]"]').selectOption('multiple_officers');
        await preparer.locator('select[name="default[definition_id]"]').selectOption(String(publication.definition));
        await button(preparer, 'Review workflow settings').click();
        await button(preparer, 'Publish for new applications').click();
        await status(preparer, /settings published for new applications/);

        await preparer.screenshot({ path: output + '/01 Published workflow.png' });
        if (signed) {
            await preparer.goto(base + '/admin/permit-workflow/questions');
            await preparer.locator('[name="workbook"]').setInputFiles(path.resolve(__dirname, '../../resources/catalog/permit-question-catalogue-example.xlsx'));
            await fill(preparer, 'name', 'Staff recording questions');
            await button(preparer, 'Import as draft').click();
            await preparer.locator('#app[data-v-app]').waitFor({ state: 'attached' });
            await preparer.locator('[name="reviewed"]').check();
            await preparer.screenshot({ path: output + '/01b Review imported application questions.png' });
            await button(preparer, 'Publish question revision').click();
            await button(preparer, 'Use on storefront').click();
        }

        const owner = await openPage(browser, true);
        let application;
        if (signed) {
            await owner.goto(base + '/mayor-egg-dealer');
            await fill(owner, 'answers[employee_count]', '0');
            await fill(owner, 'answers[floor_area_m2]', '25.50');
            await owner.locator('[name="answers[premises_altered]"]').selectOption('no');
            await owner.screenshot({ path: output + '/02 Browse a permit classification.png' });
            await button(owner, /Continue application/).click();
            await owner.waitForURL('**/customer/login**');
            await customer(owner, 'applicant@recording.test');
            await owner.waitForURL('**/business-permits');
            await link(owner, /Untitled application/).first().click();
            for (const [field, value] of Object.entries({
                business_name: 'TEST ONLY Staff-reviewed Permit', owner_name: 'Scenario Applicant',
                business_address: 'TEST ADDRESS', nature_of_business: 'Egg retail', contact_number: '0000000000',
            })) await fill(owner, field, value);
            application = owner.url();
            await owner.screenshot({ path: output + '/03 Complete application details.png' });
            await button(owner, /Save draft/).click();
            await owner.getByText(/Your draft has been saved/).waitFor();
            await button(owner, /Review and sign/).click();
            await owner.waitForLoadState('load');
            await owner.locator('[name="undertaking"]').check();
            const canvas = owner.locator('#permit-signature');
            await canvas.scrollIntoViewIfNeeded();
            const box = await canvas.boundingBox();
            await owner.mouse.move(box.x + 30, box.y + 35);
            await owner.mouse.down();
            await owner.mouse.move(box.x + 75, box.y + 65, { steps: 6 });
            await owner.mouse.move(box.x + 130, box.y + 30, { steps: 8 });
            await owner.mouse.up();
            await owner.screenshot({ path: output + '/03b Sign the paper application.png' });
            await button(owner, /Sign and submit/).click();
        } else {
            await owner.goto(base);
            await owner.getByText('Manufacturers, importers and producers', { exact: false }).first().click();
            await link(owner, /Micro industry/).first().click();
            const start = new URL(await link(owner, /Start an application/).first().getAttribute('href'), base);
            assert.equal(start.searchParams.get('fee'), 'MAYOR-MANUFACTURER-1');
            await customer(owner, 'applicant@recording.test');
            await owner.goto(base + start.pathname + start.search);
            for (const [field, value] of Object.entries({
                business_name: 'TEST ONLY Staff-reviewed Permit', owner_name: 'Scenario Applicant',
                business_address: 'TEST ADDRESS', nature_of_business: 'Simulated workflow', contact_number: '0000000000',
            })) await fill(owner, field, value);
            await button(owner, /Save draft/).click();
            application = owner.url();
            await button(owner, /Submit for review/).click();
        }
        const id = application.match(/business-permits\/(\d+)\/edit/)[1];
        await status(owner, 'Your application has been submitted for review.');
        await owner.screenshot({ path: output + '/04 Application submitted.png' });

        const state = async () => {
            const response = await owner.context().request.get(base + '/__staff_state/' + id);
            assert.equal(response.status(), 200);
            const result = await response.json();
            assert.equal(Number(result.workflow.definition_id), publication.definition);
            assert.equal(result.workflow.definition.replaceAll('\r\n', '\n'), publication.yaml);
            assert.equal(result.workflow.definition_hash, crypto.createHash('sha256').update(result.workflow.definition).digest('hex'));
            return result;
        };
        assert.deepEqual((await state()).tasks, []);
        assert.equal(await link(owner, /Review assessment and payment/).count(), 0);

        await preparer.goto(base + '/admin/business-permits/' + id);
        await button(preparer, 'Start review').click();
        await button(preparer, 'Complete review').click();
        await status(preparer, 'Application status updated.');
        assert.deepEqual((await state()).tasks, ['review']);

        await preparer.goto(base + '/admin/permit-assessments');
        await button(preparer, 'Start assessment').click();
        await fill(preparer, 'description', 'SIMULATED - test payment');
        await fill(preparer, 'amount', '5.00');
        await fill(preparer, 'source_reference', 'SIMULATED - not a municipal fee');
        await button(preparer, 'Add charge').click();
        await preparer.getByText('Assessment line added.').waitFor();
        await button(preparer, 'Submit and lock').click();
        await preparer.getByText('Submitted for verification', { exact: false }).first().waitFor();
        await preparer.screenshot({ path: output + '/05 Assessment prepared.png' });
        const assessment = preparer.url();

        const verifier = await staff(browser, 'verifier', true);
        await verifier.goto(assessment);
        await button(verifier, 'Verify snapshot').click();
        await verifier.getByText(/Verified · Awaiting approval/).waitFor();
        await verifier.screenshot({ path: output + '/06 Independent verification.png' });
        assert.equal(await button(verifier, 'Prepare payment request').count(), 0);
        const approver = await staff(browser, 'approver', true);
        await approver.goto(assessment);
        await button(approver, 'Approve assessment').click();
        await approver.getByText(/Approved assessment/).first().waitFor();
        await approver.screenshot({ path: output + '/07 Independent approval.png' });
        const assessed = await state();
        assert.deepEqual(assessed.tasks, ['review', 'assess', 'verify', 'approve']);
        assert.equal(new Set([assessed.workflow.prepared_by, assessed.workflow.verified_by, assessed.workflow.approved_by]).size, 3);

        await preparer.goto(assessment);
        await button(preparer, 'Prepare payment request').click();
        await owner.goto(application);
        await link(owner, /Review assessment and payment/).click();
        await owner.locator('.civic-fee-card__amount').getByText('₱5.00', { exact: true }).waitFor();
        await button(owner, /Generate QR Ph/).click();
        await owner.getByRole('img', { name: 'QR Ph payment instructions' }).waitFor();
        await owner.screenshot({ path: output + '/08 Simulated QR Ph.png' });
        await button(owner, /Check payment status/).click();
        await owner.getByText('Payment confirmed by the provider', { exact: false }).waitFor();

        await preparer.goto(base + '/admin/permit-treasury');
        await preparer.getByRole('row', { name: /TEST ONLY Staff-reviewed Permit/ }).getByRole('link', { name: 'View', exact: true }).click();
        await button(preparer, 'Record collection').click();
        const today = new Date().toISOString().slice(0, 10);
        await fill(preparer, 'receipt_number', 'TEST-OR-STAFF');
        await fill(preparer, 'receipt_date', today);
        await button(preparer, 'Record receipt details').click();
        await preparer.getByText(/TEST-OR-STAFF/).waitFor();
        await preparer.screenshot({ path: output + '/09 Treasury records official receipt.png' });
        const receipted = await state();
        assert.equal(Number(receipted.workflow.provider_collected_minor), 500);
        assert.equal(receipted.workflow.receipt_number, 'TEST-OR-STAFF');
        assert.equal(receipted.workflow.completed_at, null);
        assert.deepEqual(receipted.tasks, ['review', 'assess', 'verify', 'approve', 'payment', 'collection', 'receipt']);

        await owner.goto(application);
        await owner.getByText('Waiting for municipal authorization.', { exact: true }).waitFor();
        await owner.screenshot({ path: output + '/10 Receipt available before permit.png' });
        const receipt = await download(owner, 'Download official receipt', 'Staff workflow receipt.pdf');
        assert.equal(await link(owner, 'Download permit PDF').count(), 0);

        await preparer.goto(base + '/admin/permit-release/' + id);
        await fill(preparer, 'authorization_reference', 'TEST-STAFF-APPROVAL');
        await preparer.locator('[name="requirements_confirmed"]').check();
        await button(preparer, 'Record authorization').click();
        await status(preparer, 'Permit authorization recorded.');
        await preparer.locator('#app[data-v-app]').waitFor({ state: 'attached' });
        await owner.reload();
        await owner.getByText('Waiting for the permitting office to issue the permit.', { exact: true }).waitFor();
        for (const [field, value] of Object.entries({
            permit_number: 'TEST-STAFF-PERMIT', municipality: 'TEST ONLY',
            signatory_name: 'TEST ONLY', signatory_title: 'SIMULATED',
            heading: 'TEST ONLY - NOT A PERMIT', issued_on: today,
            valid_from: today, valid_until: '2099-12-31',
            statement: 'Simulated workflow. This document does not authorize business operation.',
        })) await fill(preparer, field, value);
        await preparer.locator('[name="issue_confirmed"]').check();
        const issue = button(preparer, 'Issue permit PDF');
        const invalid = await issue.evaluate(control => [...control.form.elements]
            .filter(field => !field.validity.valid)
            .map(field => ({ field: field.name, message: field.validationMessage, value: field.value })));
        assert.deepEqual(invalid, [], 'The issuance form is incomplete.');
        const [issueResponse] = await Promise.all([
            preparer.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith('/issue'), { timeout: 10000 }),
            issue.click(),
        ]);
        assert.equal(issueResponse.status(), 302, await issueResponse.text().catch(() => ''));
        await preparer.waitForLoadState();
        const releaseControl = button(preparer, 'Record release');
        if (!(await releaseControl.count())) {
            throw new Error('Permit was not ready for release: ' + await preparer.locator('body').innerText());
        }
        await owner.reload();
        await owner.getByText('Waiting for the permitting office to release the permit.', { exact: true }).waitFor();
        const unavailable = await owner.context().request.get(base + '/business-permits/' + id + '/document', { maxRedirects: 0 });
        assert.equal(unavailable.status(), 404);

        await fill(preparer, 'released_to', 'Scenario Applicant');
        await preparer.locator('[name="handover_confirmed"]').check();
        await button(preparer, 'Record release').click();
        await status(preparer, 'Permit release recorded.');
        await link(preparer, /View public verification/).click();
        await preparer.getByText(/Permit number:.*TEST-STAFF-PERMIT/).waitFor();
        await preparer.screenshot({ path: output + '/11 Public verification.png' });
        const released = await state();
        assert.ok(released.workflow.completed_at && released.workflow.released_at);
        assert.deepEqual(released.tasks, ['review', 'assess', 'verify', 'approve', 'payment', 'collection', 'receipt', 'authorization', 'issue', 'release']);
        await fs.writeFile(output + '/Staff permit v2.yaml', released.workflow.definition);

        await owner.reload();
        await owner.screenshot({ path: output + '/12 Permit available in account.png' });
        const permit = await download(owner, 'Download permit PDF', 'Staff workflow permit.pdf');
        assert.notEqual(receipt.hash, permit.hash);
        const outsider = await openPage(browser);
        await customer(outsider, 'outsider@recording.test');
        for (const document of [receipt, permit]) {
            const response = await outsider.context().request.get(document.url, { maxRedirects: 0 });
            assert.equal(response.status(), 404);
        }

        for (const [page, name] of [[owner, 'Applicant walkthrough'], [preparer, 'Staff walkthrough'], [verifier, 'Verification officer'], [approver, 'Approval officer']]) {
            const video = page.video();
            await page.context().close();
            await fs.rename(await video.path(), output + '/' + name + '.webm');
        }
        console.log('PASS: The Admin-published staff YAML ID and hash matched from application review through permit release.');
        console.log('PASS: Three independent assessment actors, PHP 5.00 confirmed, receipt and permit downloads, public verification, and cross-account denial.');
        console.log('VIDEO=' + output + '/Applicant walkthrough.webm');
        console.log('Recordings, published YAML and test PDFs saved in ' + output);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
