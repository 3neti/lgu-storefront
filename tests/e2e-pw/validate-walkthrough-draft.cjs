const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Companion = require('./walkthrough-companion.cjs');
const { validateCompanion } = require('./companion-script.cjs');

try {
    const filename = process.argv[2];
    assert.match(filename, /^companion(?:-325)?\.yaml$/);
    const shipped = fs.readFileSync(path.join(__dirname, '../Fixtures/blank-store-commissioning', filename), 'utf8');
    const baseline = Companion.parse(shipped);
    const draft = JSON.parse(fs.readFileSync(0, 'utf8'));

    // Admin scripts can arrange the rehearsal UI but cannot substitute documents,
    // rates, or staff identities used by a commissioned sample.
    assert.deepEqual(draft.inputs, baseline.inputs, 'Keep the selected script’s bundled asset references, classification and fee inputs.');
    assert.deepEqual(draft.actors, baseline.actors, 'Keep the selected script’s rehearsal staff accounts.');
    assert.ok(Array.isArray(draft.steps) && draft.steps.length <= 60, 'Use at most 60 rehearsal steps.');
    for (const step of draft.steps) {
        assert.ok(typeof step.title === 'string' && step.title.length <= 160, 'Use a title of at most 160 characters.');
        assert.ok(typeof step.actor === 'string' && step.actor.length <= 100, 'Use an actor label of at most 100 characters.');
        assert.ok(typeof step.tutorial === 'string' && step.tutorial.length <= 1500, 'Use guidance of at most 1,500 characters.');
    }
    const validated = validateCompanion(draft);
    process.stdout.write(JSON.stringify(validated.steps));
} catch (error) {
    process.stderr.write(error.message);
    process.exitCode = 1;
}
