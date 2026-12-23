import { afterEach, expect, it, vi } from 'vitest';
import { VideoPickerInput } from './VideoPickerInput.js';

const explorer = vi.hoisted(() => ({ options: null as any }));
vi.mock('../explorer/ExplorerDialog.js', () => ({
    ExplorerDialog: class {
        constructor(options: unknown) { explorer.options = options; }
        open() {}
    },
}));
const preview = vi.hoisted(() => ({ options: null as any }));
vi.mock('../preview/PreviewDialog.js', () => ({
    PreviewDialog: class {
        constructor(options: unknown) { preview.options = options; }
        open() {}
    },
}));
vi.mock('../video/VideoCard.js', () => ({ createVideoThumb: () => ({ className: 'vp-thumb' }) }));

function fixture() {
    const requests: { resolve: (value: unknown) => void; reject: (error: unknown) => void }[] = [];
    vi.stubGlobal('Craft', { t: (_category: string, message: string) => message, sendActionRequest: vi.fn(() => new Promise((resolve, reject) => {
        requests.push({ resolve, reject });
    })) });
    // Keep the real field actions and request handlers; rendering is exercised in Craft.
    const input = Object.assign(Object.create(VideoPickerInput.prototype), {
        settings: { sourceCount: 1 }, videoUrl: 'https://vimeo.com/1',
        urlInput: { value: 'https://vimeo.com/1' },
        valueInput: { value: 'https://vimeo.com/1', dispatchEvent: vi.fn() },
        currentVideo: null, videoError: null, loadingVideo: false,
        enableExplorer: true, allowLookup: true, explorerOpen: false, requestVersion: 0,
        syncPreview: vi.fn(), debouncedFetchVideo: { cancel: vi.fn() }, liveRegion: { textContent: '' },
    });
    return { input, requests };
}

async function settle() {
    await new Promise((resolve) => setTimeout(resolve, 0));
}

afterEach(() => vi.unstubAllGlobals());

it('shows an explorer selection immediately while an older URL lookup finishes', async () => {
    const { input, requests } = fixture();
    input.fetchVideo();
    input.openExplorer();
    const selected = { url: 'https://vimeo.com/2', title: 'Selected in explorer' };
    explorer.options.onSelect(selected);
    expect(input.loadingVideo).toBe(false);
    expect(input.valueInput.value).toBe(selected.url);
    requests[0].resolve({ data: { url: 'https://vimeo.com/1', title: 'Earlier URL' } });
    await settle();
    expect(input.currentVideo).toEqual(selected);
    expect(input.loadingVideo).toBe(false);
});

it('announces the video a URL turned out to be, until the selection changes', async () => {
    const { input, requests } = fixture();
    vi.stubGlobal('Craft', { ...Craft, t: (_category: string, message: string, params: Record<string, string> = {}) => message.replace('{title}', params.title) });
    input.fetchVideo();
    expect(input.liveRegion.textContent).toBe('');
    requests[0].resolve({ data: { url: 'https://vimeo.com/1', title: 'Product tour' } });
    await settle();
    expect(input.liveRegion.textContent).toBe('Video found: Product tour');

    // A refresh empties it first, so the same title is announced again.
    input.fetchVideo(true);
    expect(input.liveRegion.textContent).toBe('');
    requests[1].resolve({ data: { url: 'https://vimeo.com/1', title: '' } });
    await settle();
    expect(input.liveRegion.textContent).toBe('Video found: https://vimeo.com/1');

    input.removeVideo();
    expect(input.liveRegion.textContent).toBe('');
});

it('leaves a failed lookup to the error alert', async () => {
    const { input, requests } = fixture();
    input.fetchVideo();
    requests[0].resolve({ data: { error: 'Unable to find the video.' } });
    await settle();
    expect(input.videoError).toBe('Unable to find the video.');
    expect(input.liveRegion.textContent).toBe('');
});

it('cancels a queued URL lookup when the explorer supplies the selection', () => {
    const { input } = fixture();
    input.openExplorer();
    explorer.options.onSelect({ url: 'https://vimeo.com/1', title: 'Selected' });
    expect(input.debouncedFetchVideo.cancel).toHaveBeenCalled();
});

it('retains the latest result when duplicate URL lookups finish out of order', async () => {
    const { input, requests } = fixture();
    input.fetchVideo();
    input.fetchVideo();
    requests[1].resolve({ data: { url: input.videoUrl, title: 'Current metadata' } });
    await settle();
    requests[0].resolve({ data: { error: 'Earlier lookup failed' } });
    await settle();
    expect(input.currentVideo.title).toBe('Current metadata');
    expect(input.videoError).toBeNull();
});

