import { afterEach, expect, it, vi } from 'vitest';
import { ExplorerDialog } from './ExplorerDialog.js';

function deferred() {
    let resolve!: (value: unknown) => void;
    let reject!: (reason: unknown) => void;
    const promise = new Promise((res, rej) => { resolve = res; reject = rej; });
    return { promise, resolve, reject };
}

function fixture() {
    const requests: ReturnType<typeof deferred>[] = [];
    vi.stubGlobal('Craft', { sendActionRequest: vi.fn(() => {
        const request = deferred();
        requests.push(request);
        return request.promise;
    }) });
    // Exercise request ordering without replacing the explorer's request handlers.
    const dialog = Object.assign(Object.create(ExplorerDialog.prototype), {
        options: {}, closed: false, requestVersion: 0, loadingMore: false,
        currentSource: { handle: 'first', sections: [] },
        currentCollection: { method: 'videos', options: {} },
        query: '', videos: [], sources: [], nextPage: 'next',
        render: vi.fn(), renderMoreState: vi.fn(), announceVideoCount: vi.fn(),
        captureFocusedVideoId: vi.fn(), restoreVideoCardFocus: vi.fn(),
        debouncedSearch: { cancel: vi.fn() }, debouncedFetchVideos: { cancel: vi.fn() },
    });
    return { dialog, requests };
}

async function settle(request: ReturnType<typeof deferred>, data: unknown) {
    request.resolve({ data });
    await new Promise((resolve) => setTimeout(resolve, 0));
}

afterEach(() => vi.unstubAllGlobals());

it.each([false, true])('keeps source navigation available after provider hydration fails (refresh: %s)', async (refresh) => {
    const { dialog, requests } = fixture();
    dialog.fetchSources(refresh);
    await settle(requests[0], [{ handle: 'first', sections: [] }, { handle: 'healthy', sections: [] }]);
    requests[1].reject(new Error('Provider unavailable'));
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(dialog.sourcesError).toBeNull();
    expect(dialog.loadingSources).toBe(false);
    expect(dialog.sources.map((source: { handle: string }) => source.handle)).toEqual(['first', 'healthy']);
    expect(dialog.videosError.text).toContain('Provider unavailable');
});

it('keeps the latest collection when an earlier response arrives last', async () => {
    const { dialog, requests } = fixture();
    dialog.fetchVideos();
    dialog.currentCollection = { method: 'other' };
    dialog.fetchVideos();
    await settle(requests[1], { videos: [{ id: 'latest' }], nextPage: null });
    await settle(requests[0], { videos: [{ id: 'old' }], nextPage: 'obsolete' });
    expect(dialog.videos).toEqual([{ id: 'latest' }]);
    expect(dialog.nextPage).toBeNull();
});

it('does not append a previous page after starting a search', async () => {
    const { dialog, requests } = fixture();
    dialog.fetchMoreVideos();
    dialog.query = 'current';
    dialog.searchVideos();
    await settle(requests[1], { videos: [{ id: 'search' }], nextPage: null });
    await settle(requests[0], { videos: [{ id: 'browse' }], nextPage: 'old' });
    expect(dialog.videos).toEqual([{ id: 'search' }]);
    expect(dialog.loadingMore).toBe(false);
});

it('does not restore an earlier source after its hydration completes', async () => {
    const { dialog, requests } = fixture();
    const first = dialog.currentSource;
    dialog.sources = [first, { handle: 'second', sections: [] }];
    const hydration = dialog.ensureSourceSections(first);
    dialog.currentSource = dialog.sources[1];
    dialog.fetchVideos();
    await settle(requests[0], [{ handle: 'first', sections: [{ collections: [] }] }]);
    await hydration;
    expect(dialog.currentSource.handle).toBe('second');
});

it('ignores requests that finish after the explorer closes', async () => {
    const { dialog, requests } = fixture();
    dialog.fetchVideos();
    dialog.closed = true;
    dialog.render.mockClear();
    await settle(requests[0], { videos: [{ id: 'late' }], nextPage: null });
    expect(dialog.videos).toEqual([]);
    expect(dialog.render).not.toHaveBeenCalled();
});

