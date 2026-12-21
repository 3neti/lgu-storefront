const recordingDriver = process.env.PERMIT_RECORDING_DB_DRIVER || 'mysql';
const hosted = Boolean(process.env.PERMIT_WALKTHROUGH_HOSTED_ROOT);
const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs/promises');
const path = require('node:path');
const Companion = require('./walkthrough-companion.cjs');
const waitForPaymentQr = require('./rehearsal-payment-qr.cjs');
const companion = new Companion(process.env.PERMIT_WALKTHROUGH_MODE);
const advance = companion.advance.bind(companion);
const publishWorkflow = require('./workflow-publication.cjs');
const profile = process.env.PERMIT_RECORDING_PROFILE;
const handoff = profile === 'operator-handoff';
const paired = profile === 'paired-measured-fees';
const measured = paired || profile === 'measured-fees';
const measuredLgu = process.env.PERMIT_MEASURED_FEE_LGU || 'ipil';
if (measured && !paired) assert.ok(['ipil', 'riverglen'].includes(measuredLgu), 'Choose ipil or riverglen for PERMIT_MEASURED_FEE_LGU.');
const riverglen = handoff || profile === 'riverglen';
const manifest = {
    ...require('../Fixtures/blank-store-commissioning/manifest.json'),
    ...companion.inputs,
    ...(riverglen ? require('../Fixtures/blank-store-commissioning/riverglen/manifest.json') : {}),
    ...(handoff ? require('../Fixtures/blank-store-commissioning/operator-handoff/manifest.json') : {}),
    ...(measured && !paired ? require('../Fixtures/blank-store-commissioning/measured-fees/manifest.json') : {}),
    ...(measured && !paired && measuredLgu === 'riverglen' ? require('../Fixtures/blank-store-commissioning/measured-fees/riverglen.json') : {}),
    ...(paired ? require('../Fixtures/blank-store-commissioning/paired-measured-fees/manifest.json') : {}),
};
const selectedActivities = paired ? Object.keys(manifest.activityChargesMinor) : [manifest.sku];
if (process.env.PERMIT_RECORDING_BOOTSTRAP_RECOVERY === '1') {
    manifest.municipalityKey = 'acme-development';
    manifest.municipalityName = 'ACME Development';
}
const municipality = manifest.municipalityKey || 'browser-test';
const templateName = manifest.templateName || 'Ipil reference design · Reviewer rehearsal';
const input = key => path.resolve(__dirname, '../..', manifest[key]);

const base = process.env.PERMIT_RECORDING_URL;
const output = process.env.PERMIT_RECORDING_DIR;
const pesos = minor => new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(minor / 100);
let amount = pesos(manifest.amountMinor);
const password = 'RecordingOnly2026!';
const button = (page, name) => page.getByRole('button', { name });
const link = (page, name) => page.getByRole('link', { name });
const fill = (page, name, value) => page.locator(`[name="${name}"]`).fill(value);
const status = (page, message) => page.getByRole('status').getByText(message).waitFor();

async function openPage(browser, record = false) {
    const viewport = { width: 1280, height: 800 };
    const context = await browser.newContext({
        viewport, acceptDownloads: true,
        ...(record && !hosted ? { recordVideo: { dir: output, size: viewport } } : {}),
    });
    await context.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    return context.newPage();
}

async function staff(browser, role, record = false, page = null) {
    page ??= await openPage(browser, record);
    await page.goto(base + '/admin/login');
    await fill(page, 'email', companion.actors?.[role] ?? role + '@recording.test');
    await fill(page, 'password', password);
    await button(page, /Sign In/).first().click();
    await page.waitForURL(url => !url.pathname.endsWith('/login'));
    return page;
}

async function customer(page, email, walkthrough = false) {
    let applicantPassword = password;
    await page.goto(base + '/customer/register');
    await page.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    await fill(page, 'first_name', companion.prefills?.applicant_first_name ?? 'Scenario');
    await fill(page, 'last_name', companion.prefills?.applicant_last_name ?? 'Applicant');
    await fill(page, 'email', email);
    await fill(page, 'password', password);
    await fill(page, 'password_confirmation', password);
    const register = async () => {
        email = await page.locator('[name="email"]').inputValue();
        applicantPassword = await page.locator('[name="password"]').inputValue();
        await button(page, /Register/).first().click();
    };
    if (walkthrough) await advance(page, 'register', register);
    else await register();
    await page.waitForURL('**/customer/login**');
    await customerSignIn(page, email, applicantPassword);
    return { email, applicantPassword };
}

async function customerSignIn(page, email, applicantPassword = password) {
    await page.goto(base + '/customer/login');
    await page.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    await fill(page, 'email', email);
    await fill(page, 'password', applicantPassword);
    await button(page, /Sign In/).first().click();
    await page.waitForURL(url => !url.pathname.endsWith('/login'));
}

async function staffSignOut(page) {
    await page.locator('#adminLogout').evaluate(form => form.submit());
    await page.waitForURL('**/admin/login');
}

const applicationRow = (page, businessName) => page.getByRole('row', { name: businessName });

const assessmentRow = (page, businessName) => page.getByRole('row').filter({ hasText: businessName });

