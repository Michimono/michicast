import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { jsonResponse, pointer, releaseListeners, trackListeners } from './dom.js';

const nodeTypes = [
    { type: 'source', label: 'Source', category: 'source', has_input: false, has_output: true, accepts: [] },
    { type: 'filter', label: 'Filter', category: 'transform', has_input: true, has_output: true, accepts: ['source', 'filter'] },
    { type: 'transform', label: 'Transform', category: 'transform', has_input: true, has_output: true, accepts: ['source', 'filter', 'mapping'] },
    { type: 'mapping', label: 'Mapping', category: 'transform', has_input: true, has_output: true, accepts: ['source', 'filter', 'transform'] },
    { type: 'destination', label: 'Destination', category: 'destination', has_input: true, has_output: false, accepts: ['source', 'filter', 'transform', 'mapping'] },
];

function payload(overrides = {}) {
    return {
        can_edit: true,
        csrf: 'csrf-token',
        project: { id: 1, name: 'News', status: 'draft', status_label: 'Draft' },
        urls: { update: '/pipelines/1' },
        permissions: {},
        sources: [
            { id: 7, name: 'Feed', type: 'rss', type_label: 'RSS', archived: false },
        ],
        destinations: [
            { id: 9, name: 'Channel', type: 'telegram', type_label: 'Telegram', archived: false },
        ],
        issues: [],
        routes: [],
        catalog: {
            node_types: nodeTypes,
            source_types: [
                { type: 'rss', label: 'RSS', schema: [{ name: 'title', label: 'Title', description: 'Headline' }] },
            ],
            destination_types: [
                { type: 'telegram', label: 'Telegram', schema: [{ name: 'text', label: 'Text', required: true }] },
            ],
            limits: { nodes: 60, edges: 120 },
        },
        graph: {
            version: 1,
            nodes: [],
            edges: [],
            viewport: { x: 40, y: 24, zoom: 1 },
        },
        ...overrides,
    };
}

function mappingGraph() {
    return payload({
        graph: {
            version: 1,
            viewport: { x: 40, y: 24, zoom: 1 },
            nodes: [
                { id: 'source-1', type: 'source', x: 0, y: 0, config: { source_id: 7 } },
                {
                    id: 'map-1',
                    type: 'mapping',
                    x: 320,
                    y: 0,
                    config: {
                        mapping: {
                            version: 1,
                            steps: [
                                { id: 'step-1', operation: 'set_field', order: 0, config: { field: 'text', value: 'Hello from the feed' } },
                            ],
                        },
                    },
                },
                { id: 'filter-1', type: 'filter', x: 320, y: 160, config: { rules: [] } },
                { id: 'dest-1', type: 'destination', x: 640, y: 0, config: { destination_id: 9 } },
            ],
            edges: [
                { id: 'edge-1', from: 'source-1', to: 'map-1' },
                { id: 'edge-2', from: 'map-1', to: 'dest-1' },
            ],
        },
    });
}

function mount(editorPayload) {
    document.body.innerHTML = `
        <p data-pipeline-save-status data-state="saved" title="All changes are saved"><span data-pipeline-save-text>Saved</span></p>
        <span data-pipeline-name></span>
        <span data-pipeline-status></span>
        <div data-pipeline-lifecycle></div>
        <button type="button" data-pipeline-issues data-open-panel="issues" hidden></button>
        <div data-pipeline-editor>
            <div data-canvas tabindex="0">
                <div data-world>
                    <svg data-edges>
                        <g data-edge-layer></g>
                        <path data-draft-edge></path>
                        <path data-draft-arrow></path>
                    </svg>
                    <div data-nodes></div>
                </div>
            </div>
            <nav data-palette>
                <button type="button" data-palette-add="source">Source</button>
                <button type="button" data-palette-add="filter">Filter</button>
                <button type="button" data-palette-add="mapping">Mapping</button>
                <button type="button" data-palette-add="destination">Destination</button>
            </nav>
            <div data-palette-ghost hidden></div>
            <div data-empty-state hidden></div>
            <button type="button" data-undo></button>
            <button type="button" data-redo></button>
            <span data-zoom-level></span>
            <aside data-inspector hidden></aside>
            <div data-pipeline-toast hidden><p data-pipeline-toast-text></p></div>
        </div>
    `;
    document.querySelector('[data-pipeline-editor]').setAttribute('data-pipeline-editor', JSON.stringify(editorPayload));
}

