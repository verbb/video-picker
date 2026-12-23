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
    vi.stubGlobal('document', { activeElement: null });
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

// Load More as the editor leaves it: pressed with the keyboard, then replaced by the spinner, so focus is on the body.
// `rowTop` is where the Load More row sits in a panel 400px tall.
function pressLoadMore(videos: string[], selected: string | null = null, rowTop = 375) {
    const { dialog, requests } = fixture();
    class FakeElement {
        isConnected = true;
        tabIndex = -1;
        scrollIntoView = vi.fn();
        constructor(public name: string, private area: string) {}
        closest(selector: string) { return selector === this.area ? this : null; }
        getBoundingClientRect() { return { top: rowTop, bottom: rowTop + 50 }; }
        focus() { page.activeElement = this; }
    }
    const body = new FakeElement('body', '');
    const page: { body: FakeElement; activeElement: FakeElement } = { body, activeElement: new FakeElement('old Load More', '.vp-videos-more') };
    let cards: FakeElement[] = [];
    let button: FakeElement | null = null;
    vi.stubGlobal('HTMLElement', FakeElement);
    vi.stubGlobal('CSS', { escape: (value: string) => value });
    vi.stubGlobal('document', page);
    delete dialog.captureFocusedVideoId;
    delete dialog.restoreVideoCardFocus;
    Object.assign(dialog, {
        videos: videos.map((id) => ({ id })),
        currentVideo: selected ? { id: selected } : null,
        renderMoreState: () => { page.activeElement = body; },
        render: () => {
            cards = dialog.videos.map(({ id }: { id: string }) => new FakeElement(id, '.vp-video-card'));
            button = dialog.nextPage ? new FakeElement('Load More', '.vp-videos-more') : null;
        },
        mainEl: { scrollTop: 0, getBoundingClientRect: () => ({ top: 0, bottom: 400 }) },
        bodyEl: {
            querySelectorAll: () => cards,
            querySelector: (selector: string) => (selector === '.vp-videos-more pk-button' ? button
                : selector === '.vp-videos-more' ? body
                : cards.find((card) => selector === `.vp-video-card[data-video-id="${card.name}"]`) ?? null),
        },
    });
    dialog.fetchMoreVideos();
    return {
        page, FakeElement,
        load: (added: string[], nextPage: string | null) => settle(requests[0], { videos: added.map((id) => ({ id })), nextPage }),
        tabStops: () => cards.flatMap((card, index) => (card.tabIndex === 0 ? [index] : [])),
        focusedIndex: () => cards.indexOf(page.activeElement),
    };
}

it.each([
    { state: 'nothing is selected', loaded: ['one'], selected: null, added: ['two', 'three'], nextPage: null, focused: 'two' },
    { state: 'the selected video is loaded', loaded: ['one'], selected: 'one', added: ['two'], nextPage: null, focused: 'one' },
    { state: 'the selected video has no card', loaded: ['one'], selected: 'saved', added: ['two'], nextPage: null, focused: 'two' },
    { state: 'the page added nothing and more remain', loaded: ['one'], selected: null, added: [], nextPage: 'later', focused: 'Load More' },
    { state: 'no video has loaded yet', loaded: [], selected: null, added: [], nextPage: 'later', focused: 'Load More' },
    { state: 'the last page added nothing', loaded: ['one', 'two'], selected: null, added: [], nextPage: null, focused: 'two' },
])('keeps keyboard focus after Load More when $state', async ({ loaded, selected, added, nextPage, focused }) => {
    const { page, load } = pressLoadMore(loaded, selected);
    await load(added, nextPage);
    expect(page.activeElement.name).toBe(focused);
});

it.each([
    { target: 'the new card', added: ['two'], rowTop: 375, scrolls: 1 },
    { target: 'the new card', added: ['two'], rowTop: 400, scrolls: 0 },
    { target: 'Load More', added: [], rowTop: 375, scrolls: 1 },
    { target: 'Load More', added: [], rowTop: 400, scrolls: 0 },
])('scrolls to $target only when the Load More row was in view (row at $rowTop)', async ({ added, rowTop, scrolls }) => {
    const { page, load } = pressLoadMore(['one'], null, rowTop);
    await load(added, 'later');
    expect(page.activeElement.name).toBe(added[0] ?? 'Load More');
    expect(page.activeElement.scrollIntoView).toHaveBeenCalledTimes(scrolls);
});

it('focuses the new card when a page repeats a video, and makes it the tab stop', async () => {
    const { load, focusedIndex, tabStops } = pressLoadMore(['one', 'two']);
    await load(['one', 'three'], null);
    expect(focusedIndex()).toBe(2);
    expect(tabStops()).toEqual([2]);
});

it('leaves focus alone when the editor moved to another control during Load More', async () => {
    const { page, FakeElement, load } = pressLoadMore(['one']);
    const search = new FakeElement('search', '.vp-videos-search-wrapper');
    page.activeElement = search;
    await load(['two'], null);
    expect(page.activeElement).toBe(search);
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
