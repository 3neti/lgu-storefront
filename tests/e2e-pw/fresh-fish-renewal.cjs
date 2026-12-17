const { chromium } = require(process.env.PERMIT_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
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
const evidence = {
    'business-tax': '10710.00',
    health: '100.00',
    'laminated-id': '25.00',
    'mayors-permit': '1000.00',
    occupation: '100.00',
    'solid-waste': '2500.00',
    'weights-and-measures': '100.00',
};
(async () => {
    const browser = await chromium.launch();
    try {
        const owner = await login(browser, '/customer/login', fixture.customer);
        const source = '/business-permits/' + fixture.source + '/edit';
        await owner.goto(base + source);
        await owner.locator('#app[data-v-app]').waitFor({ state: 'attached' });
        await owner.getByText(new RegExp('Permit ' + fixture.permit + ' was recorded as released', 'i')).waitFor();
        await button(owner, 'Renew this permit').click();
        await owner.waitForURL((u) => u.pathname !== source && u.pathname.endsWith('/edit'));
        await owner.locator('#app[data-v-app]').waitFor({ state: 'attached' });
        const application = Number(new URL(owner.url()).pathname.split('/').at(-2));
        const edit = owner.url();
        for (const [key, value] of Object.entries(fixture.details)) {
            assert.equal(await field(owner, key).inputValue(), value, key);
        }
        await owner.getByText('Fresh Fish Retailer', { exact: true }).first().waitFor();
        await owner.screenshot({ path: path.join(output, '01-renewal-draft.png'), fullPage: true });
        console.log('Fresh Fish Retailer and five carried-forward business fields verified on renewal #' + application);
        await field(owner, 'renewal_receipts_year').fill(String(fixture.year));
        await field(owner, 'renewal_receipts').fill('1300000.00');
        await button(owner, /Save draft/).click();
        await owner.getByText(/Your draft has been saved/).waitFor();
        await button(owner, /Review and sign/).click();
        await owner.waitForURL((u) => u.pathname.endsWith('/review'));
        await owner.locator('#app[data-v-app]').waitFor({ state: 'attached' });
        await owner.getByText(fixture.permit, { exact: true }).waitFor();
        await owner.getByText('₱1,300,000.00', { exact: true }).waitFor();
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
        await owner.screenshot({ path: path.join(output, '02-signed-declaration.png'), fullPage: true });
        await button(owner, 'Sign and submit').click();
        await owner.getByText(/submitted for review/i).waitFor();
        console.log('Signed renewal submitted in Chromium');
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
        assert.equal(await lines.count(), 7);
        for (const [code, amount] of Object.entries(evidence)) {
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
        await approver.getByText(/Submitted total:\s*₱14535\.00/).waitFor();
        await approver.getByRole('heading', { name: 'Signed renewal evidence' }).waitFor();
        assert.equal(await button(approver, 'Prepare payment request').count(), 0);
        await approver.screenshot({ path: path.join(output, '03-staff-approved.png'), fullPage: true });
        await owner.goto(edit);
        await owner.getByText('Approved total ₱14,535.00', { exact: true }).waitFor();
        await owner.screenshot({ path: path.join(output, '04-applicant-assessment.png'), fullPage: true });
        fs.writeFileSync(
            path.join(output, 'renewal-result.json'),
            JSON.stringify({ application, assessment, evidence })
        );
        console.log(
            'Seven lines approved on assessment #' +
                assessment +
                ' and confirmed in the applicant account at ₱14,535.00'
        );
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
