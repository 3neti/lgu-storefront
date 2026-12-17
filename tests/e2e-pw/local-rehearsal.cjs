const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');

const base = 'http://lgu.test';
const modes = ['self-service', 'office', 'staff'];
const selected = process.argv[2] || 'all';
const root = path.resolve(__dirname, '../..');
const ipil = process.argv[3] === '--ipil-v3';

if (process.argv.length > 4 || (process.argv[3] && (!ipil || selected !== 'staff')) || !['all', ...modes].includes(selected)) {
    console.error('Usage: node tests/e2e-pw/local-rehearsal.cjs [all|self-service|office|staff]');
    console.error('       node tests/e2e-pw/local-rehearsal.cjs staff --ipil-v3');
    process.exit(1);
}

const directory = process.env.PERMIT_RECORDING_DIR || os.tmpdir();
fs.mkdirSync(directory, { recursive: true });
const output = fs.mkdtempSync(path.join(directory, 'lgu-local-rehearsal-'));
let cleanup;

for (const [signal, code] of [['SIGINT', 130], ['SIGTERM', 143]]) {
    process.once(signal, () => {
        try {
            if (cleanup) cleanup();
        } catch (error) {
            console.error(error.message);
        }
        process.exit(code);
    });
}

async function downloadPdf(page, label, destination) {
    const [download] = await Promise.all([
        page.waitForEvent('download'),
        page.getByRole('link', { name: label, exact: true }).click(),
    ]);
    const bytes = fs.readFileSync(await download.path());
    assert.equal(bytes.subarray(0, 5).toString(), '%PDF-');
    await download.saveAs(destination);
    return crypto.createHash('sha256').update(bytes).digest('hex');
}

async function rehearse(mode) {
    const token = crypto.randomBytes(12).toString('hex');
    const password = crypto.randomBytes(24).toString('hex');
    const directory = path.join(output, mode);
    fs.mkdirSync(directory);

    const advance = (action, application) => JSON.parse(execFileSync('php', [
        path.join(__dirname, 'local-rehearsal-state.php'), mode, action, ...(application ? [application] : []),
    ], {
        cwd: root, encoding: 'utf8',
        env: { ...process.env, LGU_REHEARSAL_TOKEN: token, LGU_REHEARSAL_PASSWORD: password, LGU_REHEARSAL_IPIL_V3: ipil ? '1' : '0' },
    }));

    let browser;
    let context;
    let page;
    let failure;
    cleanup = () => {
        assert.deepEqual(advance('stop'), { inactive: true }, 'A separate pilot is active; it was left untouched.');
        cleanup = undefined;
        console.log(mode + ': pilot inactive.');
    };

    try {
        const { email } = advance('start');
        browser = await chromium.launch();
        context = await browser.newContext({
            acceptDownloads: true, viewport: { width: 1280, height: 820 },
            recordVideo: { dir: directory, size: { width: 1280, height: 820 } },
        });
        await context.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
        page = await context.newPage();
        const fill = (name, value) => page.locator(`[name="${name}"]`).fill(value);
        const button = name => page.getByRole('button', { name });
        const meaningfullyLoaded = () => page.locator('#app[data-v-app]').waitFor({ state: 'attached' });

        await page.goto(base + '/customer/login');
        await meaningfullyLoaded();
        await fill('email', email);
        await fill('password', password);
        await button(/Sign In/).first().click();
        await page.waitForURL(url => !url.pathname.endsWith('/login'));
        const sku = mode === 'office' ? 'MAYOR-MANUFACTURER-2' : 'MAYOR-MANUFACTURER-1';
        await page.goto(base + '/business-permits/new?fee=' + sku);
        await meaningfullyLoaded();
        for (const [name, value] of Object.entries({
            business_name: 'TEST ONLY Local Permit Rehearsal', owner_name: 'TEST Only Permit Rehearsal',
            business_address: 'TEST ADDRESS', nature_of_business: 'Synthetic ' + mode + ' example',
            contact_number: '0000000000',
        })) await fill(name, value);
        await button(/Save draft/).click();
        await page.waitForURL('**/business-permits/*/edit');
        const applicationUrl = page.url();
        const application = new URL(applicationUrl).pathname.split('/').at(-2);
        assert.match(application, /^[1-9][0-9]*$/);
        await meaningfullyLoaded();

        if (mode === 'office') {
            await page.getByRole('radio', { name: 'Yes', exact: true }).check();
        }
        await button(/Submit for review/).click();

        if (mode === 'self-service') {
            await page.waitForURL('**/permit-payments/*');
        } else {
            await page.getByRole('status').getByText('Your application has been submitted for review.').waitFor();
            await advance('review', application);
            await page.reload();
            if (mode === 'office') {
                await page.getByText(/Waiting for .* to complete the site visit/).waitFor();
            }
            assert.equal(await page.getByRole('link', { name: /Review assessment and payment/ }).count(), 0);
            advance('assess', application);
            await page.reload();
            await page.getByRole('link', { name: /Review assessment and payment/ }).click();
        }

        await page.getByText('Development simulation. No money will be collected.', { exact: true }).waitFor();
        await page.locator('.civic-fee-card__amount').getByText('₱5.00', { exact: true }).waitFor();
        await button(/Generate QR Ph/).click();
        await page.getByRole('img', { name: 'QR Ph payment instructions' }).waitFor();
        let permit;
        let receipt;
        if (mode === 'self-service') {
            advance('fulfill', application);
            await page.reload();
            await page.getByText(/Payment confirmed by the provider/).waitFor();
            receipt = await downloadPdf(page, 'Download official receipt', path.join(directory, 'Test receipt.pdf'));
            permit = await downloadPdf(page, 'Download permit', path.join(directory, 'Test permit.pdf'));
        } else {
            await button(/Check payment status/).click();
            await page.getByText(/Payment confirmed by the provider/).waitFor();
            advance('receipt', application);
            await page.goto(applicationUrl);
            const waiting = mode === 'office' ? /Waiting for post-payment certification/ : 'Waiting for municipal authorization.';
            await page.getByText(waiting).waitFor();
            assert.equal(await page.getByRole('link', { name: 'Download permit PDF', exact: true }).count(), 0);
            receipt = await downloadPdf(page, 'Download official receipt', path.join(directory, 'Test receipt.pdf'));
            advance('release', application);
            await page.reload();
            permit = await downloadPdf(page, 'Download permit PDF', path.join(directory, 'Test permit.pdf'));
        }
        assert.notEqual(receipt, permit);
        const completed = advance('verify', application);
        fs.writeFileSync(path.join(directory, 'Result.json'), JSON.stringify(completed, null, 2) + '\n');
        console.log(mode + ': ₱5.00 confirmed, pinned workflow completed, and both PDFs downloaded (application #' + application + ').');
    } catch (error) {
        failure = error;
        console.error(mode + ': ' + error.message);
    } finally {
        try {
            cleanup();
        } finally {
            if (page) {
                const video = page.video();
                await context.close();
                fs.renameSync(await video.path(), path.join(directory, 'Applicant walkthrough.webm'));
            }
            if (browser) await browser.close();
        }
    }

    if (failure) throw failure;
}

(async () => {
    console.log('Rehearsal artifacts: ' + output);
    for (const mode of selected === 'all' ? modes : [selected]) {
        await rehearse(mode);
    }
})().catch(error => {
    console.error(error.message);
    process.exitCode = 1;
});