async function openAssessmentQueue(page, notification, businessName) {
    await link(page, notification).click();
    await assessmentRow(page, businessName).getByRole('link', { name: 'Open', exact: true }).click();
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

async function showRehearsalPdf(owner, action, title, filename) {
    if (!companion.steps?.find(step => step.next.action === action)?.show_document) {
        return advance(owner, action);
    }

    const prefix = path.join(output, action + '-preview');
    execFileSync('pdftoppm', ['-r', '110', '-png', path.join(output, filename), prefix]);
    const pages = (await fs.readdir(output)).filter(file => file.startsWith(action + '-preview-') && file.endsWith('.png')).sort();
    assert.ok(pages.length > 0);
    const images = await Promise.all(pages.map(file => fs.readFile(path.join(output, file), 'base64')));
    const preview = await owner.context().newPage();
    try {
        await preview.setContent('<title>Rehearsal document preview</title><main></main>');
        await preview.evaluate(({ title, images }) => {
            document.body.style.cssText = 'background:#eef2f6;color:#10233c;font:16px system-ui;padding:20px';
            const main = document.querySelector('main');
            const heading = document.createElement('h1');
            heading.textContent = title;
            main.append(heading);
            images.forEach((image, index) => {
                const page = document.createElement('img');
                page.src = 'data:image/png;base64,' + image;
                page.alt = title + ' · page ' + (index + 1);
                page.style.cssText = 'display:block;width:min(100%,660px);margin-bottom:16px;background:white';
                main.append(page);
            });
        }, { title, images });
        await preview.locator('img').last().evaluate(image => image.decode());
        await advance(preview, action);
    } finally {
        await preview.close();
    }
}

async function publishFeeRevision(page, fixture, name, captureDirectory) {
    await page.goto(base + '/admin/permit-workflow/fees');
    await page.locator('#app[data-v-app]').waitFor({ state: 'attached' });
    await page.getByText('Import a fee draft', { exact: true }).click();
    await fill(page, 'draft_name', name);
    await fill(page, 'draft_yaml', await fs.readFile(fixture, 'utf8'));
    await advance(page, 'fee-draft', async () => {
        if (companion.mode) {
            const draft = Companion.parse(await page.locator('[name="draft_yaml"]').inputValue());
            const category = draft.skus[manifest.sku].category;
            manifest.amountMinor = Object.values(draft.categories[category].components).reduce((total, line) => total + line.minor, 0);
            assert.ok(Number.isSafeInteger(manifest.amountMinor) && manifest.amountMinor > 0, 'Enter a positive whole number of centavos in the fee YAML.');
            if (companion.mode === 'verify') {
                assert.equal(manifest.amountMinor, companion.inputs.amountMinor + (process.env.PERMIT_COMPANION_EDIT_FEE === '1' ? 2500 : 0));
            }
            amount = pesos(manifest.amountMinor);
        }
        await button(page, 'Save for preview').click();
    });
    await page.getByText('Saved for preview.', { exact: true }).waitFor({ timeout: 8000 });
    await link(page, /Review draft.*fixed-fee publication/).click();
    if (captureDirectory) await page.screenshot({ path: path.join(captureDirectory, '00c Fee schedule prepared.png') });
    if (measured) await page.getByText(/Measured fees use signed answers from/).waitFor();
    await advance(page, 'fee-publish', () => button(page, /Publish (fixed|measured)-fee revision/).click());
    const published = page.getByText(/Published fixed-fee revision #\d+\./);
    const revision = (await published.textContent()).match(/#(\d+)/)[1];
    const selection = page.locator('select[name="revision"]');
    if (handoff) {
        assert.equal(await selection.inputValue(), '');
        await page.screenshot({ path: path.join(output, 'Fee revision published before selection.png') });
    }
    await selection.selectOption(revision);
    await button(page, 'Use for new applications').evaluate(element => element.click());
    await page.getByText(`Fixed-fee revision #${revision} selected for new staff-reviewed applications.`, { exact: true }).first().waitFor();
    if (handoff) assert.equal(await selection.inputValue(), revision);
    if (captureDirectory) await page.screenshot({ path: path.join(captureDirectory, '00d Fee revision selected.png') });
}

function recordState(id) {
    return JSON.parse(execFileSync('php', [path.join(__dirname, 'blank-store-revision-proof.php'), id], {
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', DB_CONNECTION: recordingDriver, DB_URL: '', DB_DATABASE: process.env.LGU_RECORDING_DB, CACHE_STORE: 'array' },
    }));
}

async function verifyReplacementRevision(preparer, browser, id, submitApplicant) {
    const original = recordState(id);
    assert.equal(original.revision, original.selected);
    assert.deepEqual(Object.values(original.lines).map(line => line.amount_minor), [manifest.amountMinor]);

    await staff(browser, 'preparer', true, preparer);
    await publishFeeRevision(preparer, input('replacementFeeRules'), 'Riverglen replacement development fee');
    await preparer.goto(base + '/admin/permit-workflow/guide');
    await preparer.getByText('Live pilot inactive', { exact: true }).waitFor();
    await preparer.screenshot({ path: path.join(output, 'Commissioning guide after fee replacement.png') });
    await staffSignOut(preparer);

    const later = await submitApplicant('later-applicant@recording.test', 'TEST ONLY Replacement Fee Applicant', false);
    const replacement = recordState(later.id);
    assert.notEqual(replacement.revision, original.revision);
    assert.equal(replacement.revision, replacement.selected);
    assert.deepEqual(Object.values(replacement.lines).map(line => line.amount_minor), [manifest.replacementAmountMinor]);
    const retained = recordState(id);
    assert.equal(retained.hash, original.hash);
    assert.equal(retained.revision, original.revision);
    assert.deepEqual(retained.lines, original.lines);
    await later.owner.context().close();
    console.log(`PASS: Original application retained ${amount}; replacement application pinned to ${pesos(manifest.replacementAmountMinor)}.`);
    return { original, replacementApplication: later.id, replacement };
}

async function saveRecording(page, directory, name) {
    const video = page.video();
    await page.context().close();
    if (video) await fs.rename(await video.path(), path.join(directory, name + '.webm'));
}

async function verifyMeasuredInvoice({ owner, id }, scenario, directory) {
    const evidence = JSON.parse(execFileSync('php', [
        path.join(__dirname, 'measured-fee-invoice-proof.php'), id, JSON.stringify({
            ...scenario, employeeCount: manifest.employeeCount, employeeFeeMinor: manifest.employeeFeeMinor,
            activityChargesMinor: manifest.activityChargesMinor,
        }),
    ], {
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', DB_CONNECTION: recordingDriver, DB_URL: '', DB_DATABASE: process.env.LGU_RECORDING_DB, CACHE_STORE: 'array' },
    }));
    await fs.writeFile(path.join(directory, 'Evidence.json'), JSON.stringify(evidence, null, 2) + '\n');

    const orderLink = link(owner, 'View Bagisto order');
    assert.equal(new URL(await orderLink.getAttribute('href'), base).pathname.split('/').at(-1), String(evidence.order.id));
    await orderLink.click();
    await owner.getByText(paired ? 'Shared premises fee' : 'Floor-area fee', { exact: false }).first().waitFor();
    await owner.getByText('Invoices', { exact: true }).first().click();
    await owner.getByText(/Invoice #/).filter({ visible: true }).first().waitFor();
    await owner.screenshot({ path: path.join(directory, 'Bagisto invoice.png'), fullPage: true });
    console.log(`PASS: ${scenario.area} m² · ${pesos(scenario.totalMinor)} · application #${id} · paid Bagisto invoice #${evidence.invoice.id}`);
}

(async () => {
    const databasePattern = recordingDriver === 'sqlite'
        ? /^\/(?:private\/)?tmp\/lgu-sqlite-recording\.[a-zA-Z0-9]{8}\/lgu_recording_[a-f0-9]{12}\.sqlite$/
        : /^lgu_recording_[a-f0-9]{12}$/;
    assert.match(process.env.LGU_RECORDING_DB || '', databasePattern);
    assert.match(base || '', /^http:\/\/127\.0\.0\.1:\d+$/);
    const identity = await fetch(base + '/__recording_identity');
    assert.equal(await identity.text(), process.env.LGU_RECORDING_DB);
    for (const key of ['catalogueSource', 'catalogue', 'classifications', 'officeAndRoleTemplates', 'questions', 'feeRules', 'workflow', 'permitArtwork', 'permitFieldMap']) {
        await fs.access(input(key));
    }
    if (riverglen && !handoff) await fs.access(input('replacementFeeRules'));
    if (handoff) await fs.access(input('invalidWorkbook'));
    const publishedV3 = await fs.readFile(input('workflow'), 'utf8');
    assert.equal(crypto.createHash('sha256').update(publishedV3).digest('hex'), manifest.workflowSha256);
    await fs.mkdir(output, { recursive: true });
    const browserViewer = !!process.env.PERMIT_COMPANION_VIEW_SOCKET;
    const browser = await chromium.launch({
        executablePath: process.env.PERMIT_WALKTHROUGH_CHROMIUM || undefined,
        headless: companion.mode !== 'manual' || browserViewer,
        ...(browserViewer ? {} : { slowMo: measured ? 65 : 130 }),
    });
    try {
        const preparer = await staff(browser, 'preparer', true);
        await preparer.goto(base + '/admin/permit-workflow/guide');
        await preparer.getByText('Live pilot inactive', { exact: true }).waitFor();
        if (process.env.PERMIT_WALKTHROUGH_MODE === 'verify') {
            const walkthrough = preparer.getByRole('region', { name: 'New Business Permit walkthrough' });
            await walkthrough.getByRole('link', { name: 'Open New Business Permit' }).waitFor();
            if (process.env.PERMIT_WALKTHROUGH_EXPECT_HIDDEN === 'treasury') {
                assert.equal(await walkthrough.getByRole('link', { name: 'Open Treasury queue' }).count(), 0);
            }
        }
        await preparer.getByText('Import the service catalogue into Bagisto.', { exact: true }).waitFor();
        await preparer.getByText('No question revision selected.', { exact: true }).waitFor();
        await preparer.screenshot({ path: output + '/Commissioning guide before setup.png' });
        await advance(preparer, 'welcome');
        preparer.on('response', async response => {
            if (response.status() < 400 || !response.url().includes('data-transfer')) return;
            const error = await response.json().catch(() => ({}));
            console.error('IMPORT HTTP', response.status(), new URL(response.url()).pathname,
                String(error.message || '').slice(0, 400));
        });
        let publication;
        const catalogue = async () => {
            await preparer.goto(base + '/admin/catalog/products');
            await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
            await preparer.screenshot({path: output + '/00 Blank Bagisto catalogue.png'});
            await companion.preview(preparer, 'Blank Bagisto catalogue');
            const importUrl = base + '/admin/settings/data-transfer/imports/create';
            const productImport = preparer.locator('#import-type').filter({
                has: preparer.locator('option[value="products"]'),
            });
            for (let attempt = 1; attempt <= 2; attempt++) {
                const response = await preparer.goto(importUrl, {waitUntil:'domcontentloaded'});
                if (preparer.url() !== importUrl || !response?.ok()) {
                    throw new Error(`Unable to open the catalogue import form (HTTP ${response?.status() ?? 'unknown'}, path ${new URL(preparer.url()).pathname}).`);
                }
                try {
                    // Vue can mount the admin shell before the import control is ready.
                    await productImport.selectOption('products', {timeout:15000});
                    break;
                } catch (error) {
                    if (error.name !== 'TimeoutError') throw error;
                    if (attempt === 2) {
                        await preparer.screenshot({path: output + '/Catalogue import form diagnostic.png'}).catch(() => {});
                        throw new Error('The catalogue import form did not initialize after reopening it.', {cause:error});
                    }
                    console.warn('The catalogue import form did not initialize. Reopening it before uploading the workbook.');
                }
            }
            const imageSource = preparer.locator('input[name="image_source"][value="url"]');
            // The radio lives inside a wide label whose position can change
            // while the viewer captures frames. Activate the control itself.
            await imageSource.evaluate(element => element.click());
            assert.equal(await imageSource.isChecked(), true, 'The catalogue import must use image URLs.');
            await preparer.locator('input[name="file"]').setInputFiles(input('catalogue'));
            await preparer.locator('select[name="action"]').selectOption('append');
            await preparer.locator('select[name="validation_strategy"]').selectOption('stop-on-errors');
            await fill(preparer, 'allowed_errors', '0');
            await fill(preparer, 'field_separator', ',');
            await advance(preparer, 'catalogue', async () => {
                await button(preparer, 'Import').click();
                const agree = button(preparer, /^Agree$/);
                await agree.waitFor({state:'visible'});
                // Activate the confirmation on the element so viewer frames and
                // the modal transition cannot interfere with pointer delivery.
                try {
                    await Promise.all([
                        preparer.waitForURL('**/data-transfer/imports/import/*', {waitUntil:'domcontentloaded'}),
                        agree.evaluate(element => {
                            // Validation can redraw the form after the prefills.
                            const source = document.querySelector('input[name="image_source"][value="url"]');
                            if (!source?.checked) source?.click();
                            if (!source?.checked) throw new Error('The catalogue image source is unavailable.');
                            element.click();
                        }),
                    ]);
                } catch (error) {
                    await preparer.screenshot({path: output + '/Import submission diagnostic.png'}).catch(() => {});
                    const errors = await preparer.locator('form [class*="text-red"]').allTextContents();
                    throw new Error(`Catalogue import did not advance from ${new URL(preparer.url()).pathname}: ${errors.map(message => message.trim()).filter(Boolean).join(' | ')}`, {cause:error});
                }
            });
            try { await preparer.getByText('Congratulations! Your import was successful.').waitFor({timeout:60000}); } catch(e) { await preparer.screenshot({path:output + '/Import diagnostic.png'}); throw new Error(preparer.url() + '\n' + (await preparer.locator('body').innerText()).slice(0,5000), {cause:e}); }
            await preparer.screenshot({path: output + '/00b Product catalogue imported.png'});
            await companion.preview(preparer, 'Catalogue import completed');
        };
        const starters = async () => {
            await preparer.goto(base + '/admin/permit-workflow/starters');
            await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
            await fill(preparer, 'municipality', municipality);
            await button(preparer, 'Preview starter import').click();
            await advance(preparer, 'starter-roles', () => button(preparer, 'Confirm starter import').click());
            await preparer.waitForLoadState();
            await preparer.screenshot({path: output + '/00bb Starter offices and roles.png'});
            await companion.preview(preparer, 'Starter offices and roles imported');
        };
        const classifications = async () => {
            if (handoff) {
                await preparer.goto(base + '/admin/permit-workflow/guide');
                await link(preparer, 'Lines of Business').click();
                await preparer.locator('[name="workbook"]').setInputFiles(input('invalidWorkbook'));
                await button(preparer, 'Preview workbook').click();
                await preparer.getByRole('alert').getByText(/Row 2 .*status/).waitFor();
                await preparer.getByText('No classifications have been added.', { exact: true }).waitFor();
                assert.equal(await button(preparer, 'Apply reviewed import').count(), 0);
                await preparer.screenshot({ path: output + '/Invalid workbook rejected.png' });
            } else {
                await preparer.goto(base + '/admin/permit-workflow/lines-of-business');
            }
            await preparer.locator('[name="workbook"]').setInputFiles(input('classifications'));
            await button(preparer, 'Preview workbook').click();
            await preparer.getByRole('heading', {name:'Review proposed changes'}).waitFor();
            const alreadySeeded = process.env.PERMIT_RECORDING_FRESH_BOOTSTRAP === '1'
                ? ['MAYOR-EGG-DEALER', 'MAYOR-FRESH-FISH-RETAILER'] : [];
            const importTable = preparer.getByRole('table').filter({ has: preparer.getByRole('columnheader', { name: 'Workbook name' }) });
            assert.equal(await importTable.getByRole('cell', {name:'Create',exact:true}).count(), manifest.classificationCount - alreadySeeded.length);
            for (const code of alreadySeeded) {
                const row = importTable.getByRole('row').filter({ has: preparer.getByRole('cell', { name: code, exact: true }) });
                assert.equal(await row.getByRole('cell', { name: 'Create', exact: true }).count(), 0);
                assert.equal(await row.count(), 1);
            }
            await preparer.screenshot({path:output + '/00bc Classification import preview.png'});
            await advance(preparer, 'classifications', () => button(preparer, 'Apply reviewed import').click());
            await preparer.getByText('Reviewed classifications imported.', {exact:true}).waitFor();
        };
        const workflow = async () => {
            publication = await publishWorkflow(preparer, base, 'Staff review · Ipil rehearsal', 'staff_permit', 2, output, () => publishedV3.replaceAll('\r\n', '\n'), municipality, advance);
        };
        const fees = async () => {
            if (!measured) await publishFeeRevision(preparer, input('feeRules'), municipality + ' · Micro industry', output);
        };
        const template = async () => {
            await preparer.goto(base + '/admin/permit-workflow/templates');
            await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
            const artwork = input(companion.assets('template').artwork ?? 'permitArtwork');
            const imageArtwork = /\.(png|jpe?g)$/i.test(artwork);
            if (!imageArtwork && (riverglen || artwork !== path.resolve(__dirname, '../../resources/reference/permit-designs/ipil-reference-artwork.pdf'))) {
                await preparer.locator('#permit-template-name').fill(templateName);
                await preparer.locator('#permit-template-background').setInputFiles(artwork);
                await button(preparer, 'Save draft').click();
            } else {
                if (imageArtwork) {
                    await preparer.locator('#ipil-artwork-preview').click();
                    await preparer.locator('#ipil-template-image').setInputFiles(artwork);
                    await preparer.locator('#ipil-artwork-preview img[src^="blob:"]').waitFor();
                    await preparer.keyboard.press('Escape');
                }
                await preparer.locator('#ipil-signature-preview').click();
                await preparer.locator('#ipil-merge-preview[open]').waitFor();
                const signature = companion.assets('template').signature;
                if (signature) {
                    await preparer.locator('#ipil-signature-image').setInputFiles(input(signature));
                    await preparer.locator('#ipil-signature-preview img[src^="blob:"]').waitFor();
                }
                await preparer.screenshot({path: output + '/01aa Synthetic signature preview.png'});
                await preparer.keyboard.press('Escape');
                if (signature || imageArtwork) {
                    await button(preparer, 'Merge and preview PDF').click();
                    await preparer.locator('#ipil-merge-preview[open] iframe[src^="blob:"]').waitFor();
                    await preparer.screenshot({ path: output + '/01ab Specimen with scripted artwork and signature.png' });
                    await preparer.keyboard.press('Escape');
                }
                await preparer.getByText('View field map', {exact:false}).first().click();
                await preparer.locator('#ipil-layout-name').fill(templateName);
                await button(preparer, 'Save layout as draft').click();
            }
            const templateRow = preparer.getByRole('row').filter({ hasText: templateName });
            if (handoff) {
                await templateRow.getByRole('cell', { name: 'Draft', exact: true }).waitFor();
                await preparer.getByText('Issuance uses the built-in permit layout.', { exact: true }).waitFor();
                await preparer.screenshot({ path: path.join(output, 'Permit template draft.png') });
            }
            const specimen = link(preparer, /Open specimen PDF/).first();
            try {
                await specimen.waitFor({ timeout: 10000 });
            } catch (error) {
                const notices = await preparer.getByRole('alert').allTextContents();
                throw new Error('Permit template draft did not appear: ' + notices.join(' '), { cause: error });
            }
            const preview = await preparer.context().request.get(new URL(await specimen.getAttribute('href'), base).href);
            assert.equal(preview.status(), 200);
            await fs.writeFile(path.join(output, riverglen ? 'Riverglen template specimen.pdf' : 'Ipil design specimen.pdf'), await preview.body());
            await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
            await preparer.locator('[name="reviewed"]').check();
            await advance(preparer, 'template', () => button(preparer, /^Publish$/).click());
            if (handoff) {
                await templateRow.getByRole('cell', { name: 'Published', exact: true }).waitFor();
                await preparer.getByText('Issuance uses the built-in permit layout.', { exact: true }).waitFor();
                await preparer.screenshot({ path: path.join(output, 'Permit template published before selection.png') });
            }
            await button(preparer, /Use for issuance/).click();
            if (handoff) await templateRow.getByRole('cell', { name: 'Selected', exact: true }).waitFor();
            await preparer.getByText('Template selected for new permit issuance.').waitFor();
            await preparer.getByText(/Version #\d+ is selected for issuance/).waitFor();
            await preparer.screenshot({path: output + '/01a Permit template commissioned.png'});
        };
        const questions = async () => {
            await preparer.goto(base + '/admin/permit-workflow/questions');
            await preparer.locator('[name="workbook"]').setInputFiles(input('questions'));
            await fill(preparer, 'name', 'Staff recording questions');
            await button(preparer, 'Import as draft').click();
            await preparer.locator('#app[data-v-app]').waitFor({state:'attached'});
            const questionRow = preparer.getByRole('listitem').filter({ hasText: 'Staff recording questions' });
            if (handoff) await questionRow.getByText('Draft', { exact: true }).waitFor();
            await preparer.locator('[name="reviewed"]').check();
            await preparer.screenshot({ path: output + '/01b Review imported application questions.png' });
            await advance(preparer, 'questions', () => button(preparer, 'Publish question revision').click());
            if (handoff) {
                await questionRow.getByText('Published', { exact: true }).waitFor();
                await preparer.getByText('Choose a published revision to display questions on the storefront.', { exact: true }).waitFor();
                await preparer.screenshot({ path: path.join(output, 'Questions published before selection.png') });
            }
            try { await button(preparer, 'Use on storefront').click({timeout:7000}); } catch (e) { throw new Error((await preparer.locator('main').first().innerText().catch(() => preparer.locator('body').innerText())).slice(0,3000), { cause:e }); }

            await preparer.getByText('Selected for the storefront.', {exact:true}).waitFor();
            if (handoff) await questionRow.getByText('Selected', { exact: true }).waitFor();
        };
        await companion.commission({
            catalogue, 'starter-roles': starters, classifications, workflow,
            'fee-draft': fees, 'fee-publish': fees, template, questions,
        });
        if (measured) await publishFeeRevision(preparer, input('feeRules'), municipality + ' · Micro industry', output);
        await preparer.goto(base + '/admin/permit-workflow');
        await preparer.locator('select[name="default[mode]"]').selectOption('multiple_officers');
        await preparer.locator('select[name="default[definition_id]"]').selectOption(String(publication.definition));
        await button(preparer, 'Review workflow settings').click();
        await link(preparer, 'Open commissioning guide').click();
        await preparer.getByRole('columnheader', { name: 'After publishing' }).waitFor();
        if (handoff) await preparer.getByRole('cell', { name: 'No selection', exact: true }).waitFor();
        await preparer.getByRole('cell', { name: /Multiple officers · staff_permit v3/ }).waitFor();
        await preparer.getByText(/Question revision #\d+ is selected/).waitFor();
        await preparer.getByText(/Fixed-fee revision #\d+ is selected/).waitFor();
        const selectedInputs = preparer.getByRole('heading', { name: 'Selected revisions and template', exact: true })
            .locator('xpath=../..');
        await selectedInputs.getByText(templateName + ' · Version #', { exact: false }).waitFor();
        await preparer.getByText('Live pilot inactive', { exact: true }).waitFor();
        await preparer.screenshot({ path: output + '/Commissioning guide before publishing.png' });
        await companion.preview(preparer, 'Review the selected workflow, fee revision, and template');
        await link(preparer, 'Open workflow review').click();
        await advance(preparer, 'staffing', () => button(preparer, 'Publish for new applications').click());
        await status(preparer, /settings published for new applications/);
        await preparer.screenshot({ path: output + '/01 Published workflow.png' });
        if (handoff) {
            await link(preparer, 'Open commissioning guide').click();
            await preparer.getByText('Showing the published staffing settings.', { exact: true }).waitFor();
            assert.equal(await preparer.getByRole('columnheader', { name: 'After publishing' }).count(), 0);
            await preparer.getByText('Live pilot inactive', { exact: true }).waitFor();
            await preparer.screenshot({ path: path.join(output, 'Commissioning guide published.png') });
            const video = preparer.video();
            await preparer.context().close();
            await fs.rename(await video.path(), path.join(output, 'Operator handoff.webm'));
            console.log(`PASS: Invalid workbook blocked without writes; corrected workbook imported ${manifest.classificationCount} rows; draft, published and selected states verified.`);
            console.log('Operator handoff evidence: ' + output);
            return;
        }
        await staffSignOut(preparer);

        async function submitApplicant(email, businessName, record, area = null, captureDirectory = output) {
            const owner = await openPage(browser, record);
            await owner.goto(base);
            await companion.preview(owner, 'Municipal services storefront');
            await advance(owner, 'service', () => link(owner, 'New Business Permit').click());
            await owner.locator('#app[data-v-app]').waitFor({ state: 'attached' });
            const choices = owner.locator('input[name="classifications[]"]');
            assert.equal(await choices.count(), paired ? selectedActivities.length : manifest.classificationCount);
            for (const sku of selectedActivities) {
                await choices.and(owner.locator(`input[value="${sku}"]`)).check();
            }
            await button(owner, 'Continue to questions').click();
            await owner.locator('#app[data-v-app]').waitFor({ state: 'attached' });
            await fill(owner, 'answers[employee_count]', String(manifest.employeeCount ?? companion.sample('answers').employee_count ?? companion.prefills?.employee_count ?? '3'));
            if (area) {
                assert.equal(await owner.locator('[name="answers[employee_count]"]').count(), 1);
                assert.equal(await owner.locator('[name="answers[floor_area_m2]"]').count(), 1);
                await fill(owner, 'answers[floor_area_m2]', area);
            }
            if (record) await owner.screenshot({ path: captureDirectory + '/02 Browse a permit classification.png' });
            await advance(owner, 'answers', () => button(owner, /Continue application/).click());
            await owner.waitForURL('**/customer/login**');
            const account = await customer(owner, email, true);
            await owner.waitForURL('**/business-permits');
            await link(owner, /Untitled application/).first().click();
            await owner.locator('#app[data-v-app]').waitFor({state:'attached'});
            for (const [field, value] of Object.entries({
                business_name: businessName, owner_name: 'Scenario Applicant',
                business_address: 'TEST ADDRESS', nature_of_business: 'Small-scale food manufacturing', contact_number: '0000000000',
                ...companion.prefills?.application,
                ...companion.sample('application'),
            })) await fill(owner, field, value);
            const id = owner.url().match(/business-permits\/(\d+)\/edit/)[1];
            const application = owner.url();
            if (record) await owner.screenshot({ path: captureDirectory + '/03 Complete application details.png' });
            await advance(owner, 'application', async () => {
                businessName = await owner.locator('[name="business_name"]').inputValue();
                await button(owner, /Save draft/).click();
            });
            await owner.getByText(/Your draft has been saved/).waitFor();
            await button(owner, /Review and sign/).click();
            if (companion.mode) {
                const uploads = Object.entries(companion.assets('documents'));
                for (const [field, fixture] of uploads) {
                    const upload = owner.locator('#permit-document-' + field);
                    assert.equal(await upload.evaluate(element => element.validity.valueMissing), true);
                    await upload.setInputFiles(input(fixture));
                    assert.equal(await upload.evaluate(element => element.files[0]?.name), path.basename(input(fixture)));
                }
                await owner.locator('#permit-supporting-documents').scrollIntoViewIfNeeded();
                await advance(owner, 'documents');
            }
            await owner.locator('[name="undertaking"]').check();
            const canvas = owner.locator('#permit-signature');
            await canvas.scrollIntoViewIfNeeded();
            const box = await canvas.boundingBox();
            await owner.mouse.move(box.x + 30, box.y + 35);
            await owner.mouse.down();
            await owner.mouse.move(box.x + 75, box.y + 65, { steps: 6 });
            await owner.mouse.move(box.x + 130, box.y + 30, { steps: 8 });
            await owner.mouse.up();
            if (record) await owner.screenshot({ path: captureDirectory + '/03b Sign the paper application.png' });
            await advance(owner, 'submit', () => button(owner, /Sign and submit/).click());
            await status(owner, 'Your application has been submitted for review.');
            await companion.preview(owner, 'Application submitted for staff review');
            if (record) await owner.screenshot({ path: captureDirectory + '/04 Application submitted.png' });
            await owner.goto(base + '/business-permits');
            await button(owner, 'Sign out').click();
            await owner.waitForURL(url => !url.pathname.startsWith('/business-permits'));
            return { owner, id, application, ...account, businessName };
        }

        async function reviewAndPay({ owner, id, email, applicantPassword, businessName }, totalMinor, captureDirectory, area = null) {
            const amount = pesos(totalMinor);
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
            const submitted = await state();
            assert.deepEqual(submitted.tasks, []);
            if (companion.mode) {
                const hashes = {};
                for (const [field, fixture] of Object.entries(companion.assets('documents'))) {
                    hashes[field] = crypto.createHash('sha256').update(await fs.readFile(input(fixture))).digest('hex');
                }
                assert.deepEqual(submitted.documents, hashes);
                console.log('PASS: Both sample supporting PDFs were saved with the signed application.');
            }
            await staff(browser, 'preparer', true, preparer);
            await preparer.screenshot({path: captureDirectory + '/04b Review notification.png'});
            await advance(preparer, 'review-notice');
            await link(preparer, /Applications awaiting review/).click();
            await assessmentRow(preparer, businessName).getByRole('link', {name:'Review', exact:true}).click();
            if (companion.mode) {
                await preparer.getByText('Sample business registration', { exact: true }).waitFor();
                await preparer.getByText('Sample proof of premises', { exact: true }).waitFor();
            }
            await button(preparer, 'Start review').click();
            await advance(preparer, 'review', () => button(preparer, 'Complete review').click());
            await status(preparer, 'Application status updated.');
            assert.deepEqual((await state()).tasks, ['review']);

            await preparer.goto(base + '/admin/permit-assessments');
            await assessmentRow(preparer, businessName).getByRole('button', { name: 'Start assessment' }).click();
            await preparer.getByText(`Draft total: ${amount}`, { exact: false }).waitFor();
            if (area) await preparer.getByText(area + ' m²', { exact: true }).waitFor();
            for (const [label, group] of Object.entries(companion.prefills?.assessment_receipt_groups ?? {})) {
                const field = preparer.getByRole('textbox', { name: 'Receipt group for ' + label });
                await field.fill(group);
                const form = field.locator('xpath=ancestor::form');
                const destination = await form.getAttribute('action');
                const [saved] = await Promise.all([
                    preparer.waitForResponse(response => response.url() === destination && response.request().method() === 'POST'),
                    button(form, 'Save group').click(),
                ]);
                assert.equal(saved.status(), 302);
                await field.and(preparer.locator('[value=' + JSON.stringify(group) + ']')).waitFor();
            }
            await advance(preparer, 'assessment', () => button(preparer, 'Submit and lock').click());
            await preparer.getByText('Submitted for verification', { exact: false }).first().waitFor();
            await preparer.screenshot({ path: captureDirectory + '/05 Assessment prepared.png' });
            await staffSignOut(preparer);

            const verifier = await staff(browser, 'verifier', true);
            await verifier.screenshot({path: captureDirectory + '/05b Verification notification.png'});
            await advance(verifier, 'verification-notice');
            await openAssessmentQueue(verifier, /Assessments awaiting verification/, businessName);
            await advance(verifier, 'verification', () => button(verifier, 'Verify snapshot').click());
            await verifier.getByText(/Verified · Awaiting approval/).waitFor();
            await verifier.screenshot({ path: captureDirectory + '/06 Independent verification.png' });
            assert.equal(await button(verifier, 'Prepare payment request').count(), 0);
            await staffSignOut(verifier);
            const approver = await staff(browser, 'approver', true);
            await approver.screenshot({path: captureDirectory + '/06b Approval notification.png'});
            await advance(approver, 'approval-notice');
            await openAssessmentQueue(approver, /Assessments awaiting approval/, businessName);
            await advance(approver, 'approval', () => button(approver, 'Approve assessment').click());
            await approver.getByText(/Approved assessment/).first().waitFor();
            await approver.screenshot({ path: captureDirectory + '/07 Independent approval.png' });
            const assessed = await state();
            assert.deepEqual(assessed.tasks, ['review', 'draft_assessment', 'verify', 'approve']);
            assert.equal(new Set([assessed.workflow.prepared_by, assessed.workflow.verified_by, assessed.workflow.approved_by]).size, 3);

            await advance(approver, 'payment-request', () => button(approver, 'Prepare payment request').click());
            await status(approver, /Payment request prepared/);
            await staffSignOut(approver);
            await customerSignIn(owner, email, applicantPassword);
            await inbox(owner, 1);
            await owner.screenshot({path: captureDirectory + '/07b Inbox assessment ready.png'});
            await advance(owner, 'assessment-notice');
            const inboxOpen = await button(owner, 'Open assessment').locator('xpath=ancestor::form').getAttribute('action');
            await button(owner, 'Open assessment').click();
            await owner.locator('.civic-fee-card__amount').getByText(amount, { exact: true }).waitFor();
            await advance(owner, 'qr', () => button(owner, /Generate QR Ph/).click());
            const revealPaymentQr = Boolean(companion.steps?.find(step => step.next.action === 'payment')?.show_document);
            await waitForPaymentQr(owner, { reveal: revealPaymentQr });
            await owner.screenshot({ path: captureDirectory + '/08 Simulated QR Ph.png' });
            await advance(owner, 'payment', () => button(owner, /Check payment status/).click());
            await owner.getByText('Payment confirmed by the provider', { exact: false }).waitFor();

            return { state, approver, verifier, inboxOpen };
        }

        if (measured) {
            for (const scenario of manifest.cases) {
                const directory = path.join(output, scenario.area);
                await fs.mkdir(directory);
                const email = `applicant-${scenario.area}@recording.test`;
                const businessName = `TEST ONLY Staff-reviewed Permit · ${scenario.area}`;
                const applicant = await submitApplicant(email, businessName, true, scenario.area, directory);
                const { verifier, approver } = await reviewAndPay(applicant, scenario.totalMinor, directory, scenario.area);
                await verifyMeasuredInvoice(applicant, scenario, directory);
                await saveRecording(applicant.owner, directory, 'Applicant walkthrough');
                await saveRecording(verifier, directory, 'Verification officer');
                await saveRecording(approver, directory, 'Approval officer');
            }
            await saveRecording(preparer, output, 'Staff walkthrough');
            console.log('Measured-fee evidence: ' + output);
            return;
        }

        const email = 'applicant@recording.test';
        const businessName = 'TEST ONLY Staff-reviewed Permit';
        const applicant = await submitApplicant(email, businessName, true);
        const { owner, id, application } = applicant;
        const revisionProof = riverglen ? await verifyReplacementRevision(preparer, browser, id, submitApplicant) : null;
        const { state, approver, verifier, inboxOpen } = await reviewAndPay(applicant, manifest.amountMinor, output);
        const invoiceProof=execFileSync('php',[path.join(__dirname, 'blank-store-invoice-proof.php'), id, String(manifest.amountMinor)],{
            encoding:'utf8',env:{...process.env,APP_ENV:'testing',DB_CONNECTION:recordingDriver,DB_URL:'',DB_DATABASE:process.env.LGU_RECORDING_DB,CACHE_STORE:'array'}
        });
        console.log(invoiceProof.trim());
        if (companion.mode) {
            const paymentUrl = owner.url();
            await link(owner, 'View Bagisto order').click();
            await owner.getByText('Invoices', { exact: true }).first().click();
            await owner.getByText(/Invoice #/).filter({ visible: true }).first().waitFor();
            await owner.screenshot({ path: path.join(output, '08b Bagisto invoice.png') });
            await advance(owner, 'invoice', () => owner.goto(paymentUrl));
        }

        await staff(browser, 'preparer', true, preparer);
        await preparer.goto(base + '/admin/permit-treasury');
        await preparer.getByRole('row', { name: applicant.businessName }).getByRole('link', { name: 'View', exact: true }).click();
        await advance(preparer, 'collection', () => button(preparer, 'Record collection').click());
        const today = new Date().toISOString().slice(0, 10);
        let receiptNumber = companion.sample('receipt').receipt_number ?? companion.prefills?.receipt_number ?? 'TEST-OR-MICRO';
        const receiptGroups = Object.entries(companion.prefills?.receipt_numbers ?? { general: receiptNumber });
        const recordedNumbers = [];
        for (const [group, number] of receiptGroups) {
            if (recordingDriver === 'pgsql') {
                const retryProof = execFileSync('php', [path.join(__dirname, 'postgres-receipt-retries.php'), id, number, today], {
                    encoding: 'utf8',
                    env: { ...process.env, APP_ENV: 'testing', DB_CONNECTION: recordingDriver, DB_URL: '', DB_DATABASE: process.env.LGU_RECORDING_DB, CACHE_STORE: 'array' },
                });
                console.log(retryProof.trim());
                await preparer.reload();
            } else {
                await preparer.locator('#app[data-v-app]').waitFor({ state: 'attached' });
                const receiptForm = preparer.locator('form').filter({has:preparer.locator('[name="receipt_group"][value="' + group + '"]')});
                await fill(receiptForm, 'receipt_number', number);
                await fill(receiptForm, 'receipt_date', today);
                const recordReceipt = async () => {
                    receiptNumber = await receiptForm.locator('[name="receipt_number"]').inputValue();
                    assert.ok(receiptNumber.trim(), 'The receipt number is required.');
                    await button(receiptForm, 'Record receipt details').click();
                };
                if (recordedNumbers.length === 0) await advance(preparer, 'receipt', recordReceipt);
                else await recordReceipt();
            }
            await preparer.getByText('Receipt ' + receiptNumber, {exact:false}).waitFor();
            recordedNumbers.push(receiptNumber);
        }
        await preparer.screenshot({ path: output + '/09 Treasury records official receipt.png' });
        const receipted = await state();
        assert.equal(Number(receipted.workflow.provider_collected_minor), manifest.amountMinor);
        assert.ok(recordedNumbers.includes(receipted.workflow.receipt_number));
        assert.equal(receipted.workflow.completed_at, null);
        assert.deepEqual(receipted.tasks, ['review', 'draft_assessment', 'verify', 'approve', 'payment', 'collection', 'receipt']);

        await owner.goto(application);
        await owner.getByText('Waiting for municipal authorization.', { exact: true }).waitFor();
        await owner.screenshot({ path: output + '/10 Receipt available before permit.png' });
        await companion.preview(owner, 'Official receipt available while the permit is pending');
        await inbox(owner, 1);
        await owner.screenshot({path:output + '/10b Inbox receipt available.png'});
        const downloadReceipt = () => download(owner, 'Download official receipt', 'Staff workflow receipt.pdf', 'button');
        if (companion.steps?.find(step => step.next.action === 'receipt-download')?.show_document) {
            await downloadReceipt();
            await showRehearsalPdf(owner, 'receipt-download', 'Official receipts', 'Staff workflow receipt.pdf');
        } else {
            await advance(owner, 'receipt-download', downloadReceipt);
        }
        await owner.reload();
        await owner.getByText('0 unread updates', {exact:true}).waitFor();
        const receipt = { url: base + '/business-permits/' + id + '/receipt' };

        assert.equal(await link(owner, 'Download permit PDF').count(), 0);

        await preparer.goto(base + '/admin/permit-release');
        await applicationRow(preparer, applicant.businessName).getByRole('link', { name: 'View', exact: true }).click();
        await preparer.locator('#app[data-v-app]').waitFor({ state: 'attached' });
        await fill(preparer, 'authorization_reference', companion.prefills?.authorization_reference ?? 'TEST-STAFF-APPROVAL');
        await preparer.locator('[name="requirements_confirmed"]').check();
        await advance(preparer, 'authorization', () => button(preparer, 'Record authorization').click());
        try {
            await status(preparer, 'Permit authorization recorded.');
        } catch (error) {
            await preparer.screenshot({ path: output + '/Authorization diagnostic.png' });
            throw new Error((await preparer.getByRole('alert').allTextContents()).join(' ') || error.message, { cause: error });
        }
        await preparer.locator('#app[data-v-app]').waitFor({ state: 'attached' });
        await owner.goto(application);
        await owner.getByText('Waiting for the permitting office to issue the permit.', { exact: true }).waitFor();
        for (const [field, value] of Object.entries({
            permit_number: companion.prefills?.permit_number ?? 'TEST-STAFF-PERMIT', municipality: manifest.municipalityName || 'TEST ONLY',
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
        let permitNumber;
        await advance(preparer, 'issue', async () => {
            permitNumber = await preparer.locator('[name="permit_number"]').inputValue();
            const [issueResponse] = await Promise.all([
                preparer.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith('/issue'), { timeout: 10000 }),
                issue.click(),
            ]);
            assert.equal(issueResponse.status(), 302, await issueResponse.text().catch(() => ''));
        });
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
        await advance(preparer, 'release', () => button(preparer, 'Record release').click());
        await status(preparer, 'Permit release recorded.');
        await link(preparer, /View public verification/).click();
        await preparer.getByText('Permit number: ' + permitNumber, { exact: false }).waitFor();
        await preparer.screenshot({ path: output + '/11 Public verification.png' });
        await companion.preview(preparer, 'Public permit verification');
        const released = await state();
        assert.ok(released.workflow.completed_at && released.workflow.released_at);
        assert.deepEqual(released.tasks, ['review', 'draft_assessment', 'verify', 'approve', 'payment', 'collection', 'receipt', 'authorization', 'issue', 'release']);
        await fs.writeFile(output + '/Staff permit v3.yaml', released.workflow.definition);

        await owner.reload();
        await owner.screenshot({ path: output + '/12 Permit available in account.png' });
        await inbox(owner, 1);
        await owner.screenshot({path:output + '/12b Inbox permit released.png'});
        let opened;
        const openPermit = async () => {
            [opened] = await Promise.all([
                owner.waitForResponse(response => response.request().method() === 'POST' && response.url().includes('/business-permits/inbox/permit/')),
                button(owner, 'Open business permit').click(),
            ]);
        };
        const previewPermit = companion.steps?.find(step => step.next.action === 'permit-download')?.show_document;
        if (previewPermit) await openPermit();
        else await advance(owner, 'permit-download', openPermit);
        assert.equal(opened.status(), 302);
        const permit = { url: new URL(await opened.headerValue('location'), base).href };
        const issuedPdf = await owner.context().request.get(permit.url);
        assert.equal(issuedPdf.status(), 200);
        const permitBytes = await issuedPdf.body();
        assert.equal(permitBytes.subarray(0, 5).toString(), '%PDF-');
        const issuedPath = output + '/Staff workflow permit.pdf';
        await fs.writeFile(issuedPath, permitBytes);
        if (previewPermit) await showRehearsalPdf(owner, 'permit-download', 'Issued business permit', 'Staff workflow permit.pdf');
        const issuedText = execFileSync('pdftotext', ['-layout', issuedPath, '-'], {encoding:'utf8'});
        const receiptText = execFileSync('pdftotext', ['-layout', output + '/Staff workflow receipt.pdf', '-'], {encoding:'utf8'});
        const receiptAmounts = [...receiptText.matchAll(/PHP (\d+\.\d{2})/g)].map(match => Math.round(Number(match[1]) * 100));
        assert.equal(receiptAmounts.length, recordedNumbers.length);
        assert.equal(receiptAmounts.reduce((sum, amount) => sum + amount, 0), manifest.amountMinor);
        if (revisionProof) {
            assert.ok(issuedText.includes(manifest.templateMarker));
            const finalPin = recordState(id);
            assert.equal(finalPin.hash, revisionProof.original.hash);
            assert.equal(finalPin.revision, revisionProof.original.revision);
            assert.equal(finalPin.template.background_hash, crypto.createHash('sha256').update(await fs.readFile(input('permitArtwork'))).digest('hex'));
            await fs.writeFile(path.join(output, 'Revision and template proof.json'), JSON.stringify({ application: id, ...revisionProof, finalPin }, null, 2) + '\n');
        } else {
            assert.match(issuedText, /Owner or operator/);
        }
        for (const number of recordedNumbers) {
            assert.ok(issuedText.includes(number));
            assert.ok(receiptText.includes(number));
        }
        execFileSync('pdftoppm', ['-r','220','-png','-f','1','-l','1','-singlefile',issuedPath,output + '/Permit QR check']);
        const { width, height, data } = require('pngjs').PNG.sync.read(await fs.readFile(output + '/Permit QR check.png'));
        const qr = require('jsqr')(new Uint8ClampedArray(data), width, height)?.data;
        const verification = new URL(qr);
        assert.equal(verification.origin, base);
        assert.match(verification.pathname, /^\/permits\/verify\/[a-f0-9]{32}$/);
        const anonymous = await openPage(browser);
        await anonymous.goto(qr);
        await anonymous.getByText('Permit number: ' + permitNumber, { exact: false }).waitFor();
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

        if (process.env.PERMIT_WALKTHROUGH_MODE === 'verify') {
            await preparer.goto(base + '/admin/permit-workflow/guide');
            const walkthrough = preparer.getByRole('region', { name: 'New Business Permit walkthrough' });
            await walkthrough.getByText(/Current stage Permit released/).waitFor();
            await preparer.getByText('Live pilot inactive', { exact: true }).waitFor();
            await preparer.screenshot({ path: output + '/14 Guided walkthrough completed.png' });
        }

        for (const [page, name] of [[owner, 'Applicant walkthrough'], [preparer, 'Staff walkthrough'], [verifier, 'Verification officer'], [approver, 'Approval officer']]) {
            await saveRecording(page, output, name);
        }
        console.log('PASS: The Admin-published staff YAML ID and hash matched from application review through permit release.');
        console.log(`PASS: Three independent assessment actors, ${amount} confirmed, receipt and permit downloads, public verification, and cross-account denial.`);
        if (!hosted) {
            console.log('VIDEO=' + output + '/Applicant walkthrough.webm');
            console.log('Recordings, published YAML and test PDFs saved in ' + output);
        }
        if (companion.mode) {
            const guide = await staff(browser, 'preparer');
            await guide.goto(base + '/admin/permit-workflow/guide');
            await advance(guide, 'finished');
            companion.complete();
        }
    } finally {
        companion.browserView?.close();
        await browser.close();
    }
})().catch(error => { if (!(error instanceof Companion.Restart)) console.error(error); process.exitCode = error instanceof Companion.Restart ? 75 : 1; });
