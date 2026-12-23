import { afterEach, expect, it, vi } from 'vitest';
import { createVideoCard, createVideoGrid } from './VideoCard.js';

// The tests run without a DOM, so a small element stand-in records what the empty state builds.
class FakeElement {
    attributes: Record<string, string> = {};
    children: (FakeElement | string)[] = [];
    listeners: Record<string, (event?: unknown) => void> = {};
    className = '';
    textContent = '';
    dataset: Record<string, string> = {};
    classList = {
        add: (name: string) => { this.className += ' ' + name; },
        contains: (name: string) => this.className.split(' ').includes(name),
        toggle: vi.fn(),
    };
    focus = vi.fn();

    constructor(readonly tagName: string) {}

    setAttribute(name: string, value: string) { this.attributes[name] = value; }
    getAttribute(name: string) { return this.attributes[name] ?? null; }
    querySelector(selector: string) { return this.find(selector.slice(1)) ?? null; }
    // The grid only looks for its own cards.
    querySelectorAll() { return this.children; }
    append(...nodes: (FakeElement | string)[]) { this.children.push(...nodes); }
    appendChild(node: FakeElement) { this.children.push(node); }
    addEventListener(type: string, listener: (event?: unknown) => void) { this.listeners[type] = listener; }
    find(className: string): FakeElement | undefined {
        for (const child of this.children) {
            if (typeof child === 'string') continue;
            if (child.className.split(' ').includes(className)) return child;
            const found = child.find(className);
            if (found) return found;
        }
        return undefined;
    }
}

function setup() {
    vi.stubGlobal('Craft', {
        t: (_category: string, message: string, params: Record<string, string> = {}) =>
            message.replace(/\{(\w+)\}/g, (_match, key: string) => params[key] ?? ''),
    });
    vi.stubGlobal('document', { createElement: (tag: string) => new FakeElement(tag) });
}

const handlers = { onSelect: vi.fn(), onUse: vi.fn(), onPlay: vi.fn() };

afterEach(() => vi.unstubAllGlobals());

it('tells an empty collection apart from a search with no results', () => {
    setup();
    const browse = createVideoGrid([], null, handlers, { sourceName: 'YouTube', collectionName: 'Uploads' }) as unknown as FakeElement;

    expect(browse.tagName).toBe('pk-state-panel');
    expect(browse.attributes.heading).toBe('No videos here yet');
    expect(browse.children).toEqual(['Uploads on YouTube has no videos this field can use.']);

    const onClearSearch = vi.fn();
    const search = createVideoGrid([], null, handlers, { sourceName: 'YouTube', collectionName: 'Uploads', query: ' cats ', onClearSearch }) as unknown as FakeElement;

    expect(search.attributes.heading).toBe('No matching videos');
    expect(search.children[0]).toBe('Nothing on YouTube matches “cats”. Try other words, or clear the search to browse.');

    const clear = search.children[1] as FakeElement;
    expect(clear.tagName).toBe('pk-button');
    expect(clear.attributes.slot).toBe('actions');
    clear.listeners.click();
    expect(onClearSearch).toHaveBeenCalledOnce();
});

it('names only the source when there is no collection', () => {
    setup();
    const panel = createVideoGrid([], null, handlers, { sourceName: 'Vimeo' }) as unknown as FakeElement;

    expect(panel.children).toEqual(['Vimeo has no videos this field can use.']);
});

it.each([
    { duration: '04:13', badge: '04:13' },
    { duration: '∞', badge: '∞' },
    { duration: '', badge: undefined },
    { duration: null, badge: undefined },
    { duration: undefined, badge: undefined },
])('shows a duration badge only when the video has a duration ($duration)', ({ duration, badge }) => {
    setup();
    const card = createVideoCard({ id: 'abc', title: 'Video', duration }, false, handlers) as unknown as FakeElement;

    expect(card.find('vp-video-thumb-duration')?.textContent).toBe(badge);
    expect(card.find('vp-video-thumb-duration')?.attributes['aria-label']).toBe(badge && `Duration ${badge}`);
});

it.each([true, false])('offers the play control and P shortcut only with a play handler (%s)', (canPlay) => {
    setup();
    const onPlay = vi.fn();
    const video = { id: 'abc', title: 'Video' };
    const card = createVideoCard(video, false, { onSelect: vi.fn(), onUse: vi.fn(), onPlay: canPlay ? onPlay : undefined }) as unknown as FakeElement;
    const preventDefault = vi.fn();
    card.listeners.keydown({ key: 'p', preventDefault });

    expect(Boolean(card.find('vp-video-thumb-play'))).toBe(canPlay);
    expect(preventDefault).toHaveBeenCalledTimes(canPlay ? 1 : 0);
    expect(onPlay).toHaveBeenCalledTimes(canPlay ? 1 : 0);
});

// Four cards in two columns, with the second one focused.
it.each([
    { direction: 'ltr', key: 'ArrowRight', selected: 'three' },
    { direction: 'ltr', key: 'ArrowLeft', selected: 'one' },
    { direction: 'rtl', key: 'ArrowRight', selected: 'one' },
    { direction: 'rtl', key: 'ArrowLeft', selected: 'three' },
    { direction: 'rtl', key: 'ArrowDown', selected: 'four' },
    { direction: 'rtl', key: 'Home', selected: 'one' },
    { direction: 'rtl', key: 'End', selected: 'four' },
])('moves to the card in the arrow’s direction ($direction, $key)', ({ direction, key, selected }) => {
    setup();
    vi.stubGlobal('HTMLElement', FakeElement);
    vi.stubGlobal('getComputedStyle', () => ({ direction, gridTemplateColumns: '200px 200px' }));
    const onSelect = vi.fn();
    const videos = ['one', 'two', 'three', 'four'].map((id) => ({ id, title: id }));
    const grid = createVideoGrid(videos, null, { ...handlers, onSelect }) as unknown as FakeElement;
    const target = grid.children[1];
    grid.listeners.keydown({ key, target, preventDefault: vi.fn() });

    expect(onSelect).toHaveBeenCalledExactlyOnceWith(videos.find(({ id }) => id === selected));
});

it('does not sound final while the provider has more pages', () => {
    setup();
    const browse = createVideoGrid([], null, handlers, { sourceName: 'YouTube', collectionName: 'Uploads', hasMore: true }) as unknown as FakeElement;

    expect(browse.attributes.heading).toBe('No videos here yet');
    expect(browse.children).toEqual(['None of the videos loaded so far can be used in this field. Load more to keep looking.']);

    const search = createVideoGrid([], null, handlers, { sourceName: 'Dailymotion', query: 'Launch', hasMore: true, onClearSearch: vi.fn() }) as unknown as FakeElement;

    expect(search.attributes.heading).toBe('No matching videos');
    expect(search.children[0]).toBe('None of the videos loaded so far match “Launch”. Load more to keep looking.');
    expect((search.children[1] as FakeElement).tagName).toBe('pk-button');
});