async function boot(editorPayload) {
    releaseListeners();
    sessionStorage.clear();
    vi.resetModules();
    vi.stubGlobal('fetch', vi.fn(async () => jsonResponse({
        issues: [],
        routes: [],
        project: { id: 1, name: 'News', status: 'draft', status_label: 'Draft' },
    })));
    window.confirm = () => false;
    trackListeners();
    mount(editorPayload);
    await import('../../resources/js/pipeline-editor.js');
}

function node(id) {
    return document.querySelector(`[data-node-id="${id}"]`);
}

function selectNode(id) {
    pointer('pointerdown', node(id).querySelector('[data-node-title]'));
    pointer('pointerup', window);
}

async function savedGraph() {
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true }));

    await vi.waitFor(() => {
        expect(document.querySelector('[data-pipeline-save-text]').textContent).toBe('Saved');
    });

    const save = fetch.mock.calls.find((call) => call[1]?.method === 'PATCH');
    expect(save?.[0]).toBe('/pipelines/1');
    expect(save[1].headers['X-CSRF-TOKEN']).toBe('csrf-token');
    expect(save[1].headers['Content-Type']).toBe('application/json');

    return JSON.parse(save[1].body);
}

beforeEach(() => {
    document.body.innerHTML = '';
});

afterEach(() => {
    releaseListeners();
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

test('adding a node posts the graph document the pipeline endpoint accepts', async () => {
    await boot(payload());

    document.querySelector('[data-palette-add="filter"]').click();
    const body = await savedGraph();

    expect(body.graph.version).toBe(1);
    expect(body.graph.edges).toEqual([]);
    expect(body.graph.viewport).toEqual({ x: expect.any(Number), y: expect.any(Number), zoom: expect.any(Number) });
    expect(body.graph.nodes).toEqual([
        {
            id: expect.stringMatching(/^[A-Za-z0-9_-]{1,64}$/),
            type: 'filter',
            x: expect.any(Number),
            y: expect.any(Number),
            config: { rules: [] },
        },
    ]);
    expect(document.querySelectorAll('[data-node-id]')).toHaveLength(1);
});

test('connecting a source to a filter posts that edge', async () => {
    await boot(payload({
        graph: {
            version: 1,
            viewport: { x: 40, y: 24, zoom: 1 },
            nodes: [
                { id: 'source-1', type: 'source', x: 0, y: 0, config: { source_id: 7 } },
                { id: 'filter-1', type: 'filter', x: 400, y: 0, config: { rules: [] } },
            ],
            edges: [],
        },
    }));

    document.elementFromPoint = () => node('filter-1');
    pointer('pointerdown', node('source-1').querySelector('[data-handle][data-side="right"]'));
    pointer('pointermove', window, { clientX: 80, clientY: 24 });
    pointer('pointerup', window);

    const body = await savedGraph();

    expect(body.graph.edges).toEqual([
        expect.objectContaining({
            id: expect.stringMatching(/^edge-[A-Za-z0-9_-]+$/),
            from: 'source-1',
            to: 'filter-1',
        }),
    ]);
});

test('a source cannot connect to another source and the editor says why', async () => {
    await boot(payload({
        graph: {
            version: 1,
            viewport: { x: 40, y: 24, zoom: 1 },
            nodes: [
                { id: 'source-1', type: 'source', x: 0, y: 0, config: { source_id: 7 } },
                { id: 'source-2', type: 'source', x: 400, y: 0, config: { source_id: null } },
            ],
            edges: [],
        },
    }));

    document.elementFromPoint = () => node('source-2');
    pointer('pointerdown', node('source-1').querySelector('[data-handle]'));
    pointer('pointermove', window, { clientX: 80, clientY: 24 });
    pointer('pointerup', window);

    expect(document.querySelector('[data-pipeline-toast-text]').textContent).toBe('A source has no input.');
    expect(document.querySelector('[data-edge-layer]').childElementCount).toBe(0);
});

test('deleting a node removes it and the edges that touched it from the posted graph', async () => {
    await boot(payload({
        graph: {
            version: 1,
            viewport: { x: 40, y: 24, zoom: 1 },
            nodes: [
                { id: 'source-1', type: 'source', x: 0, y: 0, config: { source_id: 7 } },
                { id: 'filter-1', type: 'filter', x: 400, y: 0, config: { rules: [] } },
            ],
            edges: [{ id: 'edge-1', from: 'source-1', to: 'filter-1' }],
        },
    }));

    selectNode('source-1');
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete', bubbles: true }));

    const body = await savedGraph();

    expect(body.graph.nodes.map((entry) => entry.id)).toEqual(['filter-1']);
    expect(body.graph.edges).toEqual([]);
    expect(node('source-1')).toBeNull();
});

test('deleting a selected connection removes only that edge', async () => {
    await boot(payload({
        graph: {
            version: 1,
            viewport: { x: 40, y: 24, zoom: 1 },
            nodes: [
                { id: 'source-1', type: 'source', x: 0, y: 0, config: { source_id: 7 } },
                { id: 'filter-1', type: 'filter', x: 400, y: 0, config: { rules: [] } },
            ],
            edges: [{ id: 'edge-1', from: 'source-1', to: 'filter-1' }],
        },
    }));

    pointer('pointerdown', document.querySelector('.pipeline-edge-group'));
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete', bubbles: true }));

    const body = await savedGraph();

    expect(body.graph.nodes).toHaveLength(2);
    expect(body.graph.edges).toEqual([]);
});

test('a rejected graph stays unsaved and the editor shows the reason', async () => {
    await boot(payload());
    fetch.mockImplementation(async () => jsonResponse({
        message: 'The pipeline could not be saved.',
        errors: { graph: ['The pipeline graph is malformed.'] },
    }, 422));

    document.querySelector('[data-palette-add="filter"]').click();
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true }));

    await vi.waitFor(() => {
        expect(document.querySelector('[data-pipeline-save-text]').textContent).toBe('Could not save');
    });

    expect(document.querySelector('[data-pipeline-save-status]').dataset.state).toBe('error');
    expect(document.querySelector('[data-pipeline-toast-text]').textContent).toBe('The pipeline graph is malformed.');
    expect(document.querySelectorAll('[data-node-id]')).toHaveLength(1);
});

