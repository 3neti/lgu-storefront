const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs/promises');
const path = require('node:path');
const BrowserCompanionBridge = require('./browser-companion-bridge.cjs');

class Restart extends Error {}

class Companion {
    static Restart = Restart;

    static parse(yaml) {
        return JSON.parse(execFileSync('php', ['-r',
            "require 'vendor/autoload.php'; echo json_encode(Symfony\\Component\\Yaml\\Yaml::parse(stream_get_contents(STDIN)), JSON_THROW_ON_ERROR);",
        ], { input: yaml, encoding: 'utf8' }));
    }

    constructor(mode) {
        this.mode = mode;
        this.index = 0;
        this.events = [];
        this.panelState = { position: null, tutorialOpen: false };
        if (!mode) return;
        const yaml = require('node:fs').readFileSync(path.resolve(__dirname,
            '../Fixtures/blank-store-commissioning/companion.yaml'), 'utf8');
        const definition = Companion.parse(yaml);
        assert.equal(definition.version, 1);
        assert.ok(definition.inputs && Array.isArray(definition.steps) && definition.steps.length);
        for (const step of definition.steps) {
            assert.match(step.id, /^[a-z][a-z-]*$/);
            assert.ok(step.title && step.actor);
            assert.ok(typeof step.tutorial === 'string' && step.tutorial.trim());
            assert.ok(!step.start_over || ['welcome', 'finished'].includes(step.id));
        }
        assert.equal(new Set(definition.steps.map(step => step.id)).size, definition.steps.length);
        this.browserView = new BrowserCompanionBridge(process.env.PERMIT_COMPANION_VIEW_SOCKET);
        this.inputs = definition.inputs;
        this.actors = definition.actors;
        this.prefills = definition.prefills;
        this.steps = definition.steps;
    }

    complete() {
        assert.equal(this.index, this.steps.length, 'The walkthrough must consume every configured step.');
    }

    async preview(page, caption) {
        if (!this.browserView?.server) return;
        await page.waitForLoadState('domcontentloaded');
        await this.browserView.show(page, caption);
        // Give the presenter time to see the intermediate page in the browser viewer.
        await new Promise(resolve => setTimeout(resolve, 750));
    }

