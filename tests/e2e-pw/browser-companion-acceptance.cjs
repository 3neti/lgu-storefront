const assert = require('node:assert/strict');
const path = require('node:path');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const { mkdtemp, readdir, readFile } = require('node:fs/promises');
const { tmpdir } = require('node:os');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');
const Companion = require('./walkthrough-companion.cjs');

(async () => {
    const evidence = await mkdtemp(path.join(tmpdir(), 'lgu-browser-companion-test.'));
    const service = spawn('bin/lgu-permit-walkthrough', ['browser'], {
        env: { ...process.env, PERMIT_RECORDING_DIR: evidence },
        stdio: ['ignore', 'pipe', 'inherit'],
    });
    const stopped = once(service, 'exit');
    let browser;
    let output = '';
    let url;
    service.stdout.setEncoding('utf8').on('data', chunk => { output += chunk; });
    try {
        url = await new Promise((resolve, reject) => {
            const timer = setTimeout(() => reject(new Error('The viewer did not start.')), 20000);
            service.stdout.on('data', () => {
                const match = output.match(/Open the Walkthrough Companion at (http:\/\/127\.0\.0\.1:[^\s]+)/);
                if (match) {
                    clearTimeout(timer);
                    resolve(match[1]);
                }
            });
            service.once('exit', () => {
                clearTimeout(timer);
                reject(new Error('The viewer exited before startup.'));
            });
        });
        browser = await chromium.launch();
        const page = await browser.newPage();
        await page.goto(url);
        const steps = new Companion('manual').steps;
        for (const step of steps) {
            await page.locator('[role="status"][data-step="' + step.id + '"]').waitFor({ timeout: 90000 });
            if (step.id !== 'finished') await page.getByRole('button', { name: 'Next', exact: true }).click();
            if (step.id === 'welcome') {
                await page.getByRole('status').getByText('Blank Bagisto catalogue', { exact: true }).waitFor();
                assert.equal(await page.getByRole('button', { name: 'Next', exact: true }).isEnabled(), false);
            }
            if (step.id === 'staffing') {
                await page.getByRole('status').getByText('Municipal services storefront', { exact: true }).waitFor();
            }
        }
        const [run] = await readdir(evidence);
        const receipt = path.join(evidence, run, 'Staff workflow receipt.pdf');
        assert.match(execFileSync('pdftotext', [receipt, '-'], { encoding: 'utf8' }), /PHP 300\.00/);
        const permit = await readFile(path.join(evidence, run, 'Staff workflow permit.pdf'));
        assert.equal(permit.subarray(0, 5).toString(), '%PDF-');
        assert.match(output, /approved assessment, Bagisto order, and single paid invoice line reconcile/);
        assert.match(output, /₱300\.00 confirmed, receipt and permit downloads, public verification, and cross-account denial/);

        await page.getByRole('button', { name: 'Start over', exact: true }).click();
        await page.getByRole('button', { name: 'Cancel', exact: true }).click();
        assert.equal((await readdir(evidence)).length, 1);
        await page.getByRole('button', { name: 'Start over', exact: true }).click();
        await page.getByRole('button', { name: 'Confirm start over' }).click();
        await page.locator('[role="status"][data-step="welcome"]').waitFor({ timeout: 90000 });
        assert.equal(await page.url(), url);
        assert.equal((await readdir(evidence)).length, 2);
        assert.equal((await readFile(receipt)).subarray(0, 5).toString(), '%PDF-');
        console.log('PASS: Browser Companion completed ₱300.00 and Start over returned to a fresh store at the same URL.');
        console.log('Local evidence: ' + evidence);
    } catch (error) {
        console.error(output.split('\n').slice(-28).join('\n'));
        throw error;
    } finally {
        if (browser) await browser.close();
        service.kill('SIGTERM');
        await stopped;
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