test('autosave keeps the caret and scroll position in the inspector field', async () => {
    await boot(mappingGraph());
    selectNode('map-1');

    const before = document.querySelector('#map-value-0');
    before.focus();
    before.setSelectionRange(6, 11);
    before.scrollTop = 18;
    before.dispatchEvent(new Event('input', { bubbles: true }));
    before.setSelectionRange(6, 11);
    before.scrollTop = 18;

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true }));

    await vi.waitFor(() => {
        expect(document.querySelector('[data-pipeline-save-text]').textContent).toBe('Saved');
    });

    const after = document.querySelector('#map-value-0');
    expect(after).not.toBe(before);
    expect(after.value).toBe('Hello from the feed');
    expect(after.selectionStart).toBe(6);
    expect(after.selectionEnd).toBe(11);
    expect(after.scrollTop).toBe(18);
    expect(document.activeElement).toBe(after);
});

test('a resized textarea keeps its size across autosave and does not carry it to another node', async () => {
    await boot(mappingGraph());
    selectNode('map-1');

    const before = document.querySelector('#map-value-0');
    before.style.height = '180px';
    before.style.width = '320px';
    before.dispatchEvent(new Event('input', { bubbles: true }));

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true }));

    await vi.waitFor(() => {
        expect(document.querySelector('[data-pipeline-save-text]').textContent).toBe('Saved');
    });

    const after = document.querySelector('#map-value-0');
    expect(after.style.height).toBe('180px');
    expect(after.style.width).toBe('320px');

    selectNode('filter-1');

    expect(document.querySelector('#map-value-0')).toBeNull();
    document.querySelectorAll('[data-inspector] textarea').forEach((element) => {
        expect(element.style.height).toBe('');
        expect(element.style.width).toBe('');
    });
});