it('refreshes the displayed search in the selected collection', async () => {
    const { dialog, requests } = fixture();
    const collection = { name: 'My playlist', method: 'playlist', options: { id: 'chosen' } };
    dialog.currentCollection = collection;
    dialog.query = 'matching video';
    dialog.fetchSources(true);
    const sources = [{ handle: 'first', supportsSearch: true, sections: [{ collections: [
        { name: 'Uploads', method: 'uploads' }, collection,
    ] }] }];
    await settle(requests[0], sources);
    expect(Craft.sendActionRequest).toHaveBeenLastCalledWith('POST', 'video-picker/videos/get-sources', {
        data: { fieldId: undefined, hydrate: 'first', refresh: true },
    });
    await settle(requests[1], sources);
    expect(dialog.currentCollection).toEqual(collection);
    expect(Craft.sendActionRequest).toHaveBeenLastCalledWith('POST', 'video-picker/videos/get-videos', {
        data: { source: 'first', method: 'search', options: { q: 'matching video' }, fieldId: undefined },
    });
});

it('clears obsolete results and selection when refreshed sources are no longer available', async () => {
    const { dialog, requests } = fixture();
    dialog.videos = [{ id: 'old' }];
    dialog.currentVideo = dialog.videos[0];
    dialog.fetchSources(true);
    await settle(requests[0], []);
    expect(dialog.currentSource).toBeNull();
    expect(dialog.currentCollection).toBeNull();
    expect(dialog.currentVideo).toBeNull();
    expect(dialog.videos).toEqual([]);
    expect(dialog.nextPage).toBeNull();
});

it('retains a refreshed collection with PHP empty-array options', async () => {
    const { dialog, requests } = fixture();
    dialog.currentCollection = { name: 'Likes', method: 'likes', options: {} };
    dialog.fetchSources(true);
    const sources = [{ handle: 'first', sections: [{ collections: [
        { name: 'Uploads', method: 'uploads', options: [] },
        { name: 'Likes', method: 'likes', options: [] },
    ] }] }];
    await settle(requests[0], sources);
    await settle(requests[1], sources);
    expect(dialog.currentCollection.method).toBe('likes');
    expect(Craft.sendActionRequest).toHaveBeenLastCalledWith('POST', 'video-picker/videos/get-videos', {
        data: { source: 'first', method: 'likes', options: {}, fieldId: undefined },
    });
});

it('searches on Enter before Plugin Kit’s input handles the key', () => {
    const { dialog } = fixture();
    vi.stubGlobal('Craft', { t: (_category: string, message: string) => message });
    vi.stubGlobal('customElements', { whenDefined: () => new Promise(() => {}) });
    const created: any[] = [];
    vi.stubGlobal('document', { createElement: (tag: string) => {
        const el: any = {
            tag, listeners: {}, setAttribute: vi.fn(), appendChild: vi.fn(),
            addEventListener: (type: string, listener: unknown, options: unknown) => { el.listeners[type] = { listener, options }; },
        };
        created.push(el);
        return el;
    } });
    Object.assign(dialog, { currentSource: { handle: 'first', name: 'First' }, supportsSearch: () => true, renderVideoResults: vi.fn(), search: vi.fn() });
    dialog.buildMain();
    const { listener, options } = created.find((el) => el.tag === 'pk-input').listeners.keydown;
    // pk-input stops Enter at its shadow input as an implicit form submit, so a bubbling listener never runs.
    expect(options).toEqual({ capture: true });
    const event = { key: 'Enter', preventDefault: vi.fn() };
    // Enter that confirms an IME suggestion, as Chrome and Firefox send it, then Safari.
    listener({ ...event, isComposing: true });
    listener({ ...event, isComposing: false, keyCode: 229 });
    expect(event.preventDefault).not.toHaveBeenCalled();
    expect(dialog.search).not.toHaveBeenCalled();
    listener(event);
    expect(event.preventDefault).toHaveBeenCalled();
    expect(dialog.search).toHaveBeenCalled();
});
