const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs/promises');
const path = require('node:path');
const publishWorkflow = require('./workflow-publication.cjs');
const manifest = require('../Fixtures/blank-store-commissioning/manifest.json');
const input = key => path.resolve(__dirname, '../..', manifest[key]);

const base = process.env.PERMIT_RECORDING_URL;
const output = process.env.PERMIT_RECORDING_DIR;
const amount = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(manifest.amountMinor / 100);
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

async function staff(browser, role, record = false, page = null) {
    page ??= await openPage(browser, record);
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
    await customerSignIn(page, email);
}

async function customerSignIn(page, email) {
    await page.goto(base + '/customer/login');
    await fill(page, 'email', email);
    await fill(page, 'password', password);
    await button(page, /Sign In/).first().click();
    await page.waitForURL(url => !url.pathname.endsWith('/login'));
}

async function staffSignOut(page) {
    await page.locator('#adminLogout').evaluate(form => form.submit());
    await page.waitForURL('**/admin/login');
}

const applicationRow = page => page.getByRole('row', { name: /TEST ONLY Staff-reviewed Permit/ });

async function openAssessmentQueue(page, notification) {
    await link(page, notification).click();
    await applicationRow(page).getByRole('link', { name: 'Open', exact: true }).click();
}

async function inbox(page, count) {
    await page.goto(base + '/business-permits');
    await link(page, new RegExp('Permit inbox.*' + count + ' unread')).click();
    await page.getByText(new RegExp('^' + count + ' unread update')).waitFor();
}

async function download(page, name, filename, role = 'link') {
    const anchor = page.getByRole(role, { name, exact: true });
    const [file] = await Promise.all([page.waitForEvent('download'), anchor.click()]);
    const pdf = await fs.readFile(await file.path());
    assert.equal(pdf.subarray(0, 5).toString(), '%PDF-');
    await file.saveAs(output + '/' + filename);
    return { url: file.url(), hash: crypto.createHash('sha256').update(pdf).digest('hex') };
}