it('does not end loading when an older duplicate lookup finishes first', async () => {
    const { input, requests } = fixture();
    input.fetchVideo();
    input.fetchVideo(true);
    requests[0].resolve({ data: { url: input.videoUrl, title: 'Old metadata' } });
    await settle();
    expect(input.loadingVideo).toBe(true);
    expect(input.currentVideo).toBeNull();
    requests[1].resolve({ data: { url: input.videoUrl, title: 'Refreshed metadata' } });
    await settle();
    expect(input.loadingVideo).toBe(false);
    expect(input.currentVideo.title).toBe('Refreshed metadata');
});

it.each([0, 1])('resolves a custom provider URL when the editor commits the input (%i usable sources)', async (sourceCount) => {
    const { input, requests } = fixture();
    input.settings.sourceCount = sourceCount;
    const url = 'https://videos.example.com/watch/custom-123';
    input.setPostedUrl(url);
    input.commitVideoFetch();
    expect(Craft.sendActionRequest).toHaveBeenCalledWith('POST', 'video-picker/videos/get-video', {
        data: { url, fieldId: undefined },
    });
    requests[0].resolve({ data: { url, title: 'Custom provider video' } });
    await settle();
    expect(input.currentVideo.title).toBe('Custom provider video');
});

it('keeps the resolved preview when the input loses focus with the same URL', async () => {
    const { input, requests } = fixture();
    input.fetchVideo();
    // The server can answer with the canonical URL rather than the one typed.
    requests[0].resolve({ data: { url: 'https://vimeo.com/1?canonical', title: 'Resolved' } });
    await settle();
    input.commitVideoFetch();
    expect(Craft.sendActionRequest).toHaveBeenCalledOnce();
    expect(input.currentVideo.title).toBe('Resolved');
});

it('looks the URL up again on commit when the last lookup failed', async () => {
    const { input, requests } = fixture();
    input.fetchVideo();
    requests[0].resolve({ data: { error: 'Unavailable' } });
    await settle();
    input.commitVideoFetch();
    expect(Craft.sendActionRequest).toHaveBeenCalledTimes(2);
});

it.each([
    { statusText: 'Forbidden', expected: 'Forbidden: User is not authorized to perform this action.' },
    // HTTP/2 responses have no status text.
    { statusText: '', expected: 'User is not authorized to perform this action.' },
])('shows a failed lookup as plain text (status text: "$statusText")', async ({ statusText, expected }) => {
    const { input, requests } = fixture();
    input.fetchVideo();
    requests[0].reject({ response: { statusText, data: {
        message: 'User is not authorized to perform this action.',
        file: '/app/src/web/Controller.php',
        line: 521,
    } } });
    await settle();
    expect(input.videoError).toBe(expected);
    expect(input.loadingVideo).toBe(false);
});

it.each([
    { state: 'the id Craft namespaced with the label', rootId: 'fields-blocks-1-fields-video', labelFor: 'fields-blocks-1-fields-video', found: 'root', expected: 'fields-blocks-1-fields-video' },
    { state: 'the label’s own id when nothing has it', rootId: 'fields-video', labelFor: 'promoVideo', found: null, expected: 'promoVideo' },
    { state: 'its own id when another copy of the field has the label’s', rootId: 'fields-blocks-2-fields-video', labelFor: 'promoVideo', found: 'elsewhere', expected: 'fields-blocks-2-fields-video', relabelled: true },
    { state: 'an id from its posted name when it has none and another copy has the label’s', rootId: '', labelFor: 'video', found: 'elsewhere', expected: 'fields-blocks-2-fields-video', relabelled: true },
    { state: 'its own id when the closest label is for something else in that field', rootId: 'fields-rows-1-video', labelFor: 'fields-rows', found: 'field', expected: 'fields-rows-1-video' },
    { state: 'the settings’ id without a label', rootId: '', labelFor: null, found: null, expected: 'video' },
])('gives the URL input $state', ({ rootId, labelFor, found, expected, relabelled = false }) => {
    const { input } = fixture();
    vi.stubGlobal('customElements', { whenDefined: () => new Promise(() => {}) });
    vi.stubGlobal('requestAnimationFrame', vi.fn());
    Craft.formatInputId = vi.fn(() => 'fields-blocks-2-fields-video');
    const label = labelFor && { getAttribute: () => labelFor, setAttribute: vi.fn(), textContent: ' Featured  Video ' };
    const inField = {};
    input.root = {
        id: rootId,
        removeAttribute(name: string) { if (name === 'id') this.id = ''; },
        closest: () => ({ querySelector: () => label, contains: (element: unknown) => [input.root, inField].includes(element) }),
    };
    vi.stubGlobal('document', { getElementById: () => ({ root: input.root, field: inField, elsewhere: {} })[found ?? ''] ?? null });
    input.settings.inputId = 'video';
    input.valueInput.name = 'fields[blocks][2][fields][video]';
    input.urlInput = { id: '', setAttribute: vi.fn(), querySelector: () => null };
    input.associateCraftFieldLabel();

    expect(input.urlInput.id).toBe(expected);
    // One element per id, or the label focuses nothing.
    expect(input.root.id).toBe('');
    if (label) {
        expect(label.setAttribute.mock.calls).toEqual(relabelled ? [['for', expected]] : []);
        expect(input.urlInput.setAttribute).toHaveBeenCalledWith('aria-label', 'Featured Video');
    }
});

