(() => {
    const slug = value => value.replaceAll('_', ' ');

    function draw(canvas, workflow) {
        const entries = [];
        const visited = new Set();
        const walk = step => {
            if (visited.has(step)) return;
            visited.add(step);
            entries.push(step);
            Object.values(workflow.steps[step].transitions).forEach(walk);
        };
        walk(workflow.start);

        const positions = new Map(entries.map((id, index) => [id, index]));
        const edges = entries.flatMap((id, index) => Object.entries(workflow.steps[id].transitions)
            .map(([outcome, target]) => ({ index, outcome, target: positions.get(target) })));
        const nodeX = 20;
        const guarded = entries.map(id => Object.entries(workflow.steps[id].guarded_transitions || {}));
        const nodeWidth = guarded.some(transitions => transitions.length) ? 395 : 325;
        const nodeRight = nodeX + nodeWidth;
        const center = nodeX + nodeWidth / 2;
        const rows = [18];
        guarded.forEach((transitions, index) => rows.push(rows[index] + 105 + transitions.length * 37));
        const y = row => rows[row];
        const returns = guarded.flatMap((transitions, index) => transitions.flatMap(([outcome, transition], offset) => {
            const target = positions.get(transition.target);
            return target !== index ? [{ outcome, index, target, offset }] : [];
        }));
        const chain = edges.filter(edge => edge.target === edge.index + 1);
        const branches = edges.filter(edge => edge.target !== edge.index + 1);
        const namespace = 'http://www.w3.org/2000/svg';
        const add = (parent, tag, attributes, label) => {
            const node = document.createElementNS(namespace, tag);
            Object.entries(attributes).forEach(([name, value]) => node.setAttribute(name, value));
            if (label) node.textContent = label;
            parent.append(node);
            return node;
        };
        const svg = document.createElementNS(namespace, 'svg');
        const lanes = branches.length + returns.length;
        const width = nodeRight + (lanes ? 160 + lanes * 24 : 24);
        const height = y(entries.length) - 19;
        svg.setAttribute('width', width);
        svg.setAttribute('height', height);
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', `${slug(workflow.workflow)} version ${workflow.version} workflow`);
        const marker = add(add(svg, 'defs', {}), 'marker', {
            id: 'permit-workflow-arrow', viewBox: '0 0 8 8', refX: 7, refY: 4,
            markerWidth: 7, markerHeight: 7, orient: 'auto',
        });
        add(marker, 'path', { d: 'M 0 0 L 8 4 L 0 8 Z', fill: '#557992' });

        for (const edge of chain) {
            add(svg, 'path', {
                class: 'workflow-edge', d: `M ${center} ${y(edge.index) + 68} V ${y(edge.target) - 1}`,
                'marker-end': 'url(#permit-workflow-arrow)',
            });
            add(svg, 'text', { class: 'workflow-outcome', x: center + 9, y: y(edge.target) - 15 }, slug(edge.outcome));
        }
        branches.forEach((edge, lane) => {
            const x = nodeRight + 134 + lane * 24;
            const top = y(edge.index) + 22;
            const bottom = y(edge.target) + 47;
            add(svg, 'path', {
                class: 'workflow-edge workflow-branch', d: `M ${nodeRight} ${top} H ${x} V ${bottom} H ${nodeRight + 1}`,
                'marker-end': 'url(#permit-workflow-arrow)',
            });
            add(svg, 'text', { class: 'workflow-outcome', x: nodeRight + 7, y: top - 5 }, slug(edge.outcome));
        });
        returns.forEach((edge, lane) => {
            const x = nodeRight + 134 + (branches.length + lane) * 24;
            const top = y(edge.index) + 89 + edge.offset * 37;
            const bottom = y(edge.target) + 54;
            add(svg, 'path', {
                class: 'workflow-edge workflow-guard-edge',
                d: `M ${nodeRight} ${top} H ${x} V ${bottom} H ${nodeRight + 1}`,
                'marker-end': 'url(#permit-workflow-arrow)',
            });
        });
        entries.forEach((id, index) => {
            const step = workflow.steps[id];
            const top = y(index);
            const node = add(svg, 'g', { 'data-workflow-step': id });
            add(node, 'title', {}, `${id}: ${Object.entries(step.transitions).map(([outcome, target]) => `${outcome} → ${target}`).join(', ')}`);
            add(node, 'rect', {
                class: id === workflow.start ? 'workflow-node workflow-start' : 'workflow-node',
                x: nodeX, y: top, width: nodeWidth, height: 68, rx: 8,
            });
            add(node, 'text', { class: 'workflow-title', x: nodeX + 12, y: top + 20 }, `${id === workflow.start ? 'Start · ' : ''}${slug(id)}`);
            add(node, 'text', { x: nodeX + 12, y: top + 39 }, slug(step.action));
            add(node, 'text', { x: nodeX + 12, y: top + 56 }, `Assigned to ${slug(step.assigned_to)}`);
            guarded[index].forEach(([outcome, transition], offset) => {
                const guardTop = top + 73 + offset * 37;
                const rule = add(node, 'g', { 'data-workflow-guard': outcome, 'data-workflow-target': transition.target });
                add(rule, 'rect', { class: 'workflow-guard', x: nodeX, y: guardTop, width: nodeWidth, height: 32, rx: 5 });
                const target = transition.target === id ? 'stay here' : slug(transition.target);
                add(rule, 'text', { x: nodeX + 10, y: guardTop + 12 }, `${slug(outcome)} → ${target}`);
                add(rule, 'text', { class: 'workflow-guard-condition', x: nodeX + 10, y: guardTop + 25 }, `Requires ${slug(transition.guard)}`);
            });
        });
        canvas.replaceChildren(svg);
    }

    function initialize() {
        const editor = document.getElementById('workflow-yaml');
        const panel = document.querySelector('[data-workflow-diagram]');
        if (!panel) return;
        const canvas = panel.querySelector('[data-workflow-canvas]');
        const status = panel.querySelector('[data-workflow-status]');
        if (panel.dataset.savedWorkflow) {
            const workflow = JSON.parse(panel.dataset.savedWorkflow);
            draw(canvas, workflow);
            status.textContent = `${slug(workflow.workflow)} v${workflow.version} · Saved definition`;
            return;
        }
        if (!editor) return;
        const token = editor.form.elements._token.value;
        let debounce;
        let request;
        let version = 0;

        async function preview(yaml, revision) {
            request = new AbortController();
            try {
                const response = await fetch(panel.dataset.previewUrl, {
                    method: 'POST', signal: request.signal,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
                    body: JSON.stringify({ yaml }),
                });
                const result = await response.json();
                if (revision !== version) return;
                if (!response.ok) throw new Error(result.message || 'The preview could not be loaded.');
                draw(canvas, result.workflow);
                status.textContent = result.error || `${slug(result.workflow.workflow)} v${result.workflow.version} · Validation passed`;
            } catch (error) {
                if (revision !== version || error.name === 'AbortError') return;
                status.textContent = canvas.childElementCount
                    ? `${error.message} Showing the last valid diagram.`
                    : error.message;
            }
        }

        function schedule() {
            const revision = ++version;
            clearTimeout(debounce);
            request?.abort();
            if (!editor.value.trim()) {
                canvas.replaceChildren();
                status.textContent = 'Enter YAML to preview the workflow.';
                return;
            }
            status.textContent = 'Checking workflow…';
            debounce = setTimeout(() => preview(editor.value, revision), 350);
        }

        editor.addEventListener('input', schedule);
        schedule();
    }

    // Bagisto mounts Vue on DOMContentLoaded and replaces the editor nodes.
    window.addEventListener('load', initialize, { once: true });
})();