test('validation warnings show on the issues control and on the node they belong to', async () => {
    await boot(payload({
        issues: [
            { level: 'warning', message: 'This filter keeps every item.', node_id: 'filter-1' },
        ],
        graph: {
            version: 1,
            viewport: { x: 40, y: 24, zoom: 1 },
            nodes: [
                { id: 'filter-1', type: 'filter', x: 0, y: 0, config: { rules: [] } },
            ],
            edges: [],
        },
    }));

    const issues = document.querySelector('[data-pipeline-issues]');
    expect(issues.hidden).toBe(false);
    expect(issues.textContent).toContain('1');
    expect(issues.textContent).toContain('warning');
    expect(issues.title).toContain('do not block playing');

    issues.click();

    expect(document.querySelector('[data-inspector]').textContent).toContain('This filter keeps every item.');
    expect(document.querySelector('[data-inspector]').textContent).toContain('Warning');

    selectNode('filter-1');

    expect(document.querySelector('[data-inspector]').textContent).toContain('This filter keeps every item.');
});

test('the connections show the latest live run and can switch back to the latest test', async () => {
    const trace = (overrides) => ({
        edge_id: 'edge-1',
        from_node_id: 'source-1',
        to_node_id: 'dest-1',
        status: 'flowed',
        status_label: 'Items flowed',
        items_in: 3,
        items_out: 1,
        summary: null,
        recorded_at: '2026-03-15T10:00:00+00:00',
        ...overrides,
    });

    // jsdom has no layout; give the connection a midpoint so its badge renders.
    const proto = window.SVGElement.prototype;
    proto.getTotalLength = () => 100;
    proto.getPointAtLength = () => ({ x: 200, y: 40 });

    const editorPayload = payload({
        urls: { update: '/pipelines/1', run: '/pipelines/1/runs/__RUN__' },
        traces: [trace({ run_id: 4, live: false, items_out: 2, outcomes: { delivered: 2, scheduled: 0, skipped: 1, failed: 0 } })],
        run_traces: [trace({ run_id: 5, live: true, outcomes: { delivered: 1, scheduled: 0, skipped: 1, failed: 1 } })],
        graph: {
            version: 1,
            viewport: { x: 40, y: 24, zoom: 1 },
            nodes: [
                { id: 'source-1', type: 'source', x: 0, y: 0, config: { source_id: 7 } },
                { id: 'dest-1', type: 'destination', x: 400, y: 0, config: { destination_id: 9 } },
            ],
            edges: [{ id: 'edge-1', from: 'source-1', to: 'dest-1' }],
        },
    });
    editorPayload.catalog.destination_types[0].fields = [];

    await boot(editorPayload);

    const runButton = document.querySelector('[data-trace-view="run"]');
    const testButton = document.querySelector('[data-trace-view="test"]');

    expect(runButton.getAttribute('aria-pressed')).toBe('true');
    expect(testButton.getAttribute('aria-pressed')).toBe('false');

    const badge = document.querySelector('.pipeline-edge-badge');
    expect(badge.classList.contains('is-failed')).toBe(true);
    expect(badge.querySelector('title').textContent).toContain('in the latest run');
    expect(badge.querySelector('text').textContent).toBe('1');

    selectNode('dest-1');
    document.querySelector('[data-panel-tab="configure"]').click();

    const summary = document.querySelector('[data-destination-trace]');
    expect(summary.textContent).toContain('Latest run here');
    expect(summary.querySelector('[data-outcome="delivered"]').textContent).toContain('1');
    expect(summary.querySelector('[data-outcome="failed"]').textContent).toContain('1');
    expect(summary.querySelector('a').getAttribute('href')).toBe('/pipelines/1/runs/5');

    testButton.click();

    // The switch re-renders, so look its buttons up again.
    expect(document.querySelector('[data-trace-view="test"]').getAttribute('aria-pressed')).toBe('true');
    expect(document.querySelector('[data-trace-view="run"]').getAttribute('aria-pressed')).toBe('false');
    expect(document.querySelector('.pipeline-edge-badge text').textContent).toBe('2');
    expect(document.querySelector('.pipeline-edge-badge').classList.contains('is-failed')).toBe(false);

    const testSummary = document.querySelector('[data-destination-trace]');
    expect(testSummary.textContent).toContain('Latest test here');
    expect(testSummary.textContent).toContain('Would publish');
    expect(testSummary.querySelector('[data-outcome="failed"]')).toBeNull();

    delete proto.getTotalLength;
    delete proto.getPointAtLength;
});

test('the trace switch stays hidden until something has run', async () => {
    await boot(payload());

    expect(document.querySelector('[data-trace-switch]').hidden).toBe(true);
});
