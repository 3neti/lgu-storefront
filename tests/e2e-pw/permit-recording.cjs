const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs');

const base = 'http://127.0.0.1:8765';
const output = process.env.PERMIT_RECORDING_DIR || '/private/tmp/lgu-permit-recording';
const password = 'RecordingOnly2026!';

(async () => {
    fs.mkdirSync(output, { recursive: true });
    const browser = await chromium.launch({ headless: true, slowMo: 180 });
    const context = await browser.newContext({ viewport: { width: 1280, height: 800 }, recordVideo: { dir: output, size: { width: 1280, height: 800 } } });
    await context.route('**/*', route => {
        const url = new URL(route.request().url());
        return url.origin === base ? route.continue() : route.abort();
    });
    const page = await context.newPage();
    const show = async (message) => { console.log(message); await page.waitForTimeout(1100); };
    const click = (name) => page.getByRole('button', { name, exact: false }).first().click();
    const link = (name) => page.getByRole('link', { name, exact: false }).first().click();
    const fill = (name, value) => page.locator(`[name="${name}"]`).first().fill(value);
    const adminLogin = async (email) => {
        await page.goto(`${base}/admin/login`);
        await fill('email', email); await fill('password', password); await click('Sign In');
        await page.waitForURL(url => !url.pathname.endsWith('/login'));
    };
    const adminLogout = async () => { await page.waitForTimeout(1200); await page.getByRole('button', { name: 'R', exact: true }).first().click(); await link('Logout'); await page.waitForURL('**/admin/login'); };

    try {
        await page.goto(base);
        await show('Browse the municipal catalog');
        await page.getByText('Manufacturers, importers and producers', { exact: false }).first().click();
        await link('Micro industry');
        await show('Choose a classification');
        await link('Start an application');
        await link('Create your account');
        await fill('first_name', 'Scenario'); await fill('last_name', 'Applicant'); await fill('email', 'applicant@recording.test');
        await fill('password', password); await fill('password_confirmation', password); await click('Register');
        await fill('email', 'applicant@recording.test'); await fill('password', password); await click('Sign In');
        await page.waitForURL('**/business-permits/new**');
        await fill('business_name', 'TEST ONLY - Browser Scenario'); await fill('owner_name', 'Scenario Applicant');
        await fill('business_address', 'TEST ADDRESS'); await fill('nature_of_business', 'Simulated workflow'); await fill('contact_number', '0000000000');
        await click('Save draft'); await click('Submit for review');
        const applicationUrl = page.url();
        const applicationId = applicationUrl.match(/business-permits\/(\d+)\/edit/)[1];
        await show('Application submitted');

        await adminLogin('preparer@recording.test');
        await page.goto(`${base}/admin/business-permits`); await link('Review'); await click('Start review'); await click('Complete review');
        await show('Staff review completed');
        await page.goto(`${base}/admin/permit-assessments`); await click('Start assessment'); await show('Preparing the assessment');
        await fill('description', 'SIMULATED - test payment'); await fill('amount', '1.00'); await fill('source_reference', 'SIMULATED - not a municipal fee'); await click('Add charge');
        await page.getByText('Assessment line added.').waitFor(); await click('Submit and lock'); await page.getByText('Submitted for verification', { exact: false }).first().waitFor();
        const assessmentUrl = page.url(); await show('Assessment prepared and locked');
        await adminLogout(); await adminLogin('verifier@recording.test'); await page.goto(assessmentUrl); await click('Verify snapshot'); await show('Assessment verified by a separate account');
        await adminLogout(); await adminLogin('approver@recording.test'); await page.goto(assessmentUrl); await click('Approve assessment'); await show('Assessment approved by a third account');
        await adminLogout(); await adminLogin('preparer@recording.test'); await page.goto(assessmentUrl); await click('Prepare payment request');
        await adminLogout(); await page.goto(`${base}/customer/login`); await fill('email', 'applicant@recording.test'); await fill('password', password); await click('Sign In');
        await page.goto(applicationUrl); await link('Review assessment and payment'); await click('Generate QR Ph'); await show('SIMULATED payment QR - not payable');
        await click('Check payment status'); await page.getByText('Payment confirmed by the provider', { exact: false }).waitFor(); await show('Simulated provider confirmation');
        await adminLogin('preparer@recording.test'); await page.goto(`${base}/admin/permit-treasury`); await link('View'); await click('Record collection');
        await fill('receipt_number', 'TEST-OR-001'); await fill('receipt_date', new Date().toISOString().slice(0, 10)); await click('Record receipt details'); await show('Test receipt recorded');
        await page.goto(`${base}/admin/permit-release/${applicationId}`); await fill('authorization_reference', 'TEST ONLY - SIMULATED');
        await page.locator('[name="requirements_confirmed"]').check(); await click('Record authorization'); await show('Test authorization recorded');
        const today = new Date().toISOString().slice(0, 10);
        await fill('permit_number', 'TEST-PERMIT-001'); await fill('municipality', 'TEST ONLY'); await fill('signatory_name', 'TEST ONLY'); await fill('signatory_title', 'SIMULATED');
        await fill('heading', 'TEST ONLY - NOT A PERMIT'); await fill('issued_on', today); await fill('valid_from', today); await fill('valid_until', '2099-12-31');
        await fill('statement', 'TEST ONLY - This is a simulated workflow and does not authorize any business operation.'); await page.locator('[name="issue_confirmed"]').check(); await click('Issue permit PDF'); await page.getByText('Permit issued. Print the document', { exact: false }).waitFor(); await show('Test permit issued');
        await fill('released_to', 'TEST ONLY - SIMULATED HANDOVER'); await page.locator('[name="handover_confirmed"]').check(); await click('Record release'); await link('View public verification');
        await page.getByText('TEST-PERMIT-001').waitFor(); await show('Public verification of the test permit');
        console.log('PASS: Browser lifecycle completed with simulated payment.');
    } finally {
        const video = page.video();
        await context.close(); await browser.close();
        console.log(`VIDEO=${await video.path()}`);
    }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
