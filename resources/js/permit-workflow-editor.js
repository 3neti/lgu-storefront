import * as monaco from 'monaco-editor/esm/vs/editor/editor.api.js';
import 'monaco-editor/esm/vs/editor/editor.all.js';
import EditorWorker from 'monaco-editor/esm/vs/editor/editor.worker.js?worker';
import YamlWorker from './permit-workflow-yaml.worker.js?worker';
import { configureMonacoYaml } from 'monaco-yaml';

function initialize() {
    const textarea = document.getElementById('workflow-yaml');
    const container = document.getElementById('workflow-monaco');
    if (!textarea || !container) return;

    const uri = monaco.Uri.parse('file:///permit-workflow.yaml');
    const schema = JSON.parse(container.dataset.schema);
    self.MonacoEnvironment = {
        getWorker: (_moduleId, label) => label === 'yaml' ? new YamlWorker() : new EditorWorker(),
    };
    const schemas = [{ uri: 'https://lgu.test/schemas/permit-workflow.json', fileMatch: [uri.toString()], schema }];
    configureMonacoYaml(monaco, {
        enableSchemaRequest: false, schemas, completion: true, hover: true, validate: true,
    });
    const model = monaco.editor.createModel(textarea.value, 'yaml', uri);

    container.hidden = false;
    let editor;
    try {
        editor = monaco.editor.create(container, {
            model,
            ariaLabel: 'Workflow YAML editor',
            automaticLayout: true,
            tabSize: 2,
            insertSpaces: true,
            minimap: { enabled: false },
            scrollBeyondLastLine: false,
            accessibilitySupport: 'auto',
            wordWrap: 'on',
            quickSuggestions: { other: true, strings: true, comments: false },
        });
    } catch (error) {
        container.hidden = true;
        model.dispose();
        console.error('Workflow editor could not initialize.', error);
        return;
    }

    const sync = () => {
        textarea.value = model.getValue();
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
    };
    model.onDidChangeContent(sync);
    textarea.required = false;
    textarea.hidden = true;
    document.getElementById('workflow-editor-help').hidden = false;
    textarea.labels[0]?.addEventListener('click', event => {
        event.preventDefault();
        editor.focus();
    });
}

// Run after Bagisto replaces the server-rendered editor during its Vue mount.
if (document.readyState === 'complete') initialize();
else window.addEventListener('load', initialize, { once: true });
