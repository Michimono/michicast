import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { jsonResponse, releaseListeners, trackListeners } from './dom.js';

function state(overrides = {}) {
    return {
        ready: true,
        csrf: 'csrf-token',
        has_stored_mapping: true,
        proposed_count: 0,
        source: {
            type: 'rss',
            schema: {
                version: 1,
                fields: [{ name: 'title', label: 'Title', type: 'string' }],
            },
            sample: { title: 'Hello' },
        },
        destination: {
            type: 'telegram',
            parse_mode: 'HTML',
            schema: {
                version: 2,
                fields: [{ name: 'text', label: 'Text', type: 'string', required: true }],
            },
        },
        mapping: {
            version: 1,
            steps: [],
            source_provider: 'rss',
            destination_provider: 'telegram',
            source_schema_version: 1,
            destination_schema_version: 2,
        },
        operations: [
            { id: 'set_field', label: 'Set field', primary: true },
            { id: 'trim', label: 'Trim' },
        ],
        date_presets: {},
        preview: {
            data: {},
            errors: [],
            human: { text: '', media: [] },
        },
        urls: {
            update: '/mappings/1',
            preview: '/mappings/1/preview',
            sample: '/mappings/1/sample',
        },
        ...overrides,
    };
}

function mount(editorState) {
    document.body.innerHTML = `
        <div data-mapping-editor>
            <div data-mapping-auto hidden><span data-mapping-auto-text></span></div>
            <div data-mapping-steps></div>
            <div data-mapping-empty></div>
            <button type="button" data-mapping-add>Add step</button>
            <div data-mapping-add-menu hidden></div>
            <p data-mapping-save-status></p>
            <pre data-mapping-preview-text></pre>
            <div data-mapping-preview-media-wrap hidden>
                <ul data-mapping-preview-media></ul>
                <p data-mapping-preview-media-note hidden></p>
            </div>
            <pre data-mapping-preview-raw></pre>
            <div data-mapping-preview-errors></div>
        </div>
    `;
    document.querySelector('[data-mapping-editor]').setAttribute('data-mapping-editor', JSON.stringify(editorState));
}

async function boot(editorState, fetchImpl) {
    releaseListeners();
    vi.resetModules();
    vi.stubGlobal('fetch', vi.fn(fetchImpl ?? (async (url) => {
        if (String(url).includes('preview')) {
            return jsonResponse({ data: { text: 'Hello' }, errors: [], human: { text: 'Hello', media: [] } });
        }

        return jsonResponse({});
    })));
    trackListeners();
    mount(editorState);
    await import('../../resources/js/mapping-editor.js');
}

async function savedMapping() {
    await vi.waitFor(() => {
        const save = fetch.mock.calls.find((call) => call[0] === '/mappings/1');
        expect(save).toBeTruthy();
    });

    const save = fetch.mock.calls.find((call) => call[0] === '/mappings/1');
    expect(save[1].method).toBe('POST');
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

test('adding a set-field step posts the mapping document the update endpoint accepts', async () => {
    await boot(state());

    document.querySelector('[data-mapping-add]').click();
    document.querySelector('[data-op="set_field"]').click();
    document.querySelector('[name="field"]').value = 'text';
    document.querySelector('textarea[name="value"]').value = 'Hello {{title}}';
    document.querySelector('[data-mapping-step-save]').click();

    const body = await savedMapping();

    expect(body._method).toBe('PATCH');
    expect(body.source_data).toEqual({ title: 'Hello' });
    expect(body.mapping).toMatchObject({
        version: 1,
        source_provider: 'rss',
        destination_provider: 'telegram',
        source_schema_version: 1,
        destination_schema_version: 2,
    });
    expect(body.mapping.steps).toEqual([
        {
            id: expect.stringMatching(/^.{1,64}$/),
            operation: 'set_field',
            order: 0,
            config: { field: 'text', value: 'Hello {{title}}' },
        },
    ]);
    expect(document.querySelector('[data-mapping-steps]').textContent).toContain('Hello {{title}}');
});

test('removing a step posts the mapping without it', async () => {
    await boot(state({
        mapping: {
            version: 1,
            steps: [
                { id: 'step-1', operation: 'set_field', order: 0, config: { field: 'text', value: 'Keep' } },
                { id: 'step-2', operation: 'set_field', order: 1, config: { field: 'text', value: 'Drop' } },
            ],
        },
    }));

    const second = document.querySelector('[data-step-id="step-2"]');
    second.querySelector('[data-step-menu-toggle]').click();
    second.querySelector('[data-step-remove]').click();

    const body = await savedMapping();

    expect(body.mapping.steps).toEqual([
        expect.objectContaining({ id: 'step-1', operation: 'set_field', order: 0, config: { field: 'text', value: 'Keep' } }),
    ]);
    expect(document.querySelector('[data-step-id="step-2"]')).toBeNull();
});

test('preview validation errors are shown and a rejected save repeats them', async () => {
    let releasePreview = () => {};
    const previewGate = new Promise((resolve) => {
        releasePreview = resolve;
    });

    await boot(state({
        preview: {
            data: {},
            errors: [{ message: 'Text is required.' }],
            human: { text: '', media: [] },
        },
    }), async (url) => {
        if (String(url) === '/mappings/1') {
            return jsonResponse({
                message: 'The mapping is invalid.',
                errors: [{ message: 'Choose a known mapping step.' }],
            }, 422);
        }

        await previewGate;

        return jsonResponse({ data: {}, errors: [], human: { text: '', media: [] } });
    });

    expect(document.querySelector('[data-mapping-preview-errors]').textContent).toContain('Text is required.');

    document.querySelector('[data-mapping-add]').click();
    document.querySelector('[data-op="set_field"]').click();
    document.querySelector('[name="field"]').value = 'text';
    document.querySelector('textarea[name="value"]').value = 'Hello';
    document.querySelector('[data-mapping-step-save]').click();

    await vi.waitFor(() => {
        expect(document.querySelector('[data-mapping-save-status]').textContent).toBe('The mapping is invalid.');
    });

    expect(document.querySelector('[data-mapping-preview-errors]').textContent).toContain('Choose a known mapping step.');

    releasePreview();
});
