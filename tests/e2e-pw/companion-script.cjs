const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const commissioning = [
    'catalogue', 'starter-roles', 'classifications', 'workflow', 'fee-draft', 'fee-publish', 'template', 'questions',
];
const lifecycle = [
    'staffing', 'service', 'answers', 'register', 'application', 'documents', 'submit',
    'review-notice', 'review', 'assessment', 'verification-notice', 'verification', 'approval-notice',
    'approval', 'payment-request', 'assessment-notice', 'qr', 'payment', 'invoice', 'collection',
    'receipt', 'receipt-download', 'authorization', 'issue', 'release', 'permit-download', 'finished',
];

function settings(base = {}, override = {}) {
    const panel = { width_px: 370, placement: 'bottom-right', offset_px: 20, draggable: true, remember_position: true, ...base.panel, ...override.panel };
    const controls = {
        next: 'Next', play: 'Play', pause: 'Pause', finish: 'Finish', restart: 'Start over', confirm: 'Confirm start over', cancel: 'Cancel',
        confirmation: 'Discard this rehearsal store and start with a fresh one?',
        show_outline: true, show_restart: true, guidance_open: false, ...base.controls, ...override.controls,
    };
    assert.ok(Number.isInteger(panel.width_px) && panel.width_px >= 240 && panel.width_px <= 620, 'Panel width must be 240–620 px.');
    assert.ok(Number.isInteger(panel.offset_px) && panel.offset_px >= 0 && panel.offset_px <= 48, 'Panel offset must be 0–48 px.');
    assert.match(panel.placement, /^(top|bottom)-(left|right)$/);
    for (const key of ['draggable', 'remember_position']) assert.equal(typeof panel[key], 'boolean', key);
    for (const key of ['show_outline', 'show_restart', 'guidance_open']) assert.equal(typeof controls[key], 'boolean', key);
    for (const key of ['next', 'play', 'pause', 'finish', 'restart', 'confirm', 'cancel', 'confirmation']) {
        assert.ok(typeof controls[key] === 'string' && controls[key].trim() && controls[key].length <= 160, 'Invalid control text: ' + key);
    }
    const playback = { delay_ms: 1500, ...base.playback, pause_on_entry: false, ...override.playback };
    assert.ok(Number.isInteger(playback.delay_ms) && playback.delay_ms >= 250 && playback.delay_ms <= 30000, 'Playback delay must be 250–30000 ms.');
    assert.equal(typeof playback.pause_on_entry, 'boolean', 'Playback pause_on_entry must be a boolean.');
    return { panel, controls, playback };
}

const documentPreviews = {
    payment: 'payment_request',
    invoice: 'paid_invoice',
    'receipt-download': 'official_receipts',
    'permit-download': 'issued_permit',
};

function validateCompanion(definition) {
    assert.equal(definition.version, 2);
    assert.ok(definition.inputs && Array.isArray(definition.steps));
    const root = fs.realpathSync(path.resolve(__dirname, '../..'));
    for (const [key, asset] of Object.entries(definition.inputs)) {
        if (typeof asset !== 'string' || !asset.includes('/')) continue;
        const file = path.resolve(root, asset);
        assert.ok(!path.isAbsolute(asset) && file.startsWith(root + path.sep) && fs.existsSync(file)
            && fs.realpathSync(file).startsWith(root + path.sep) && fs.statSync(file).isFile(), 'Missing or unsafe fixture: ' + key);
    }
    const seen = new Set();
    const available = new Set();
    const sampleFields = {
        answers: ['employee_count'],
        application: ['business_name', 'owner_name', 'business_address', 'nature_of_business', 'contact_number'],
        receipt: ['receipt_number'],
    };
    for (const step of definition.steps) {
        assert.match(step.id, /^[a-z][a-z-]*$/);
        assert.ok(!seen.has(step.id), 'Duplicate step: ' + step.id);
        seen.add(step.id);
        assert.ok(step.title && step.actor && typeof step.tutorial === 'string' && step.tutorial.trim(), 'Missing guidance: ' + step.id);
        assert.ok(['welcome', ...commissioning, ...lifecycle, 'pause'].includes(step.next?.action), 'Unsupported Next action: ' + step.id);
        for (const required of step.requires ?? []) {
            assert.ok(available.has(required), step.id + ' requires ' + required);
        }
        for (const [field, value] of Object.entries(step.inputs ?? {})) {
            assert.ok(sampleFields[step.next.action]?.includes(field) && typeof value === 'string', 'Unsupported sample input on ' + step.id + ': ' + field);
        }
        if (step.show_document !== undefined) {
            assert.equal(step.show_document, documentPreviews[step.next.action], 'Unsupported document preview: ' + step.id);
        }
        available.add(step.next.action);
        for (const key of Object.values(step.assets ?? {})) {
            assert.ok(typeof definition.inputs[key] === 'string' && definition.inputs[key].includes('/'), 'Unknown asset on ' + step.id + ': ' + key);
        }
        try { step.ui = settings(definition.ui, step.ui); }
        catch (error) { throw new Error(step.id + ': ' + error.message, { cause: error }); }
    }
    const actions = definition.steps.map(step => step.next.action).filter(action => action !== 'pause');
    assert.equal(actions[0], 'welcome', 'Begin the walkthrough at welcome.');
    const setup = actions.slice(1, commissioning.length + 1);
    assert.deepEqual([...setup].sort(), [...commissioning].sort(), 'Commission every required input exactly once before staffing.');
    assert.ok(setup.indexOf('classifications') < setup.indexOf('questions'), 'questions requires classifications.');
    assert.ok(setup.indexOf('classifications') < setup.indexOf('fee-draft'), 'fee-draft requires classifications.');
    assert.equal(setup.indexOf('fee-draft') + 1, setup.indexOf('fee-publish'), 'fee-publish requires the immediately preceding fee preview.');
    for (const [index, action] of lifecycle.entries()) {
        assert.equal(actions[commissioning.length + 1 + index], action, action + ' requires ' + (lifecycle[index - 1] ?? 'completed commissioning'));
    }
    assert.equal(actions.length, 1 + commissioning.length + lifecycle.length);
    assert.equal(definition.steps.at(-1).next.action, 'finished', 'Finish must be the last step.');
    return definition;
}

module.exports = { commissioning, validateCompanion };