(async () => {
    assert.match(process.env.LGU_RECORDING_DB || '', /^lgu_recording_[a-f0-9]{12}$/);
    assert.match(base || '', /^http:\/\/127\.0\.0\.1:\d+$/);
    const identity = await fetch(base + '/__recording_identity');
    assert.equal(await identity.text(), process.env.LGU_RECORDING_DB);
    for (const key of ['catalogueSource', 'catalogue', 'classifications', 'officeAndRoleTemplates', 'questions', 'feeRules', 'workflow', 'permitArtwork', 'permitFieldMap']) {
        await fs.access(input(key));
    }
    const publishedV3 = await fs.readFile(input('workflow'), 'utf8');
    assert.equal(crypto.createHash('sha256').update(publishedV3).digest('hex'), manifest.workflowSha256);
    await fs.mkdir(output, { recursive: true });
    const browser = await chromium.launch({ slowMo: 130 });
    try {
        const preparer = await staff(browser, 'preparer', true);
        await preparer.goto(base + '/admin/permit-workflow/guide');
        await preparer.getByText('Live pilot inactive', { exact: true }).waitFor();
        await preparer.getByText('Import the service catalogue into Bagisto.', { exact: true }).waitFor();
        await preparer.getByText('No question revision selected.', { exact: true }).waitFor();
        await preparer.screenshot({ path: output + '/Commissioning guide before setup.png' });
        const publication = await publishWorkflow(preparer, base, 'Staff review · Ipil rehearsal', 'staff_permit', 2, output, () => publishedV3.replaceAll('\r\n', '\n'));
        preparer.on('response', async response => {
            if (response.status() < 400 || !response.url().includes('data-transfer')) return;
            const error = await response.json().catch(() => ({}));
            console.error('IMPORT HTTP', response.status(), new URL(response.url()).pathname,
                String(error.message || '').slice(0, 400));
        });
        await preparer.goto(base + '/admin/catalog/products');
        await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
        await preparer.screenshot({path: output + '/00 Blank Bagisto catalogue.png'});
        await preparer.goto(base + '/admin/settings/data-transfer/imports/create');
        await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
        await preparer.locator('select[name="type"]').selectOption('products');
        await preparer.locator('label:has(> input[name="image_source"][value="url"])').click();
        await preparer.locator('input[name="file"]').setInputFiles(input('catalogue'));
        await preparer.locator('select[name="action"]').selectOption('append');
        await preparer.locator('select[name="validation_strategy"]').selectOption('stop-on-errors');
        await fill(preparer, 'allowed_errors', '0');
        await fill(preparer, 'field_separator', ',');
        await button(preparer, 'Import').click();
        await button(preparer, /^Agree$/).click();
        await preparer.waitForURL('**/data-transfer/imports/import/*');
        try { await preparer.getByText('Congratulations! Your import was successful.').waitFor({timeout:60000}); } catch(e) { await preparer.screenshot({path:output + '/Import diagnostic.png'}); throw new Error(preparer.url() + '\n' + (await preparer.locator('body').innerText()).slice(0,5000), {cause:e}); }
        await preparer.screenshot({path: output + '/00b Product catalogue imported.png'});

        await preparer.goto(base + '/admin/permit-workflow/starters');
        await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
        await fill(preparer, 'municipality', 'browser-test');
        await button(preparer, 'Preview starter import').click();
        await button(preparer, 'Confirm starter import').click();
        await preparer.waitForLoadState();
        await preparer.screenshot({path: output + '/00bb Starter offices and roles.png'});

        await preparer.goto(base + '/admin/permit-workflow/lines-of-business');
        await preparer.locator('[name="workbook"]').setInputFiles(input('classifications'));
        await button(preparer, 'Preview workbook').click();
        await preparer.getByRole('heading', {name:'Review proposed changes'}).waitFor();
        assert.equal(await preparer.getByRole('cell', {name:'Create',exact:true}).count(), manifest.classificationCount);
        await preparer.screenshot({path:output + '/00bc Classification import preview.png'});
        await button(preparer, 'Apply reviewed import').click();
        await preparer.getByText('Reviewed classifications imported.', {exact:true}).waitFor();

        await preparer.goto(base + '/admin/permit-workflow/fees');
        await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
        await preparer.getByText('Import a fee draft', {exact:true}).click();
        await fill(preparer, 'draft_name', 'Ipil catalogue - Micro industry');
        const feeYaml = await fs.readFile(input('feeRules'), 'utf8');
        await fill(preparer, 'draft_yaml', feeYaml);
        await button(preparer, 'Save for preview').click();
        await preparer.getByText('Saved for preview.', {exact:true}).waitFor({timeout:8000});
        await link(preparer, /Review draft.*fixed-fee publication/).click();
        await preparer.screenshot({path: output + '/00c Fee schedule prepared.png'});
        await button(preparer, 'Publish fixed-fee revision').click();
        await preparer.locator('select[name="revision"]').selectOption({index:1});
        await button(preparer, 'Use for new applications').click();
        await preparer.getByText(/selected for new staff-reviewed applications/i).first().waitFor();
        await preparer.screenshot({path: output + '/00d Fee revision selected.png'});

        await preparer.goto(base + '/admin/permit-workflow/templates');
        await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
        await preparer.locator('#ipil-signature-preview').click();
        await preparer.locator('#ipil-merge-preview[open]').waitFor();
        await preparer.screenshot({path: output + '/01aa Synthetic signature preview.png'});
        await preparer.keyboard.press('Escape');
        await preparer.getByText('View field map', {exact:false}).first().click();
        await preparer.locator('#ipil-layout-name').fill('Ipil reference design · Reviewer rehearsal');
        await button(preparer, 'Save layout as draft').click();
        const specimen = link(preparer, /Open specimen PDF/).first();
        const preview = await preparer.context().request.get(new URL(await specimen.getAttribute('href'), base).href);
        assert.equal(preview.status(), 200);
        await fs.writeFile(output + '/Ipil design specimen.pdf', await preview.body());
        await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
        await preparer.locator('[name="reviewed"]').check();
        await button(preparer, /^Publish$/).click();
        await button(preparer, /Use for issuance/).click();
        await preparer.getByText('Template selected for new permit issuance.').waitFor();
        await preparer.getByText(/Version #\d+ is selected for issuance/).waitFor();
        await preparer.screenshot({path: output + '/01a Permit template commissioned.png'});

        await preparer.goto(base + '/admin/permit-workflow/questions');
        await preparer.locator('[name="workbook"]').setInputFiles(input('questions'));
        await fill(preparer, 'name', 'Staff recording questions');
        await button(preparer, 'Import as draft').click();
        await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
        await preparer.locator('[name="reviewed"]').check();
        await preparer.screenshot({ path: output + '/01b Review imported application questions.png' });
        await button(preparer, 'Publish question revision').click();
        try { await button(preparer, 'Use on storefront').click({timeout:7000}); } catch (e) { throw new Error((await preparer.locator('main').first().innerText().catch(() => preparer.locator('body').innerText())).slice(0,3000), { cause:e }); }

        await preparer.getByText('Selected for the storefront.', {exact:true}).waitFor();
        await preparer.goto(base + '/admin/permit-workflow');
        await preparer.locator('select[name="default[mode]"]').selectOption('multiple_officers');
        await preparer.locator('select[name="default[definition_id]"]').selectOption(String(publication.definition));
        await button(preparer, 'Review workflow settings').click();
        await link(preparer, 'Open commissioning guide').click();
        await preparer.getByRole('columnheader', { name: 'After publishing' }).waitFor();
        await preparer.getByRole('cell', { name: /Multiple officers · staff_permit v3/ }).waitFor();
        await preparer.getByText(/Question revision #\d+ is selected/).waitFor();
        await preparer.getByText(/Fixed-fee revision #\d+ is selected/).waitFor();
        await preparer.getByText(/Ipil reference design · Reviewer rehearsal · Version #\d+/).waitFor();
        await preparer.getByText('Live pilot inactive', { exact: true }).waitFor();
        await preparer.screenshot({ path: output + '/Commissioning guide before publishing.png' });
        await link(preparer, 'Open workflow review').click();
        await button(preparer, 'Publish for new applications').click();
        await status(preparer, /settings published for new applications/);
        await preparer.screenshot({ path: output + '/01 Published workflow.png' });
        await staffSignOut(preparer);

        const owner = await openPage(browser, true);
        await owner.goto(base);
        await link(owner, 'New Business Permit').click();
        const choices = owner.locator('input[name="classifications[]"]');
        assert.equal(await choices.count(), 60);
        await owner.locator(`input[value="${manifest.sku}"]`).check();
        await button(owner, 'Continue to questions').click();
        await fill(owner, 'answers[employee_count]', '3');
        await owner.screenshot({ path: output + '/02 Browse a permit classification.png' });
        await button(owner, /Continue application/).click();
        await owner.waitForURL('**/customer/login**');
        await customer(owner, 'applicant@recording.test');
        await owner.waitForURL('**/business-permits');
        await link(owner, /Untitled application/).first().click();
        await owner.locator('#app[data-v-app]').waitFor({state:'attached'});
        for (const [field, value] of Object.entries({
            business_name: 'TEST ONLY Staff-reviewed Permit', owner_name: 'Scenario Applicant',
            business_address: 'TEST ADDRESS', nature_of_business: 'Small-scale food manufacturing', contact_number: '0000000000',
        })) await fill(owner, field, value);
        const id = owner.url().match(/business-permits\/(\d+)\/edit/)[1];
        const application = owner.url();
        await owner.screenshot({ path: output + '/03 Complete application details.png' });
        await button(owner, /Save draft/).click();
        await owner.getByText(/Your draft has been saved/).waitFor();
        await button(owner, /Review and sign/).click();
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
        await status(owner, 'Your application has been submitted for review.');
        await owner.screenshot({ path: output + '/04 Application submitted.png' });
        await owner.goto(base + '/business-permits');
        await button(owner, 'Sign out').click();
        await owner.waitForURL(url => !url.pathname.startsWith('/business-permits'));

        const state = async () => {
            const response = await owner.context().request.get(base + '/__staff_state/' + id);
            assert.equal(response.status(), 200);
            const result = await response.json();
            assert.equal(Number(result.workflow.definition_id), publication.definition);
            assert.equal(result.workflow.definition.replaceAll('\r\n', '\n'), publication.yaml);
            assert.equal(result.workflow.definition, publishedV3);
            assert.equal(result.workflow.definition_hash, crypto.createHash('sha256').update(publishedV3).digest('hex'));
            return result;
        };
        assert.deepEqual((await state()).tasks, []);
        await staff(browser, 'preparer', true, preparer);
        await preparer.screenshot({path:output + '/04b Review notification.png'});
        await link(preparer, /Applications awaiting review/).click();
        await applicationRow(preparer).getByRole('link', {name:'Review', exact:true}).click();
        await button(preparer, 'Start review').click();
        await button(preparer, 'Complete review').click();
        await status(preparer, 'Application status updated.');
        assert.deepEqual((await state()).tasks, ['review']);

        await preparer.goto(base + '/admin/permit-assessments');
        await button(preparer, 'Start assessment').click();
        await preparer.getByText(`Draft total: ${amount}`, { exact: false }).waitFor();
        await button(preparer, 'Submit and lock').click();
        await preparer.getByText('Submitted for verification', { exact: false }).first().waitFor();
        await preparer.screenshot({ path: output + '/05 Assessment prepared.png' });
        await staffSignOut(preparer);

        const verifier = await staff(browser, 'verifier', true);
        await verifier.screenshot({path:output + '/05b Verification notification.png'});
        await openAssessmentQueue(verifier, /Assessments awaiting verification/);
        await button(verifier, 'Verify snapshot').click();
        await verifier.getByText(/Verified · Awaiting approval/).waitFor();
        await verifier.screenshot({ path: output + '/06 Independent verification.png' });
        assert.equal(await button(verifier, 'Prepare payment request').count(), 0);
        await staffSignOut(verifier);
        const approver = await staff(browser, 'approver', true);
        await approver.screenshot({path:output + '/06b Approval notification.png'});
        await openAssessmentQueue(approver, /Assessments awaiting approval/);
        await button(approver, 'Approve assessment').click();
        await approver.getByText(/Approved assessment/).first().waitFor();
        await approver.screenshot({ path: output + '/07 Independent approval.png' });
        const assessed = await state();
        assert.deepEqual(assessed.tasks, ['review', 'draft_assessment', 'verify', 'approve']);
        assert.equal(new Set([assessed.workflow.prepared_by, assessed.workflow.verified_by, assessed.workflow.approved_by]).size, 3);

        await button(approver, 'Prepare payment request').click();
        await status(approver, /Payment request prepared/);
        await staffSignOut(approver);
        await customerSignIn(owner, 'applicant@recording.test');
        await inbox(owner, 1);
        await owner.screenshot({path:output + '/07b Inbox assessment ready.png'});
        const inboxOpen = await button(owner, 'Open assessment').locator('xpath=ancestor::form').getAttribute('action');
        await button(owner, 'Open assessment').click();
        await owner.locator('.civic-fee-card__amount').getByText(amount, { exact: true }).waitFor();
        await button(owner, /Generate QR Ph/).click();
        await owner.getByRole('img', { name: 'QR Ph payment instructions' }).waitFor();
        await owner.screenshot({ path: output + '/08 Simulated QR Ph.png' });
        await button(owner, /Check payment status/).click();
        await owner.getByText('Payment confirmed by the provider', { exact: false }).waitFor();
        const invoiceProof=execFileSync('php',[path.join(__dirname, 'blank-store-invoice-proof.php'), id, String(manifest.amountMinor)],{
            encoding:'utf8',env:{...process.env,APP_ENV:'testing',DB_CONNECTION:'mysql',DB_URL:'',DB_DATABASE:process.env.LGU_RECORDING_DB,CACHE_STORE:'array'}
        });
        console.log(invoiceProof.trim());

        await staff(browser, 'preparer', true, preparer);
        await preparer.goto(base + '/admin/permit-treasury');
        await preparer.getByRole('row', { name: /TEST ONLY Staff-reviewed Permit/ }).getByRole('link', { name: 'View', exact: true }).click();
        await button(preparer, 'Record collection').click();
        const today = new Date().toISOString().slice(0, 10);
        for (const [group, number] of [['general', 'TEST-OR-MICRO']]) {
            const receiptForm = preparer.locator('form').filter({has:preparer.locator('[name="receipt_group"][value="' + group + '"]')});
            await fill(receiptForm, 'receipt_number', number);
            await fill(receiptForm, 'receipt_date', today);
            await button(receiptForm, 'Record receipt details').click();
            await preparer.getByText('Receipt ' + number, {exact:false}).waitFor();
        }
        await preparer.screenshot({ path: output + '/09 Treasury records official receipt.png' });
        const receipted = await state();
        assert.equal(Number(receipted.workflow.provider_collected_minor), manifest.amountMinor);
        assert.equal(receipted.workflow.receipt_number, 'TEST-OR-MICRO');
        assert.equal(receipted.workflow.completed_at, null);
        assert.deepEqual(receipted.tasks, ['review', 'draft_assessment', 'verify', 'approve', 'payment', 'collection', 'receipt']);

        await owner.goto(application);
        await owner.getByText('Waiting for municipal authorization.', { exact: true }).waitFor();
        await owner.screenshot({ path: output + '/10 Receipt available before permit.png' });
        await inbox(owner, 1);
        await owner.screenshot({path:output + '/10b Inbox receipt available.png'});
        await download(owner, 'Download official receipt', 'Staff workflow receipt.pdf', 'button');
        await owner.reload();
        await owner.getByText('0 unread updates', {exact:true}).waitFor();
        const receipt = { url: base + '/business-permits/' + id + '/receipt' };

        assert.equal(await link(owner, 'Download permit PDF').count(), 0);

        await preparer.goto(base + '/admin/permit-release');
        await applicationRow(preparer).getByRole('link', { name: 'View', exact: true }).click();
        await fill(preparer, 'authorization_reference', 'TEST-STAFF-APPROVAL');
        await preparer.locator('[name="requirements_confirmed"]').check();
        await button(preparer, 'Record authorization').click();
        await status(preparer, 'Permit authorization recorded.');
        await preparer.locator('#app[data-v-app]').waitFor({ state: 'attached' });
        await owner.goto(application);
        await owner.getByText('Waiting for the permitting office to issue the permit.', { exact: true }).waitFor();
        for (const [field, value] of Object.entries({
            permit_number: 'TEST-STAFF-PERMIT', municipality: 'TEST ONLY',
            signatory_name: 'TEST ONLY', signatory_title: 'SIMULATED',
            heading: 'TEST PERMIT', issued_on: today,
            valid_from: today, valid_until: '2099-12-31',
            statement: 'REHEARSAL ONLY - NOT VALID FOR USE.',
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
        await owner.goto(application);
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
        assert.deepEqual(released.tasks, ['review', 'draft_assessment', 'verify', 'approve', 'payment', 'collection', 'receipt', 'authorization', 'issue', 'release']);
        await fs.writeFile(output + '/Staff permit v3.yaml', released.workflow.definition);

        await owner.reload();
        await owner.screenshot({ path: output + '/12 Permit available in account.png' });
        await inbox(owner, 1);
        await owner.screenshot({path:output + '/12b Inbox permit released.png'});
        const [opened] = await Promise.all([
            owner.waitForResponse(response => response.request().method() === 'POST' && response.url().includes('/business-permits/inbox/permit/')),
            button(owner, 'Open business permit').click(),
        ]);
        assert.equal(opened.status(), 302);
        const permit = { url: new URL(await opened.headerValue('location'), base).href };
        const issuedPdf = await owner.context().request.get(permit.url);
        assert.equal(issuedPdf.status(), 200);
        const permitBytes = await issuedPdf.body();
        assert.equal(permitBytes.subarray(0, 5).toString(), '%PDF-');
        const issuedPath = output + '/Staff workflow permit.pdf';
        await fs.writeFile(issuedPath, permitBytes);
        const issuedText = execFileSync('pdftotext', ['-layout', issuedPath, '-'], {encoding:'utf8'});
        const receiptText = execFileSync('pdftotext', ['-layout', output + '/Staff workflow receipt.pdf', '-'], {encoding:'utf8'});
        assert.match(issuedText, /Owner or operator/);
        for (const number of ['TEST-OR-MICRO']) {
            assert.ok(issuedText.includes(number));
            assert.ok(receiptText.includes(number));
        }
        execFileSync('pdftoppm', ['-r','220','-png','-f','1','-l','1','-singlefile',issuedPath,output + '/Permit QR check']);
        const qr = execFileSync('zbarimg', ['--quiet','--raw',output + '/Permit QR check.png'], {encoding:'utf8'}).trim();
        const verification = new URL(qr);
        assert.equal(verification.origin, base);
        assert.match(verification.pathname, /^\/permits\/verify\/[a-f0-9]{32}$/);
        const anonymous = await openPage(browser);
        await anonymous.goto(qr);
        await anonymous.getByText(/Permit number:.*TEST-STAFF-PERMIT/).waitFor();
        await anonymous.screenshot({path:output + '/13 Ipil permit QR verification.png'});
        await anonymous.context().close();

        await owner.goto(base + '/business-permits/inbox');
        await owner.getByText('0 unread updates', {exact:true}).waitFor();
        assert.equal(await owner.getByRole('article').count(), 3);

        const outsider = await openPage(browser);
        await customer(outsider, 'outsider@recording.test');
        await outsider.goto(base + '/business-permits/inbox');
        assert.equal(await outsider.getByRole('article').count(), 0);
        await outsider.goto(base + '/business-permits');
        const token = await outsider.locator('input[name="_token"]').first().inputValue();
        const denied = await outsider.context().request.post(inboxOpen, {form:{_token:token}, maxRedirects:0});
        assert.equal(denied.status(), 404);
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
        console.log(`PASS: Three independent assessment actors, ${amount} confirmed, receipt and permit downloads, public verification, and cross-account denial.`);
        console.log('VIDEO=' + output + '/Applicant walkthrough.webm');
        console.log('Recordings, published YAML and test PDFs saved in ' + output);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
