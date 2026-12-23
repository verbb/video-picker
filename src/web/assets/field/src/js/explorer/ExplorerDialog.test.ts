import { afterEach, expect, it, vi } from 'vitest';
import { ExplorerDialog } from './ExplorerDialog.js';
import { createVideoGrid } from '../video/VideoCard.js';

vi.mock('../video/VideoCard.js', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../video/VideoCard.js')>();
    return { ...actual, createVideoGrid: vi.fn(actual.createVideoGrid) };
});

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

async function failMore(request: ReturnType<typeof deferred>) {
    request.reject({ response: { statusText: 'Internal Server Error', data: { message: 'Provider unavailable' } } });
    await new Promise((resolve) => setTimeout(resolve, 0));
}

it('keeps the loaded videos and retries the same page after Load More fails', async () => {
    const { dialog, requests } = fixture();
    Object.assign(dialog, { videos: [{ id: 'one' }], videosError: null });
    dialog.fetchMoreVideos();
    await failMore(requests[0]);
    // `videosError` replaces the whole grid.
    expect(dialog.videosError).toBeNull();
    expect(dialog.moreError).toBe('Internal Server Error: Provider unavailable');
    dialog.fetchMoreVideos();
    expect(dialog.moreError).toBeNull();
    expect(Craft.sendActionRequest).toHaveBeenLastCalledWith('POST', 'video-picker/videos/get-videos', {
        data: { source: 'first', method: 'videos', options: { nextPage: 'next' }, fieldId: undefined },
    });
    await settle(requests[1], { videos: [{ id: 'two' }], nextPage: null });
    expect(dialog.videos).toEqual([{ id: 'one' }, { id: 'two' }]);
});

it('stops loading on scroll after a page fails, until Load More is pressed', async () => {
    const { dialog, requests } = fixture();
    dialog.mainEl = { scrollHeight: 100, scrollTop: 50, clientHeight: 50 };
    dialog.maybeLoadMore();
    await failMore(requests[0]);
    // Putting the scroll position back fires another scroll event at the bottom of the grid.
    dialog.maybeLoadMore();
    expect(requests).toHaveLength(1);
    dialog.fetchMoreVideos();
    expect(requests).toHaveLength(2);
});

