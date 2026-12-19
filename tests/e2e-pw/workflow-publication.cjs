const assert = require('node:assert/strict');

async function publishWorkflow(admin, base, templateName, workflow, templateVersion, recordingDir, edit = yaml => yaml, municipality = 'browser-test', advance = (_page, _id, action) => action()) {
    await admin.goto(base + '/admin/permit-workflow/definitions');
    await admin.getByRole('link', { name: 'Create YAML draft', exact: true }).click();
    await admin.getByRole('link', { name: templateName, exact: true }).click();
    await admin.getByLabel('Municipality key').fill(municipality);
    const editor = admin.locator('#workflow-yaml');
    const template = await editor.inputValue();
    const versionLine = new RegExp('^version: ' + templateVersion + '$', 'm');
    assert.match(template, new RegExp('^workflow: ' + workflow + '$', 'm'));
    assert.match(template, versionLine);
    const version = templateVersion + 1;
    const yaml = edit(template.replace(versionLine, 'version: ' + version)).trim();
    assert.match(yaml, new RegExp('^version: ' + version + '$', 'm'));
    const monaco = admin.getByRole('textbox', { name: 'Workflow YAML editor' });
    if (await monaco.isVisible()) {
        await monaco.focus();
        await admin.keyboard.press('ControlOrMeta+A');
        await monaco.evaluate((element, value) => {
            const clipboardData = new DataTransfer();
            clipboardData.setData('text/plain', value);
            element.dispatchEvent(new ClipboardEvent('paste', { clipboardData, bubbles: true, cancelable: true }));
        }, yaml);
        assert.equal(await editor.inputValue(), yaml);
    } else {
        await editor.fill(yaml);
    }
    await admin.getByRole('button', { name: 'Save and review draft', exact: true }).click();
    await admin.getByRole('heading', { name: 'Steps and transitions' }).waitFor();
    await admin.getByText(/Validation passed/).waitFor();
    const definition = Number(new URL(admin.url()).pathname.split('/').at(-1));
    assert.ok(Number.isInteger(definition) && definition > 0);
    if (recordingDir) await admin.screenshot({ path: recordingDir + '/' + workflow + ' YAML review.png' });

    await advance(admin, 'workflow', () =>
        admin.getByRole('button', { name: 'Publish workflow definition', exact: true }).click());
    await admin.getByRole('status').getByText(/Workflow published/).waitFor();
    await admin.getByRole('link', { name: 'Open Permit Workflow', exact: true }).click();
    const published = admin.locator('select[name="default[definition_id]"]').locator('option[value="' + definition + '"]');
    await published.waitFor({ state: 'attached' });
    assert.match(await published.textContent(), new RegExp(workflow + ' v' + version));
    console.log('PASS: Created, reviewed and published ' + workflow + ' v' + version + ' in Admin (definition #' + definition + ').');
    return { definition, yaml };
}

module.exports = publishWorkflow;