it.each([true, false])('offers explorer previews only when the field shows previews (%s)', (showPreview) => {
    const { input } = fixture();
    input.enablePreview = showPreview;
    input.openExplorer();
    expect(typeof explorer.options.onPlay).toBe(showPreview ? 'function' : 'undefined');
});

it('tells the explorer when a preview it opened closes', () => {
    const { input } = fixture();
    input.enablePreview = true;
    input.openExplorer();
    const onClosed = vi.fn();
    explorer.options.onPlay({ id: 'one' }, onClosed);
    expect(input.previewOpen).toBe(true);
    preview.options.onClosed();
    expect(input.previewOpen).toBe(false);
    expect(onClosed).toHaveBeenCalledOnce();
});

it.each([
    { state: 'the preview is hidden', sourceCount: 1, showPreview: false, errors: {} },
    { state: 'sources are unavailable', sourceCount: 0, showPreview: true, errors: { url: ['Unable to find the video.'] } },
    { state: 'the preview has an error', sourceCount: 1, showPreview: true, errors: { url: ['Unavailable'] } },
])('allows clearing browse-only selections when $state', ({ sourceCount, showPreview, errors }) => {
    const { input } = fixture();
    vi.stubGlobal('document', { createElement: () => ({ setAttribute: vi.fn(), appendChild: vi.fn() }) });
    input.settings.sourceCount = sourceCount;
    input.allowUrlInput = false;
    input.enablePreview = showPreview;
    input.currentVideo = { url: input.videoUrl, errors };
    input.previewHost = { replaceChildren: vi.fn(), appendChild: vi.fn() };
    input.syncBusyState = vi.fn();
    const remove = { addEventListener: vi.fn() };
    input.iconButton = vi.fn(() => remove);
    // Render the actual field branches, replacing only DOM/control primitives.
    delete input.syncPreview;
    input.syncPreview();

    expect(input.previewHost.appendChild).toHaveBeenCalledWith(remove);
    const [, onClick] = remove.addEventListener.mock.calls[0];
    onClick({ preventDefault: vi.fn() });
    expect(input.valueInput.value).toBe('');
    expect(input.currentVideo).toBeNull();
    expect(input.valueInput.dispatchEvent).toHaveBeenCalled();
});

// A document whose focus falls back to the body when the focused control is removed, as in a browser.
function focusDocument(focused: unknown) {
    const doc = { body: { tagName: 'BODY' }, activeElement: focused as unknown };
    vi.stubGlobal('document', doc);
    return doc;
}

it('returns focus to Refresh on the rebuilt card after a keyboard refresh', async () => {
    const { input, requests } = fixture();
    const oldRefresh = { focus: vi.fn() };
    const newRefresh = { focus: vi.fn(), isConnected: true };
    const doc = focusDocument(oldRefresh);
    input.syncPreview.mockImplementation(() => {
        doc.activeElement = doc.body;
        input.refreshButton = input.loadingVideo ? null : newRefresh;
    });
    input.fetchVideo(true, true);
    requests[0].resolve({ data: { url: input.videoUrl, title: 'Refreshed' } });
    await settle();
    // Without scrolling, as the editor may have scrolled on during the lookup.
    expect(newRefresh.focus).toHaveBeenCalledExactlyOnceWith({ preventScroll: true });
});

it('moves focus to the URL box when a refresh brings no card back', async () => {
    const { input, requests } = fixture();
    const doc = focusDocument({});
    Object.assign(input, { allowUrlInput: true, readOnly: false, refreshButton: null });
    input.urlInput = { value: input.videoUrl, focus: vi.fn(), isConnected: true };
    input.syncPreview.mockImplementation(() => { doc.activeElement = doc.body; });
    input.fetchVideo(true, true);
    requests[0].resolve({ data: { error: 'Unavailable' } });
    await settle();
    expect(input.urlInput.focus).toHaveBeenCalledExactlyOnceWith({ preventScroll: true });
});

