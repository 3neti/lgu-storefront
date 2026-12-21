const assert = require('node:assert/strict');
const { chromium } = require('playwright');

(async () => {
    const origin = 'http://lgu.test';
    const guide = origin + '/admin/permit-workflow/guide';
    const editor = origin + '/admin/permit-workflow/walkthrough-scripts';
    const viewerUrl = guide + '/walkthrough/view';
    const browser = await chromium.launch();
    try {
        const context = await browser.newContext();
        const guest = await context.request.get(editor, { maxRedirects: 0 });
        assert.equal(guest.status(), 302);
        assert.match(guest.headers().location, /\/admin\/login/);
        const page = await context.newPage();
        await page.goto(guide);
        await page.getByRole('textbox', { name: 'Email Address' }).fill(process.env.LGU_AUTH_TEST_EMAIL);
        await page.getByRole('textbox', { name: 'Password' }).fill(process.env.LGU_AUTH_TEST_PASSWORD);
        await page.getByRole('button', { name: 'Sign In', exact: true }).press('Enter');
        await page.waitForURL(url => !url.pathname.endsWith('/login'));
        await page.goto(guide);
        await page.getByText('Live pilot inactive', { exact: true }).waitFor();
        const profiles = page.getByLabel('Walkthrough script', { exact: true });
        assert.deepEqual(await profiles.locator('option').allTextContents(), [
            'Standard staff-reviewed walkthrough',
            'Split-receipt walkthrough',
        ]);
        await page.locator('#walkthrough-script-descriptions').getByText(/Sample total ₱300.00/).waitFor();
        await page.locator('#walkthrough-script-descriptions').getByText(/Sample total ₱325.00/).waitFor();
        await page.getByRole('link', { name: 'Walkthrough Scripts', exact: true }).click();
        await page.waitForURL(editor);
        await page.getByRole('heading', { name: 'Walkthrough Scripts', exact: true }).waitFor();
        await page.getByLabel('Walkthrough script', { exact: true }).selectOption('companion-325.yaml');
        await page.getByRole('button', { name: 'Open script', exact: true }).click();
        const yaml = page.getByRole('textbox', { name: 'Walkthrough YAML' });
        const original = await yaml.inputValue();
        const invalid = original.replace('action: welcome', 'action: unavailable');
        await yaml.fill(invalid);
        await page.getByRole('button', { name: 'Validate and preview' }).click();
        await page.getByRole('alert').getByText(/Unsupported Next action/).waitFor();
        assert.equal(await yaml.inputValue(), invalid);
        assert.equal(await page.getByRole('button', { name: 'Launch validated draft' }).count(), 0);

        const edited = original.replace(/width_px: 370/, 'width_px: 420')
            .replace('    id: welcome\n', [
                '    id: welcome',
                '    ui:',
                '      controls:',
                '        next: Begin the edited rehearsal',
                '',
            ].join('\n'));
        assert.notEqual(edited, original);
        await yaml.fill(edited);
        await page.getByRole('button', { name: 'Validate and preview' }).click();
        await page.getByRole('status').getByText('Validation passed · 37 steps', { exact: true }).waitFor();
        await page.getByText('welcome · welcome · 420 px · bottom-right', { exact: true }).waitFor();
        await page.getByText('Begin the edited rehearsal', { exact: true }).filter({ visible: true }).first().waitFor();
        await page.goto(editor + '?script=companion-325.yaml');
        assert.equal(await yaml.inputValue(), edited);

        await page.getByLabel('Replace a running rehearsal if it uses a different script').check();
        const popup = context.waitForEvent('page');
        await page.getByRole('button', { name: 'Launch validated draft' }).click();
        const viewer = await popup;
        await viewer.waitForURL(viewerUrl, { timeout: 20000 }).catch(async error => {
            const alerts = await viewer.getByRole('alert').allTextContents();
            throw new Error(`Draft launch did not reach the viewer at ${new URL(viewer.url()).pathname}. ${alerts.join(' ')}`, { cause: error });
        });
        await viewer.getByText('Viewer controls', { exact: true }).click();
        await viewer.locator('[role="status"][data-step="welcome"]').waitFor({ timeout: 90000 });
        await viewer.getByText('Split-receipt walkthrough · Validated draft', { exact: true }).waitFor();
        await viewer.getByText('Sample total ₱325.00 with separate Engineering and Treasury official receipts.', { exact: true }).waitFor();
        await viewer.getByRole('button', { name: 'Begin the edited rehearsal', exact: true }).click();
        await viewer.locator('[role="status"][data-step="catalogue"]').waitFor({ timeout: 90000 });
        await viewer.getByRole('button', { name: 'Next', exact: true }).waitFor();
        await viewer.getByRole('button', { name: 'Start over', exact: true }).click();
        await viewer.getByRole('button', { name: 'Confirm start over', exact: true }).click();
        await viewer.locator('[role="status"][data-step="welcome"]').waitFor({ timeout: 90000 });
        assert.equal(viewer.url(), viewerUrl);
        await viewer.getByRole('button', { name: 'Begin the edited rehearsal', exact: true }).waitFor();
        console.log('PASS: YAML validation, ordered preview, 420 px panel, saved draft launch and Start over on lgu.test.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