    async advance(page, id, action = async () => {}) {
        if (!this.mode) return action();
        const step = this.steps[this.index];
        assert.equal(step?.id, id, 'The runner and companion YAML disagree about the next step.');
        const key = 'permit-walkthrough-companion';
        const panel = page.locator('#' + key);
        if (this.mode === 'manual') await page.bringToFront();
        await page.evaluate(({ key, step, steps, index, panelState, canRestart }) => {
            document.getElementById(key)?.remove();
            const panel = document.createElement('aside');
            panel.id = key;
            panel.dataset.step = step.id;
            panel.dataset.reset = String(canRestart);
            panel.setAttribute('aria-label', 'Walkthrough Companion');
            panel.style.cssText = 'position:fixed;right:20px;bottom:20px;z-index:99999;width:min(370px,calc(100vw - 16px));max-height:calc(100dvh - 16px);overflow:auto;box-sizing:border-box;padding:16px;background:#10233c;color:#fff;border-radius:12px;box-shadow:0 8px 30px #0005;font:14px/1.5 system-ui';
            const add = (tag, text) => {
                const element = document.createElement(tag);
                element.textContent = text;
                panel.append(element);
                return element;
            };
            const handle = add('button', 'Walkthrough Companion · Move panel');
            handle.type = 'button';
            handle.setAttribute('aria-label', 'Move Walkthrough Companion with arrow keys');
            handle.style.cssText = 'display:block;width:100%;text-align:left;font-weight:700;cursor:grab;touch-action:none;user-select:none;padding-bottom:6px';
            const position = () => {
                const rect = panel.getBoundingClientRect();
                return { x: rect.left, y: rect.top };
            };
            const move = (x, y) => {
                const left = Math.min(Math.max(0, x), Math.max(0, innerWidth - panel.offsetWidth));
                const top = Math.min(Math.max(0, y), Math.max(0, innerHeight - panel.offsetHeight));
                panel.style.left = left + 'px';
                panel.style.top = top + 'px';
                panel.style.right = panel.style.bottom = 'auto';
                panel.dataset.position = JSON.stringify({ x: left, y: top });
            };
            let drag;
            handle.addEventListener('pointerdown', event => {
                if (!event.isPrimary || event.button !== 0) return;
                const origin = position();
                drag = { x: event.clientX - origin.x, y: event.clientY - origin.y };
                handle.setPointerCapture(event.pointerId);
                handle.style.cursor = 'grabbing';
            });
            handle.addEventListener('pointermove', event => {
                if (drag && handle.hasPointerCapture(event.pointerId)) {
                    move(event.clientX - drag.x, event.clientY - drag.y);
                }
            });
            handle.addEventListener('lostpointercapture', () => {
                drag = null;
                handle.style.cursor = 'grab';
            });
            handle.addEventListener('keydown', event => {
                const delta = { ArrowLeft: [-24, 0], ArrowRight: [24, 0], ArrowUp: [0, -24], ArrowDown: [0, 24] }[event.key];
                if (!delta) return;
                event.preventDefault();
                const { x, y } = position();
                move(x + delta[0], y + delta[1]);
            });
            add('p', `Step ${index + 1} of ${steps.length} · ${step.actor}`);
            add('p', step.title);
            if (step.instruction) add('p', step.instruction);
            const tutorial = add('details', '');
            tutorial.open = panelState.tutorialOpen;
            tutorial.style.cssText = 'margin:8px 0;padding:8px 10px;background:#ffffff14;border-radius:6px';
            const tutorialToggle = document.createElement('summary');
            tutorialToggle.style.cursor = 'pointer';
            tutorialToggle.textContent = 'Step tutorial';
            const guidance = document.createElement('p');
            guidance.style.cssText = 'margin-top:8px;white-space:pre-line';
            guidance.textContent = step.tutorial;
            tutorial.append(tutorialToggle, guidance);
            const outline = add('details', '');
            outline.append(document.createElement('summary'));
            outline.firstChild.textContent = 'All tasks';
            const list = document.createElement('ol');
            list.style.cssText = 'max-height:180px;overflow:auto;padding-left:22px;margin:8px 0';
            steps.forEach((entry, number) => {
                const item = document.createElement('li');
                item.textContent = entry.title;
                if (number === index) item.setAttribute('aria-current', 'step');
                if (number < index) item.style.opacity = '.65';
                list.append(item);
            });
            outline.append(list);
            const control = (name, handler) => {
                const button = add('button', name);
                button.type = 'button';
                button.style.cssText = 'margin:8px 8px 0 0;padding:6px 12px;border-radius:6px;background:#fff;color:#10233c;font-weight:600';
                button.addEventListener('click', handler);
                return button;
            };
            control(index === steps.length - 1 ? 'Finish' : 'Next', () => { panel.dataset.choice = 'next'; });
            if (canRestart) {
                const warning = add('p', 'Discard this rehearsal store and start with a fresh one?');
                warning.hidden = true;
                const confirm = control('Confirm start over', () => { panel.dataset.choice = 'restart'; });
                const cancel = control('Cancel', () => { warning.hidden = confirm.hidden = cancel.hidden = true; });
                confirm.hidden = cancel.hidden = true;
                control('Start over', () => { warning.hidden = confirm.hidden = cancel.hidden = false; });
            }
            document.body.append(panel);
            const keepVisible = () => {
                if (panel.dataset.position) {
                    const { x, y } = JSON.parse(panel.dataset.position);
                    move(x, y);
                }
            };
            const resize = new ResizeObserver(keepVisible);
            resize.observe(panel);
            resize.observe(document.documentElement);
            panel.addEventListener('companion-close', () => resize.disconnect(), { once: true });
            if (panelState.position) move(panelState.position.x, panelState.position.y);
        }, { key, step, steps: this.steps, index: this.index, panelState: this.panelState, canRestart: !!step.start_over || !!this.browserView.server });

        await this.browserView.show(page, null, step);

        if (this.mode === 'verify') {
            if (id === 'welcome' || id === 'finished') {
                await page.screenshot({ path: path.join(process.env.PERMIT_RECORDING_DIR, 'Companion ' + id + '.png') });
            }
            if (id === 'fee-draft' && process.env.PERMIT_COMPANION_EDIT_FEE === '1') {
                const editor = page.locator('[name="draft_yaml"]');
                const original = await editor.inputValue();
                assert.match(original, /\bminor: 30000\b/);
                await editor.fill(original.replace(/\bminor: 30000\b/, 'minor: 32500'));
                await page.screenshot({ path: path.join(process.env.PERMIT_RECORDING_DIR, 'Edited fee draft.png') });
            }
            if (id === 'finished' && process.env.PERMIT_COMPANION_RESTART === '1') {
                await panel.getByRole('button', { name: 'Start over', exact: true }).click();
                await panel.getByRole('button', { name: 'Cancel', exact: true }).click();
                assert.equal(await panel.getAttribute('data-choice'), null);
                await panel.getByRole('button', { name: 'Start over', exact: true }).click();
                await panel.getByRole('button', { name: 'Confirm start over', exact: true }).click();
            } else {
                await panel.getByRole('button', { name: id === 'finished' ? 'Finish' : 'Next', exact: true }).click();
            }
        }

        await page.waitForFunction(key => document.getElementById(key)?.dataset.choice, key,
            { timeout: this.mode === 'manual' ? 0 : 10000 });
        const choice = await panel.getAttribute('data-choice');
        this.events.push({ id, actor: step.actor, choice });
        await fs.writeFile(path.join(process.env.PERMIT_RECORDING_DIR, 'companion-steps.json'),
            JSON.stringify(this.events, null, 2) + '\n');
        this.panelState = await panel.evaluate(element => {
            const state = {
                position: element.dataset.position ? JSON.parse(element.dataset.position) : null,
                tutorialOpen: element.querySelector('details').open,
            };
            element.dispatchEvent(new Event('companion-close'));
            element.remove();
            return state;
        });
        if (choice === 'restart') throw new Restart();
        await this.browserView.show(page, 'Continuing to the next step…');
        this.index++;
        return action();
    }
}

module.exports = Companion;