it('leaves focus alone after a refresh when the editor has moved on', async () => {
    const { input, requests } = fixture();
    const newRefresh = { focus: vi.fn(), isConnected: true };
    focusDocument({ tagName: 'INPUT' });
    input.syncPreview.mockImplementation(() => { input.refreshButton = newRefresh; });
    input.fetchVideo(true, true);
    requests[0].resolve({ data: { url: input.videoUrl, title: 'Refreshed' } });
    await settle();
    expect(newRefresh.focus).not.toHaveBeenCalled();
});

it.each([
    { allowUrlInput: true, target: 'urlInput' },
    { allowUrlInput: false, target: 'browseButton' },
])('keeps focus in the field after removing the video with the keyboard (URL input: $allowUrlInput)', async ({ allowUrlInput, target }) => {
    const { input } = fixture();
    const remove = { addEventListener: vi.fn() };
    const doc = focusDocument(remove);
    Object.assign(input, { allowUrlInput, readOnly: false, iconButton: () => remove });
    input.urlInput = { value: input.videoUrl, focus: vi.fn(), isConnected: true };
    input.browseButton = { focus: vi.fn(), isConnected: true };
    input.syncPreview.mockImplementation(() => { doc.activeElement = doc.body; });
    input.createRemoveButton();
    const [, onClick] = remove.addEventListener.mock.calls[0];
    onClick({ preventDefault: vi.fn() });
    await settle();
    expect(input.valueInput.value).toBe('');
    // Removing is immediate, so this one may scroll the control into view.
    expect(input[target].focus).toHaveBeenCalledExactlyOnceWith({});
});

it('sends no lookup request when the user cannot explore videos', () => {
    const { input } = fixture();
    input.allowLookup = false;
    input.setPostedUrl('https://vimeo.com/2');
    input.commitVideoFetch();
    input.fetchVideo(true);
    expect(Craft.sendActionRequest).not.toHaveBeenCalled();
    expect(input.valueInput.value).toBe('https://vimeo.com/2');
    expect(input.videoError).toBeNull();
});

// Just enough of an element for the field to build its controls outside a browser.
function element(): any {
    const el: any = {
        className: '', textContent: '', children: [], attributes: {}, listeners: {},
        classList: { add: vi.fn() },
        setAttribute: (name: string, value: string) => { el.attributes[name] = value; },
        toggleAttribute: (name: string, force: boolean) => { if (force) el.attributes[name] = ''; },
        appendChild: (child: unknown) => el.children.push(child),
        append: (...children: unknown[]) => el.children.push(...children),
        replaceChildren: () => { el.children = []; },
        addEventListener: (type: string, listener: unknown) => { el.listeners[type] = listener; },
    };
    return el;
}

function mountField(disabled: boolean, settings: Record<string, unknown> = {}) {
    vi.stubGlobal('Craft', { t: (_category: string, message: string) => message });
    vi.stubGlobal('document', { createElement: element, createTextNode: (text: string) => ({ textContent: text }) });
    const url = 'https://vimeo.com/1';
    const valueInput = { value: url, disabled, dispatchEvent: vi.fn() };
    const root = Object.assign(element(), {
        getAttribute: () => JSON.stringify({ sourceCount: 1, showExplorer: true, showPreview: true, value: { url, title: 'Selected' }, ...settings }),
        querySelector: () => valueInput,
        closest: () => null,
    });
    root.children = [valueInput];
    vi.stubGlobal('customElements', { whenDefined: () => new Promise(() => {}) });
    new VideoPickerInput(root).init();

    const all: any[] = [];
    const walk = (node: any) => { all.push(node); (node.children ?? []).forEach(walk); };
    walk(root);
    const urlInput = all.find((node) => 'placeholder' in (node.attributes ?? {}));
    const labels = all.map((node) => node.attributes?.['aria-label']).filter(Boolean);
    return { all, urlInput, labels };
}

it('offers no editing controls when Craft renders the field read-only', () => {
    const { all, urlInput, labels } = mountField(true);
    expect(all.some((node) => node.className === 'vp-browse')).toBe(false);
    expect(urlInput.attributes).toHaveProperty('disabled');
    expect(urlInput.listeners).toEqual({});
    expect(labels).toContain('Open video');
    expect(labels).not.toContain('Refresh');
    expect(labels).not.toContain('Remove');
});

