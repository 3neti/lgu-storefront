const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const Companion = require('./walkthrough-companion.cjs');
const { validateCompanion } = require('./companion-script.cjs');

const load = () => Companion.parse(readFileSync(path.join(__dirname, '../Fixtures/blank-store-commissioning/companion.yaml'), 'utf8'));

test('a script can reorder commissioning actions, insert a pause, and relabel controls', () => {
    const script = load();
    const workflow = script.steps.findIndex(step => step.next.action === 'workflow');
    const template = script.steps.findIndex(step => step.next.action === 'template');
    [script.steps[workflow], script.steps[template]] = [script.steps[template], script.steps[workflow]];
    script.steps.splice(template, 0, {
        id: 'inspect-workflow', actor: 'Operator', title: 'Pause before review',
        tutorial: 'Inspect the workflow before publishing.', next: { action: 'pause' },
        ui: { panel: { width_px: 440, placement: 'top-left' }, controls: { next: 'Continue review' } },
    });
    const validated = validateCompanion(script);
    assert.equal(validated.steps[workflow].next.action, 'template');
    assert.equal(validated.steps[template].ui.controls.next, 'Continue review');
    assert.equal(validated.steps[template].ui.panel.width_px, 440);
});

test('a script cannot confirm payment before assessment approval', () => {
    const script = load();
    const approval = script.steps.findIndex(step => step.next.action === 'approval');
    const payment = script.steps.findIndex(step => step.next.action === 'payment');
    [script.steps[approval], script.steps[payment]] = [script.steps[payment], script.steps[approval]];
    assert.throws(() => validateCompanion(script), /payment requires qr/);
});

test('a script cannot select arbitrary actions or an asset outside the repository', () => {
    const script = load();
    script.steps[1].next.action = 'unsupported';
    assert.throws(() => validateCompanion(script), /Unsupported Next action: catalogue/);
    script.steps[1].next.action = 'catalogue';
    script.inputs.registrationDocument = '/tmp/foreign-document.pdf';
    assert.throws(() => validateCompanion(script), /Missing or unsafe fixture: registrationDocument/);
});


test('Admin drafts use the runner validator and preserve bundled inputs and actors', () => {
    const script = load();
    const validate = () => spawnSync(process.execPath, [path.join(__dirname, 'validate-walkthrough-draft.cjs'), 'companion.yaml'], {
        input: JSON.stringify(script), encoding: 'utf8',
    });
    script.ui.panel.width_px = 420;
    const valid = validate();
    assert.equal(valid.status, 0, valid.stderr);
    assert.equal(JSON.parse(valid.stdout)[0].ui.panel.width_px, 420);
    script.inputs.permitArtwork = 'resources/reference/bagisto-research.md';
    const invalid = validate();
    assert.notEqual(invalid.status, 0);
    assert.match(invalid.stderr, /bundled asset references/);
});

test('playback inherits the delay and permits step timing and pause overrides', () => {
    const script = load();
    script.ui.playback = { delay_ms: 1200 };
    script.steps[1].ui = { playback: { delay_ms: 750, pause_on_entry: true } };
    const validated = validateCompanion(script);
    assert.deepEqual(validated.steps[0].ui.playback, { delay_ms: 1200, pause_on_entry: false });
    assert.deepEqual(validated.steps[1].ui.playback, { delay_ms: 750, pause_on_entry: true });
    validated.steps[1].ui.playback.delay_ms = -1;
    assert.throws(() => validateCompanion(validated), /catalogue: Playback delay/);
});

test('document previews are available only on their registered step', () => {
    const script = load();
    const steps = validateCompanion(script).steps;
    assert.equal(steps.find(step => step.id === 'payment').show_document, 'payment_request');
    steps.find(step => step.id === 'payment').show_document = 'issued_permit';
    assert.throws(() => validateCompanion(script), /Unsupported document preview: payment/);
});

test('interactive walkthroughs wait at most 30 minutes per choice without recording video', () => {
    const manual = new Companion('manual');
    assert.equal(manual.shouldRecord(false), false);
    assert.equal(manual.shouldRecord(true), false);
    assert.equal(manual.choiceTimeoutMs, 1800000);
});

test('automated local runs retain video and hosted sessions never record', () => {
    for (const mode of [undefined, 'verify']) {
        const companion = new Companion(mode);
        assert.equal(companion.shouldRecord(false), true);
        assert.equal(companion.shouldRecord(true), false);
        assert.equal(companion.choiceTimeoutMs, 10000);
    }
});