it('shows a failed page beside Load More, under the videos', async () => {
    const { dialog, requests } = fixture();
    Object.assign(Craft, { t: (_category: string, message: string) => message });
    const element = (tag: string) => {
        const el: any = { tag, children: [], listeners: {}, setAttribute: vi.fn(), addEventListener: (type: string, listener: unknown) => { el.listeners[type] = listener; } };
        el.append = (...nodes: unknown[]) => el.children.push(...nodes);
        el.appendChild = el.append;
        return el;
    };
    vi.stubGlobal('document', { createElement: element });
    dialog.fetchMoreVideos();
    await failMore(requests[0]);
    const main = element('div');
    dialog.renderVideoResults(main);
    // No videos are loaded here, so the grid is its empty state.
    const [grid, more] = main.children[0].children;
    expect(grid.tag).toBe('pk-state-panel');
    expect(more.children.map((node: any) => node.textContent)).toEqual(['Internal Server Error: Provider unavailable', 'Load More']);
    more.children[1].listeners.click();
    expect(requests).toHaveLength(2);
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

// Choose another source while a playlist of the first one is open, using the dialog's own source select and search box.
function chooseSource(handle = 'second') {
    const { dialog, requests } = fixture();
    const collection = (method: string, id?: string) => ({ name: method, method, options: id ? { id } : {} });
    const loaded = (name: string) => ({ handle: name, name, sections: [{ name: 'Library', collections: [collection('uploads'), collection('playlist', `${name} playlist`)] }] });
    const sources = [loaded('first'), { handle: 'second', name: 'second', sections: [] }, { handle: 'third', name: 'third', sections: [] }];
    const created: any[] = [];
    vi.stubGlobal('document', { createElement: (tag: string) => {
        const el: any = {
            tag, listeners: {}, classList: { add: vi.fn(), toggle: vi.fn() }, setAttribute: vi.fn(), removeAttribute: vi.fn(),
            append: vi.fn(), appendChild: vi.fn(),
            addEventListener: (type: string, listener: unknown) => { el.listeners[type] = listener; },
        };
        created.push(el);
        return el;
    }, createTextNode: (text: string) => ({ text }) });
    vi.stubGlobal('customElements', { whenDefined: () => new Promise(() => {}) });
    Object.assign(Craft, { t: (_category: string, message: string) => message });
    let queued = false;
    Object.assign(dialog, {
        sources, currentSource: sources[0], currentCollection: collection('playlist', 'first playlist'),
        dialog: {}, renderVideoResults: vi.fn(), renderCollections: vi.fn(),
        debouncedSearch: Object.assign(() => { queued = true; }, { cancel: () => { queued = false; } }),
    });
    dialog.buildSidebar();
    const select = created.find((el) => el.tag === 'pk-select');
    const choose = (name: string) => { select.value = name; select.listeners['pk-change'](); };
    choose(handle);
    dialog.buildMain();
    const box = created.find((el) => el.tag === 'pk-input');
    return {
        dialog, requests, choose,
        type: (query: string) => { box.value = query; box.listeners.input(); },
        /** The pause after typing that starts the search. */
        pause: () => { if (queued) { queued = false; dialog.search(); } },
        arrive: (request: ReturnType<typeof deferred>, name = handle) => settle(request, [loaded(name)]),
        fail: async (request: ReturnType<typeof deferred>) => { request.reject(new Error('Provider unavailable')); await new Promise((resolve) => setTimeout(resolve, 0)); },
        /** What each request asked for: a source's collections, or videos. */
        sent: () => vi.mocked(Craft.sendActionRequest).mock.calls.map(([, , { data }]: any) => (data.hydrate ? `${data.hydrate} collections` : [data.source, data.method, ...Object.values(data.options)].join(' '))),
    };
}

it('opens a chosen source at its first collection', async () => {
    const { dialog, requests, arrive, sent } = chooseSource();
    await arrive(requests[0]);
    expect(dialog.currentSource.sections).toHaveLength(1);
    expect(sent()).toEqual(['second collections', 'second uploads']);
});

it.each(['before the search starts', 'while the search runs', 'after the search finishes'])('keeps a chosen source’s collections when they arrive %s', async (when) => {
    const { dialog, requests, type, pause, arrive, sent } = chooseSource();
    type('cats');
    if (when === 'before the search starts') await arrive(requests[0]);
    pause();
    if (when === 'while the search runs') await arrive(requests[0]);
    await settle(requests[1], { videos: [{ id: 'cat' }], nextPage: null });
    if (when === 'after the search finishes') await arrive(requests[0]);
    expect(dialog.currentSource.sections).toHaveLength(1);
    expect(dialog.query).toBe('cats');
    expect(dialog.videos).toEqual([{ id: 'cat' }]);
    expect(dialog.loadingVideos).toBe(false);
    // Both sources have playlists, so the first one's would be a valid request here.
    type('');
    pause();
    expect(sent()).toEqual(['second collections', 'second search cats', 'second uploads']);
});

it('waits for the collections when the search is cleared before they arrive', async () => {
    const { dialog, requests, type, pause, arrive, sent } = chooseSource();
    type('cats');
    pause();
    type('');
    pause();
    expect(dialog.loadingVideos).toBe(true);
    expect(sent()).toEqual(['second collections', 'second search cats']);
    await settle(requests[1], { videos: [{ id: 'cat' }], nextPage: null });
    expect(dialog.videos).toEqual([]);
    await arrive(requests[0]);
    expect(sent()).toEqual(['second collections', 'second search cats', 'second uploads']);
});

it.each([true, false])('asks for a source’s collections again when a search is cleared after they failed (typed first: %s)', async (typedFirst) => {
    const { dialog, requests, type, pause, arrive, fail, sent } = chooseSource();
    if (typedFirst) type('cats');
    await fail(requests[0]);
    // A search still works, so the error doesn't replace it.
    expect(Boolean(dialog.videosError)).toBe(!typedFirst);
    type('cats');
    pause();
    await settle(requests[1], { videos: [{ id: 'cat' }], nextPage: null });
    expect(dialog.videosError).toBeNull();
    type('');
    pause();
    await fail(requests[2]);
    expect(dialog.videosError.text).toContain('Provider unavailable');
    type('');
    pause();
    await arrive(requests[3]);
    expect(sent()).toEqual(['second collections', 'second search cats', 'second collections', 'second collections', 'second uploads']);
});

it.each([true, false])('drops the collections of a source the editor has left (they fail: %s)', async (fails) => {
    const { dialog, requests, choose, type, pause, arrive, fail, sent } = chooseSource();
    choose('third');
    type('cats');
    await (fails ? fail(requests[0]) : arrive(requests[0]));
    expect(dialog.currentSource.handle).toBe('third');
    expect(dialog.currentCollection).toBeNull();
    await arrive(requests[1], 'third');
    type('');
    pause();
    expect(sent()).toEqual(['second collections', 'third collections', 'third uploads']);
});

it('uses only the latest answer when a source is left and chosen again', async () => {
    const { dialog, requests, choose, arrive, sent } = chooseSource();
    choose('first');
    await new Promise((resolve) => setTimeout(resolve, 0));
    choose('second');
    await arrive(requests[0]);
    expect(dialog.currentCollection).toBeNull();
    await arrive(requests[2]);
    expect(sent()).toEqual(['second collections', 'first uploads', 'second collections', 'second uploads']);
});

it('drops a source’s collections when the explorer closes', async () => {
    const { dialog, requests, arrive, sent } = chooseSource();
    dialog.close();
    await arrive(requests[0]);
    expect(dialog.currentSource.sections).toEqual([]);
    expect(sent()).toEqual(['second collections']);
});

it('forgets the collection of a source that a refresh no longer lists', async () => {
    const { dialog, requests } = fixture();
    dialog.fetchSources(true);
    await settle(requests[0], [{ handle: 'second', sections: [] }]);
    requests[1].reject(new Error('Provider unavailable'));
    await new Promise((resolve) => setTimeout(resolve, 0));
    dialog.searchVideos();
    expect(Craft.sendActionRequest).toHaveBeenLastCalledWith('POST', 'video-picker/videos/get-sources', {
        data: { fieldId: undefined, hydrate: 'second' },
    });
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

// Just enough of a page for the sidebar: as in a browser, focus falls back to the body when the focused node is removed.
function sidebarPage() {
    let focused: any = null;
    const element = (tag: string): any => {
        const el: any = {
            tag, className: '', children: [], parent: null, attributes: {}, listeners: {},
            get isConnected() { return el === body || Boolean(el.parent?.isConnected); },
            classList: { add: vi.fn(), toggle: vi.fn(), contains: (name: string) => el.className === name },
            setAttribute: (name: string, value: string) => { el.attributes[name] = value; },
            removeAttribute: (name: string) => { delete el.attributes[name]; },
            addEventListener: (type: string, listener: unknown) => { el.listeners[type] = listener; },
            append: (...nodes: any[]) => nodes.forEach((node) => { node.parent = el; el.children.push(node); }),
            appendChild: (node: any) => el.append(node),
            replaceChildren: () => { el.children.forEach((node: any) => { node.parent = null; }); el.children = []; },
            replaceWith: (node: any) => {
                el.parent.children[el.parent.children.indexOf(el)] = node;
                node.parent = el.parent;
                el.parent = null;
            },
            focus: () => { focused = el; },
            all: (match: (node: any) => boolean): any[] => el.children.flatMap((node: any) => [
                ...(match(node) ? [node] : []), ...(node.all?.(match) ?? []),
            ]),
            querySelector: (selector: string) => el.all((node: any) => node.tag === selector || `.${node.className}` === selector)[0] ?? null,
        };
        return el;
    };
    const body = element('body');
    vi.stubGlobal('document', {
        createElement: element,
        createTextNode: (text: string) => ({ text }),
        get activeElement() { return focused?.isConnected ? focused : body; },
    });
    return body;
}

function openSidebar() {
    const { dialog, requests } = fixture();
    Object.assign(Craft, { t: (_category: string, message: string) => message });
    const collection = (method: string) => ({ name: method, method, options: { id: method } });
    const sources = [
        { handle: 'first', name: 'First', supportsSearch: false, sections: [{ name: 'Library', collections: [collection('uploads'), collection('likes')] }] },
        { handle: 'second', name: 'Second', supportsSearch: false, sections: [] },
    ];
    const bodyEl = sidebarPage();
    delete dialog.render;
    Object.assign(dialog, {
        bodyEl, sources, currentSource: sources[0], currentCollection: sources[0].sections[0].collections[0],
        footerSelect: { toggleAttribute: vi.fn() }, renderVideoResults: vi.fn(),
        debouncedFetchVideos: Object.assign(() => dialog.fetchVideos(), { cancel: vi.fn() }),
    });
    dialog.render();
    return { bodyEl, requests, collection, links: () => bodyEl.all((node: any) => node.tag === 'a') };
}

it('keeps focus on the chosen collection while its videos load', async () => {
    const { links, requests } = openSidebar();
    const likes = links()[1];
    likes.focus();
    likes.listeners.click({ preventDefault: vi.fn() });
    expect(document.activeElement === likes).toBe(true);
    await settle(requests[0], { videos: [], nextPage: null });
    expect(document.activeElement === likes).toBe(true);
    expect(links().map((link: any) => link.attributes['aria-current'])).toEqual([undefined, 'true']);
});

it('keeps focus on the source select while the chosen source loads', async () => {
    const { bodyEl, links, requests, collection } = openSidebar();
    const select = bodyEl.querySelector('pk-select');
    select.focus();
    select.value = 'second';
    select.listeners['pk-change']();
    expect(document.activeElement === select).toBe(true);
    expect(links()).toEqual([]);
    await settle(requests[0], [{ handle: 'second', name: 'Second', supportsSearch: false, sections: [{ name: 'Library', collections: [collection('folder')] }] }]);
    await settle(requests[1], { videos: [], nextPage: null });
    expect(document.activeElement === select).toBe(true);
    // The rest of the explorer still follows the source.
    expect(links().map((link: any) => [link.children[0].text, link.attributes['aria-current']])).toEqual([['folder', 'true']]);
    expect(bodyEl.all((node: any) => node.className === 'vp-explorer-main')).toHaveLength(1);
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

/** Render the videos and return what the grid was given to call for Play. */
function renderedPlay(dialog: any) {
    const body = { name: 'body' };
    const element = () => ({ setAttribute: vi.fn(), append: vi.fn(), appendChild: vi.fn(), addEventListener: vi.fn() });
    vi.stubGlobal('document', { body, activeElement: body, createElement: element });
    Object.assign(Craft, { t: (_category: string, message: string) => message });
    dialog.renderVideoResults({ children: [], appendChild: vi.fn() });
    return vi.mocked(createVideoGrid).mock.lastCall![2].onPlay;
}

it.each([
    { state: 'more videos loaded', card: true, search: true, focused: 'card' },
    { state: 'a search replaced the card', card: false, search: true, focused: 'search' },
    { state: 'an error replaced the videos and there is no search box', card: false, search: false, focused: 'refresh' },
    { state: 'nothing changed and the preview gave focus back', card: true, search: true, returned: true, focused: 'opener' },
])('keeps focus in the explorer after a preview closes when $state', async ({ card, search, returned, focused }) => {
    const { dialog } = fixture();
    const control = (name: string): any => {
        const el = { name, focus: () => { (document as any).activeElement = el; }, scrollIntoView: vi.fn() };
        return el;
    };
    vi.stubGlobal('window', { setTimeout });
    vi.stubGlobal('CSS', { escape: (value: string) => value });
    let closePreview: (() => void) | undefined;
    delete dialog.restoreVideoCardFocus;
    dialog.options.onPlay = (_video: unknown, onClosed?: () => void) => { closePreview = onClosed; };
    renderedPlay(dialog)!({ id: 'one' } as any);
    // The videos were rebuilt while the preview was open, so these aren't the controls it opened from.
    dialog.footerRefresh = control('refresh');
    dialog.bodyEl = { querySelectorAll: () => [], querySelector: (selector: string) => {
        if (selector.includes('data-video-id="one"')) return card ? control('card') : null;
        if (selector.includes('pk-input')) return search ? control('search') : null;
        return null;
    } };
    // The preview still has focus when it reports that it closed. It goes back to the opener, or to the body as the
    // preview is removed, in a timeout set just before that.
    control('preview').focus();
    setTimeout(() => {
        if (returned) control('opener').focus();
        else (document as any).activeElement = document.body;
    }, 0);
    closePreview?.();
    await new Promise((resolve) => setTimeout(resolve, 5));
    const active = document.activeElement as any;
    expect(active.name).toBe(focused);
    // Only a new card can be out of view.
    expect(active.scrollIntoView?.mock.calls).toEqual(focused === 'card' ? [[{ block: 'nearest' }]] : []);
});

it('offers no Play in the grid when the field has previews off', () => {
    const { dialog } = fixture();
    expect(renderedPlay(dialog)).toBeUndefined();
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
