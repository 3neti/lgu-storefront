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
    const authenticated = process.env.PERMIT_COMPANION_TEST_HERD === '1';
    const guideUrl = 'http://lgu.test/admin/permit-workflow/guide';
    const discoveryFile = path.resolve('storage/app/private/walkthrough-viewer-url');
    if (authenticated) {
        assert.ok(process.env.LGU_AUTH_TEST_EMAIL && process.env.LGU_AUTH_TEST_PASSWORD);
        const current = await readFile(discoveryFile, 'utf8').catch(error => {
            if (error.code !== 'ENOENT') throw error;
            return null;
        });
        if (current && /^http:\/\/127\.0\.0\.1:\d+\/[a-f0-9]{48}\/$/.test(current)) {
            const response = await fetch(current, { signal: AbortSignal.timeout(2000) }).catch(() => null);
            assert.ok(!response?.ok, 'Close the current disposable viewer before running the Herd acceptance test.');
        }
    }
    const service = spawn('bin/lgu-permit-walkthrough', ['browser'], {
        env: {
            ...process.env,
            PERMIT_RECORDING_DIR: evidence,
            ...(authenticated && { PERMIT_COMPANION_DISCOVERY_FILE: discoveryFile }),
        },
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
        browser = await chromium.launch({ headless: process.env.PERMIT_COMPANION_HEADED !== '1' });
        const context = await browser.newContext();
        let page = await context.newPage();
        if (authenticated) {
            const guest = await page.request.get(guideUrl + '/walkthrough/view', { maxRedirects: 0 });
            assert.equal(guest.status(), 302);
            assert.match(guest.headers().location, /\/admin\/login/);
            await page.goto(guideUrl);
            await page.locator('#app[data-v-app]').waitFor({ state: 'attached' });
            await page.getByRole('textbox', { name: 'Email Address' }).fill(process.env.LGU_AUTH_TEST_EMAIL);
            await page.getByRole('textbox', { name: 'Password' }).fill(process.env.LGU_AUTH_TEST_PASSWORD);
            await page.getByRole('button', { name: 'Sign In', exact: true }).press('Enter');
            await page.waitForURL(current => !current.pathname.endsWith('/login'));
            if (page.url() !== guideUrl) await page.goto(guideUrl);
            await page.getByText('Live pilot inactive', { exact: true }).waitFor();
            const previewPage = await context.newPage();
            await previewPage.goto(guideUrl);
            const writes = [];
            previewPage.on('request', request => {
                if (request.method() !== 'GET' && request.method() !== 'HEAD') writes.push(request.method());
            });
            await previewPage.getByRole('link', { name: 'Quick preview (4 steps)', exact: true }).click();
            const panel = previewPage.getByRole('complementary', { name: 'Walkthrough Companion' });
            for (let step = 1; step <= 4; step++) {
                await panel.getByText(`Step ${step} of 4`, { exact: true }).waitFor();
                if (step < 4) await panel.getByRole('link', { name: 'Next', exact: true }).click();
            }
            await panel.getByRole('link', { name: 'Finish', exact: true }).click();
            await panel.waitFor({ state: 'detached' });
            assert.deepEqual(writes, []);
            await previewPage.close();

            await page.getByLabel('Walkthrough script', { exact: true })
                .selectOption(process.env.PERMIT_COMPANION_SCRIPT || 'companion.yaml');
            const launcher = page.getByRole('button', { name: 'Launch Walkthrough Companion', exact: true });
            assert.match(await launcher.getAttribute('class'), /\bprimary-button\b/);
            const popup = page.context().waitForEvent('page');
            await launcher.click();
            page = await popup;
            url = guideUrl + '/walkthrough/view';
            await page.waitForURL(url);
        } else {
            await page.goto(url);
        }
        const viewerControls = page.locator('#viewer-controls');
        assert.equal(await viewerControls.getAttribute('open'), null);
        assert.equal(await page.locator('#next').isVisible(), false);
        const canvas = await page.locator('canvas').boundingBox();
        const viewport = page.viewportSize();
        assert.ok(Math.abs(canvas.width - Math.min(viewport.width, viewport.height * 1.6)) < 1);
        assert.ok(Math.abs(canvas.height - Math.min(viewport.height, viewport.width / 1.6)) < 1);
        await page.getByText('Viewer controls', { exact: true }).click();
        assert.equal(await page.locator('#next').isVisible(), true);
        await page.getByText('Viewer controls', { exact: true }).click();
        assert.equal(await page.locator('#next').isVisible(), false);
        await page.getByText('Viewer controls', { exact: true }).click();
        const script = new Companion('manual');
        const steps = script.steps;
        const expectedAmount = (script.inputs.amountMinor / 100).toFixed(2);
        if (process.env.PERMIT_COMPANION_TEST_PLAYBACK === '1') {
            const status = page.getByRole('status');
            await status.and(page.locator('[data-step="welcome"]')).waitFor({ timeout: 90000 });
            await status.evaluate(element => {
                window.playbackSteps = [element.dataset.step];
                new MutationObserver(() => {
                    const current = element.dataset.step;
                    if (current && window.playbackSteps.at(-1) !== current) window.playbackSteps.push(current);
                }).observe(element, { attributes: true, attributeFilter: ['data-step'] });
            });
            const play = page.getByRole('button', { name: 'Play', exact: true });
            await play.click();
            await page.getByRole('button', { name: 'Pause', exact: true }).click();
            await page.waitForTimeout(steps[0].ui.playback.delay_ms + 100);
            assert.equal(await status.getAttribute('data-step'), 'welcome');
            await play.click();
            const pause = steps.find(step => step.ui.playback.pause_on_entry);
            assert.ok(pause, 'The playback profile must contain a scripted pause.');
            await status.and(page.locator('[data-step="' + pause.id + '"]')).waitFor({ timeout: 90000 });
            await play.waitFor();
            await page.waitForTimeout(pause.ui.playback.delay_ms + 100);
            assert.equal(await status.getAttribute('data-step'), pause.id);
            await play.click();
            await status.and(page.locator('[data-step="finished"]')).waitFor({ timeout: 240000 });
            assert.deepEqual(await page.evaluate(() => window.playbackSteps), steps.map(step => step.id));
            assert.equal(await play.isEnabled(), false);
        } else for (const step of steps) {
            await page.locator('[role="status"][data-step="' + step.id + '"]').waitFor({ timeout: 90000 });
            if (step.id === 'welcome') {
                const canvas = page.locator('canvas');
                const wheelRequests = [];
                const countWheelRequest = request => {
                    if (request.url().endsWith('/input') && request.postDataJSON()?.action === 'wheel') {
                        wheelRequests.push(request.postDataJSON());
                    }
                };
                const scrolled = page.waitForResponse(response => response.url().endsWith('/input')
                    && response.request().postDataJSON()?.action === 'wheel');
                page.on('request', countWheelRequest);
                await canvas.evaluate(element => {
                    const { left, top } = element.getBoundingClientRect();
                    for (let tick = 0; tick < 36; tick++) {
                        element.dispatchEvent(new WheelEvent('wheel', {
                            clientX: left + 200, clientY: top + 300, deltaY: 24, cancelable: true,
                        }));
                    }
                });
                assert.equal((await scrolled).status(), 204);
                page.off('request', countWheelRequest);
                assert.equal(wheelRequests.length, 1);
                assert.equal(wheelRequests[0].y, 864);
                assert.ok(wheelRequests[0].pointerY > 0);
                await page.getByText('Step guidance', { exact: true }).click();
            }
            assert.equal(await page.locator('#guidance-text').innerText(), step.tutorial);
            if (step.next.action === 'catalogue' && step.ui.controls.show_restart) {
                await page.getByRole('button', { name: step.ui.controls.restart, exact: true }).click();
                await page.getByText(step.ui.controls.confirmation, { exact: true }).waitFor();
                await page.getByRole('button', { name: step.ui.controls.cancel, exact: true }).click();
                assert.equal((await readdir(evidence)).length, 1);
                assert.equal(await page.locator('[data-step="' + step.id + '"]').count(), 1);
            }
            assert.equal(await page.locator('#next').innerText(),
                step.next.action === 'finished' ? step.ui.controls.finish : step.ui.controls.next);
            if (step.next.action !== 'finished') await page.locator('#next').click();
            if (step.id === 'welcome') {
                await page.getByRole('status').getByText('Blank Bagisto catalogue', { exact: true }).waitFor();
                assert.equal(await page.locator('#next').isEnabled(), false);
            }
            if (step.id === 'staffing') {
                await page.getByRole('status').getByText('Municipal services storefront', { exact: true }).waitFor();
            }
        }
        const [run] = await readdir(evidence);
        const receipt = path.join(evidence, run, 'Staff workflow receipt.pdf');
        const receiptText = execFileSync('pdftotext', [receipt, '-'], { encoding: 'utf8' });
        const receiptAmounts = [...receiptText.matchAll(/PHP (\d+\.\d{2})/g)].map(match => Math.round(Number(match[1]) * 100));
        assert.equal(receiptAmounts.reduce((sum, amount) => sum + amount, 0), script.inputs.amountMinor);
        for (const receiptNumber of Object.values(script.prefills.receipt_numbers ?? {})) assert.ok(receiptText.includes(receiptNumber));
        const permit = await readFile(path.join(evidence, run, 'Staff workflow permit.pdf'));
        assert.equal(permit.subarray(0, 5).toString(), '%PDF-');
        assert.match(output, /Both sample supporting PDFs were saved with the signed application/);
        assert.match(output, /approved assessment, Bagisto order, and paid invoice lines reconcile/);
        assert.ok(output.includes('₱' + expectedAmount + ' confirmed, receipt and permit downloads, public verification, and cross-account denial'));

        const controls = steps.at(-1).ui.controls;
        await page.getByRole('button', { name: controls.restart, exact: true }).click();
        await page.getByRole('button', { name: controls.cancel, exact: true }).click();
        assert.equal((await readdir(evidence)).length, 1);
        await page.getByRole('button', { name: controls.restart, exact: true }).click();
        await page.getByRole('button', { name: controls.confirm, exact: true }).click();
        await page.locator('[role="status"][data-step="' + steps[0].id + '"]').waitFor({ timeout: 90000 });
        assert.equal(await page.url(), url);
        assert.equal((await readdir(evidence)).length, 2);
        assert.equal((await readFile(receipt)).subarray(0, 5).toString(), '%PDF-');
        console.log('PASS: Browser Companion completed ₱' + expectedAmount + ' and Start over returned to a fresh store at the same URL.');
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
