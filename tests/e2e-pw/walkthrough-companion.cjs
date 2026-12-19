const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs/promises');
const path = require('node:path');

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
        if (!mode) return;
        const yaml = require('node:fs').readFileSync(path.resolve(__dirname,
            '../Fixtures/blank-store-commissioning/companion.yaml'), 'utf8');
        const definition = Companion.parse(yaml);
        assert.equal(definition.version, 1);
        assert.ok(definition.inputs && Array.isArray(definition.steps) && definition.steps.length);
        for (const step of definition.steps) {
            assert.match(step.id, /^[a-z][a-z-]*$/);
            assert.ok(step.title && step.actor);
            assert.ok(!step.start_over || ['welcome', 'finished'].includes(step.id));
        }
        assert.equal(new Set(definition.steps.map(step => step.id)).size, definition.steps.length);
        this.inputs = definition.inputs;
        this.actors = definition.actors;
        this.prefills = definition.prefills;
        this.steps = definition.steps;
    }

    complete() {
        assert.equal(this.index, this.steps.length, 'The walkthrough must consume every configured step.');
    }

    async advance(page, id, action = async () => {}) {
        if (!this.mode) return action();
        const step = this.steps[this.index];
        assert.equal(step?.id, id, 'The runner and companion YAML disagree about the next step.');
        const key = 'permit-walkthrough-companion';
        const panel = page.locator('#' + key);
        if (this.mode === 'manual') await page.bringToFront();
        await page.evaluate(({ key, step, steps, index }) => {
            document.getElementById(key)?.remove();
            const panel = document.createElement('aside');
            panel.id = key;
            panel.setAttribute('aria-label', 'Walkthrough Companion');
            panel.style.cssText = 'position:fixed;right:20px;bottom:20px;z-index:99999;width:min(330px,calc(100vw - 40px));padding:16px;background:#10233c;color:#fff;border-radius:12px;box-shadow:0 8px 30px #0005;font:14px/1.5 system-ui';
            const add = (tag, text) => {
                const element = document.createElement(tag);
                element.textContent = text;
                panel.append(element);
                return element;
            };
            add('strong', 'Walkthrough Companion');
            add('p', `Step ${index + 1} of ${steps.length} · ${step.actor}`);
            add('p', step.title);
            if (step.instruction) add('p', step.instruction);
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
            if (step.start_over) {
                const warning = add('p', 'Start with a new blank rehearsal store? The current rehearsal store will be discarded.');
                warning.hidden = true;
                const confirm = control('Confirm start over', () => { panel.dataset.choice = 'restart'; });
                const cancel = control('Cancel', () => { warning.hidden = confirm.hidden = cancel.hidden = true; });
                confirm.hidden = cancel.hidden = true;
                control('Start over', () => { warning.hidden = confirm.hidden = cancel.hidden = false; });
            }
            document.body.append(panel);
        }, { key, step, steps: this.steps, index: this.index });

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
        await panel.evaluate(element => element.remove());
        if (choice === 'restart') throw new Restart();
        this.index++;
        return action();
    }
}

module.exports = Companion;