it('keeps the editing controls on an editable field', () => {
    const { all, urlInput, labels } = mountField(false);
    expect(all.some((node) => node.className === 'vp-browse')).toBe(true);
    expect(urlInput.attributes).not.toHaveProperty('disabled');
    expect(Object.keys(urlInput.listeners)).toContain('input');
    expect(labels).toEqual(expect.arrayContaining(['Open video', 'Refresh', 'Remove']));
});

it.each([
    { state: 'everything', value: { authorName: 'Jo', authorUrl: 'https://vimeo.com/jo', plays: 5, date: '2020-01-01' }, details: /^Jo • .*plays • .*ago$/, href: 'https://vimeo.com/jo' },
    { state: 'no author URL', value: { authorName: 'Library 1234', authorUrl: null, plays: 5, date: '2020-01-01' }, details: /^Library 1234 • .*plays • .*ago$/ },
    { state: 'no author', value: { authorName: null, authorUrl: null, plays: 5, date: '2020-01-01' }, details: /^[^•]*plays • .*ago$/ },
    { state: 'an author URL without a name', value: { authorName: '', authorUrl: 'https://vimeo.com/jo', plays: 5, date: null }, details: /^[^•]*plays$/ },
    { state: 'no plays or date', value: { authorName: 'Jo', authorUrl: null, plays: null, date: null }, details: /^Jo$/ },
    { state: 'only a date', value: { date: '2020-01-01' }, details: /^[^•]*ago$/ },
    { state: 'no details', value: {}, details: /^$/ },
])('shows only the details the provider gives ($state)', ({ value, details, href }) => {
    const { all, labels } = mountField(false, { value: { url: 'https://vimeo.com/1', title: 'Selected', ...value } });
    const row = all.find((node) => node.className === 'vp-single-video-meta-details');
    expect(row.children.map((node: any) => node.textContent).join('')).toMatch(details);
    expect(row.children.map((node: any) => node.href).filter(Boolean)).toEqual(href ? [href] : []);
    // Only a link opens a new tab.
    expect(labels.filter((label) => label.includes('new tab'))).toHaveLength(href ? 2 : 1);
});

it('previews a public video when the field has no usable source', () => {
    const { all, labels } = mountField(false, { sourceCount: 0, sourceWarning: 'Connect a source' });
    expect(all.some((node) => node.className === 'vp-source-warning')).toBe(false);
    expect(labels).toEqual(expect.arrayContaining(['Open video', 'Refresh', 'Remove']));
});

it('explains a failed lookup and the missing source together', () => {
    const value = { url: 'https://vimeo.com/1', errors: { url: ['Unable to find the video.'] } };
    const { all, labels } = mountField(false, { sourceCount: 0, sourceWarning: 'Connect a source', value });
    const warning = all.find((node) => node.className === 'vp-source-warning');
    expect(all.some((node) => node.textContent === 'Unable to find the video.')).toBe(true);
    expect(warning?.innerHTML).toContain('Connect a source');
    expect(labels).not.toContain('Open video');
});

it('keeps the source warning until a video is entered', () => {
    const { all } = mountField(false, { sourceCount: 0, sourceWarning: 'Connect a source', value: null });
    expect(all.some((node) => node.className === 'vp-source-warning')).toBe(true);
});

it('looks the URL up on Enter before Plugin Kit’s input handles the key', () => {
    const { input } = fixture();
    const listeners: Record<string, { listener: (event: unknown) => void; options: unknown }> = {};
    input.allowUrlInput = true;
    input.urlInput = { value: '', addEventListener: (type: string, listener: (event: unknown) => void, options: unknown) => {
        listeners[type] = { listener, options };
    } };
    input.bindEvents();
    const url = 'https://videos.example.com/watch/custom-123';
    input.setPostedUrl(url);
    // pk-input stops Enter at its shadow input as an implicit form submit, so a bubbling listener never runs.
    expect(listeners.keydown.options).toEqual({ capture: true });
    const event = { key: 'Enter', preventDefault: vi.fn() };
    // Enter that confirms an IME suggestion, as Chrome and Firefox send it, then Safari.
    listeners.keydown.listener({ ...event, isComposing: true });
    listeners.keydown.listener({ ...event, isComposing: false, keyCode: 229 });
    expect(event.preventDefault).not.toHaveBeenCalled();
    expect(Craft.sendActionRequest).not.toHaveBeenCalled();
    listeners.keydown.listener(event);
    expect(event.preventDefault).toHaveBeenCalled();
    expect(Craft.sendActionRequest).toHaveBeenCalledWith('POST', 'video-picker/videos/get-video', {
        data: { url, fieldId: undefined },
    });
});
