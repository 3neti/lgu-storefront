const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs/promises');
const path = require('node:path');
const { commissioning, validateCompanion } = require('./companion-script.cjs');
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
        this.panelState = { position: null, tutorialOpen: null };
        if (!mode) return;
        const filename = process.env.PERMIT_COMPANION_SCRIPT || 'companion.yaml';
        assert.match(filename, /^[a-z][a-z0-9.-]*\.yaml$/, 'Use a rehearsal script from the fixture directory.');
        const source = process.env.PERMIT_COMPANION_SCRIPT_FILE || path.resolve(__dirname,
            '../Fixtures/blank-store-commissioning', filename);
        const yaml = require('node:fs').readFileSync(source, 'utf8');
        const definition = validateCompanion(Companion.parse(yaml));
        this.browserView = new BrowserCompanionBridge(process.env.PERMIT_COMPANION_VIEW_SOCKET);
        this.inputs = definition.inputs;
        this.actors = definition.actors;
        this.prefills = definition.prefills;
        this.steps = definition.steps;
    }

    shouldRecord(hosted) {
        return !hosted && this.mode !== 'manual';
    }

    get choiceTimeoutMs() {
        return this.mode === 'manual' ? 30 * 60 * 1000 : 10000;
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

    async commission(operations) {
        const order = this.mode
            ? this.steps.map(step => step.next.action).filter(action => commissioning.includes(action))
            : Object.keys(operations);
        const completed = new Set();
        for (const action of order) {
            const operation = operations[action];
            if (!completed.has(operation)) {
                await operation();
                completed.add(operation);
            }
        }
    }

    sample(action) {
        return this.steps?.find(step => step.next.action === action)?.inputs ?? {};
    }

    assets(action) {
        return this.steps?.find(step => step.next.action === action)?.assets ?? {};
    }

    async advance(page, action, perform = async () => {}) {
        if (!this.mode) return perform();
        while (this.steps[this.index]?.next.action === 'pause') await this.present(page);
        assert.equal(this.steps[this.index]?.next.action, action, 'Unexpected next action in the rehearsal script.');
        await this.present(page);
        return perform();
    }

    async present(page) {
        const step = this.steps[this.index];
        const id = step.id;
        const key = 'permit-walkthrough-companion';
        const panel = page.locator('#' + key);
        if (this.mode === 'manual') await page.bringToFront();
        await page.evaluate(({ key, step, steps, index, panelState, canRestart, relay }) => {
            document.getElementById(key)?.remove();
            const panel = document.createElement('aside');
            const { panel: layout, controls } = step.ui;
            panel.id = key;
            panel.dataset.step = step.id;
            panel.dataset.reset = String(canRestart);
            panel.setAttribute('aria-label', 'Walkthrough Companion');
            panel.style.cssText = 'position:fixed;right:20px;bottom:20px;z-index:99999;width:min(370px,calc(100vw - 16px));max-height:calc(100dvh - 16px);overflow:auto;box-sizing:border-box;padding:16px;background:#10233c;color:#fff;border-radius:12px;box-shadow:0 8px 30px #0005;font:14px/1.5 system-ui';
            const [vertical, horizontal] = layout.placement.split('-');
            panel.style.inset = 'auto';
            panel.style[vertical] = panel.style[horizontal] = layout.offset_px + 'px';
            const margin = Math.max(16, layout.offset_px * 2);
            panel.style.width = `min(${layout.width_px}px, calc(100vw - ${margin}px))`;
            panel.style.maxHeight = `calc(100dvh - ${margin}px)`;
            const add = (tag, text) => {
                const element = document.createElement(tag);
                element.textContent = text;
                panel.append(element);
                return element;
            };
            const handle = add('button', 'Walkthrough Companion · Move panel');
            handle.hidden = !layout.draggable;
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
            if (!layout.draggable) handle.style.display = 'none';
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
            tutorial.open = panelState.tutorialOpen ?? controls.guidance_open;
            tutorial.style.cssText = 'margin:8px 0;padding:8px 10px;background:#ffffff14;border-radius:6px';
            const tutorialToggle = document.createElement('summary');
            tutorialToggle.style.cursor = 'pointer';
            tutorialToggle.textContent = 'Step tutorial';
            const guidance = document.createElement('p');
            guidance.style.cssText = 'margin-top:8px;white-space:pre-line';
            guidance.textContent = step.tutorial;
            tutorial.append(tutorialToggle, guidance);
            const outline = add('details', '');
            outline.hidden = !controls.show_outline;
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
            const control = (key, name, handler) => {
                const button = add('button', name);
                button.type = 'button';
                button.dataset.companionControl = key;
                button.style.cssText = 'margin:8px 8px 0 0;padding:6px 12px;border-radius:6px;background:#fff;color:#10233c;font-weight:600';
                button.addEventListener('click', handler);
                return button;
            };
            const finalStep = index === steps.length - 1;
            let playTimer;
            let playback;
            const schedulePlayback = () => {
                clearTimeout(playTimer);
                playTimer = setTimeout(() => { panel.dataset.choice = 'next'; }, step.ui.playback.delay_ms);
            };
            const setPlaying = (enabled, waitForFrame = false) => {
                clearTimeout(playTimer);
                panel.dataset.waitingForFrame = String(enabled && waitForFrame);
                panel.dataset.playing = String(enabled);
                if (playback) playback.textContent = enabled ? controls.pause : controls.play;
                if (enabled && !waitForFrame) schedulePlayback();
            };
            control('next', finalStep ? controls.finish : controls.next, () => {
                setPlaying(false);
                panel.dataset.choice = 'next';
            });
            if (!finalStep) {
                playback = control('playback', controls.play, () => setPlaying(panel.dataset.playing !== 'true'));
            }
            panel.addEventListener('companion-close', () => clearTimeout(playTimer), { once: true });
            if (canRestart) {
                const warning = add('p', controls.confirmation);
                warning.hidden = true;
                const confirm = control('confirm', controls.confirm, () => { panel.dataset.choice = 'restart'; });
                const cancel = control('cancel', controls.cancel, () => { warning.hidden = confirm.hidden = cancel.hidden = true; });
                confirm.hidden = cancel.hidden = true;
                control('restart', controls.restart, () => {
                    setPlaying(false);
                    warning.hidden = confirm.hidden = cancel.hidden = false;
                });
            }
            panel.addEventListener('companion-frame', () => {
                if (panel.dataset.waitingForFrame !== 'true') return;
                panel.dataset.waitingForFrame = 'false';
                schedulePlayback();
            });
            document.body.append(panel);
            setPlaying(!finalStep && !!panelState.playing && !step.ui.playback.pause_on_entry, relay);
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
            if (layout.draggable && layout.remember_position && panelState.placement === layout.placement && panelState.position) move(panelState.position.x, panelState.position.y);
        }, { key, step, steps: this.steps, index: this.index, panelState: this.panelState, relay: !!this.browserView.server, canRestart: step.ui.controls.show_restart && (!!step.start_over || !!this.browserView.server) });

        await this.browserView.show(page, null, step);

        if (this.mode === 'verify') {
            if (id === 'welcome' || step.next.action === 'finished') {
                await page.screenshot({ path: path.join(process.env.PERMIT_RECORDING_DIR, 'Companion ' + id + '.png') });
            }
            if (step.next.action === 'fee-draft' && process.env.PERMIT_COMPANION_EDIT_FEE === '1') {
                const editor = page.locator('[name="draft_yaml"]');
                const original = await editor.inputValue();
                const sampleRate = new RegExp('\\bminor: ' + this.inputs.amountMinor + '\\b');
                assert.match(original, sampleRate);
                await editor.fill(original.replace(sampleRate, 'minor: ' + (this.inputs.amountMinor + 2500)));
                await page.screenshot({ path: path.join(process.env.PERMIT_RECORDING_DIR, 'Edited fee draft.png') });
            }
            if (step.next.action === 'finished' && process.env.PERMIT_COMPANION_RESTART === '1') {
                await panel.locator('[data-companion-control=restart]').click();
                await panel.locator('[data-companion-control=cancel]').click();
                assert.equal(await panel.getAttribute('data-choice'), null);
                await panel.locator('[data-companion-control=restart]').click();
                await panel.locator('[data-companion-control=confirm]').click();
            } else {
                await panel.locator('[data-companion-control=next]').click();
            }
        }

        await page.waitForFunction(key => document.getElementById(key)?.dataset.choice, key,
            { timeout: this.choiceTimeoutMs });
        const choice = await panel.getAttribute('data-choice');
        this.events.push({ id, action: step.next.action, actor: step.actor, choice });
        await fs.writeFile(path.join(process.env.PERMIT_RECORDING_DIR, 'companion-steps.json'),
            JSON.stringify(this.events, null, 2) + '\n');
        this.panelState = await panel.evaluate(element => {
            const state = {
                position: element.dataset.position ? JSON.parse(element.dataset.position) : null,
                tutorialOpen: element.querySelector('details').open,
                playing: element.dataset.playing === 'true',
            };
            element.dispatchEvent(new Event('companion-close'));
            element.remove();
            return state;
        });
        this.panelState.placement = step.ui.panel.placement;
        if (choice === 'restart') throw new Restart();
        await this.browserView.show(page, 'Continuing to the next step…');
        this.index++;
    }
}

module.exports = Companion;
