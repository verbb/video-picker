import { createInlineIcon } from '../utils/collectionIcons.js';

export type VideoData = {
    id?: string | number | null;
    url?: string | null;
    title?: string | null;
    thumbnail?: string | null;
    duration?: string | null;
    authorName?: string | null;
    authorUrl?: string | null;
    plays?: number | null;
    date?: string | null;
    description?: string | null;
    embedHtml?: string | null;
    private?: boolean | null;
    sourceHandle?: string | null;
    providerName?: string | null;
    providerHandle?: string | null;
    providerColor?: string | null;
    /** Trusted brand SVG markup from the source provider. */
    providerIcon?: string | null;
    cacheStatus?: string | null;
    cacheError?: string | null;
    errors?: Record<string, string[]> | null;
    [key: string]: unknown;
};

export type VideoCardHandlers = {
    onSelect: (video: VideoData) => void;
    onUse: (video: VideoData) => void;
    /** Left out when the field has Show Preview off, which hides the play control and the `P` shortcut. */
    onPlay?: (video: VideoData) => void;
};

export const createVideoThumb = (
    video: VideoData,
    options: {
        selected?: boolean;
        onPlay?: () => void;
        /** Field preview: play is in the tab order. Explorer cards keep roving focus on the option (`P` plays). */
        playInTabOrder?: boolean;
        /** Field preview: brand icon bottom-left on the thumb (opposite duration). */
        showProviderIcon?: boolean;
    } = {},
): HTMLElement => {
    const thumb = document.createElement('div');
    thumb.className = 'vp-video-thumb';

    if (options.selected) {
        thumb.classList.add('is-selected');
    }

    const imageContainer = document.createElement('div');
    imageContainer.className = 'vp-video-thumb-image-container';

    const title = (video.title ?? '').trim();
    const alt = title || Craft.t('video-picker', 'Video thumbnail');

    // Real <img> (not CSS background) so empty/truncated titles still have a text alternative.
    if (video.thumbnail) {
        const image = document.createElement('img');
        image.className = 'vp-video-thumb-image';
        image.src = video.thumbnail;
        image.alt = alt;
        image.loading = 'lazy';
        image.decoding = 'async';
        imageContainer.appendChild(image);
    } else {
        const image = document.createElement('div');
        image.className = 'vp-video-thumb-image';
        image.setAttribute('role', 'img');
        image.setAttribute('aria-label', alt);
        imageContainer.appendChild(image);
    }

    thumb.appendChild(imageContainer);

    // Generic videos, and ones still processing, have no duration. The badge has its own background, so leave it out.
    if (video.duration) {
        const duration = document.createElement('div');
        duration.className = 'vp-video-thumb-duration';
        duration.textContent = video.duration;
        duration.setAttribute(
            'aria-label',
            Craft.t('video-picker', 'Duration {duration}', { duration: video.duration }),
        );
        thumb.appendChild(duration);
    }

    // Real control (not a hover-only div) so pointer / AT / field-preview keyboard work.
    const play = document.createElement('button');
    play.type = 'button';
    play.className = 'vp-video-thumb-play';
    play.setAttribute('aria-label', Craft.t('video-picker', 'Play preview'));

    if (options.playInTabOrder) {
        // Field preview: clean thumb by default; glyph only on hover / focus-visible.
        // The control still covers the full thumb so touch / AT / keyboard stay usable.
        thumb.classList.add('vp-video-thumb--field');
    } else {
        // Explorer listbox: single tab stop on the option; `P` plays. Disc is CSS-hidden
        // at rest (hover / card focus-visible) so thumbs stay clean like the field preview.
        play.tabIndex = -1;
    }

    play.appendChild(createInlineIcon('play'));
    play.addEventListener('click', (event) => {
        event.preventDefault();
        // Don't bubble into card select / commit — play is its own action.
        event.stopPropagation();
        options.onPlay?.();
    });

    if (options.onPlay) {
        thumb.appendChild(play);
    }

    // Provider brand tile — bottom-left, mirrors duration on the right (field preview).
    if (options.showProviderIcon && video.providerIcon) {
        const provider = document.createElement('span');
        provider.className = 'vp-video-thumb-provider';
        provider.setAttribute('aria-hidden', 'true');
        if (video.providerColor) {
            provider.style.setProperty('--vp-provider-color', video.providerColor);
        }
        if (video.providerName) {
            provider.title = video.providerName;
        }
        // SVG from Auth ProviderHelper via the connected source — not user HTML.
        provider.innerHTML = video.providerIcon;
        thumb.appendChild(provider);
    }

    return thumb;
};

/** Keep one tab stop in the grid; selected (or first) card is the roving target. */
export const syncVideoCardSelection = (
    cards: NodeListOf<Element> | HTMLElement[],
    selectedId: string | number | null | undefined,
): void => {
    const list = [...cards] as HTMLElement[];
    let focusIndex = list.findIndex(
        (card) => card.getAttribute('aria-selected') === 'true',
    );

    list.forEach((card) => {
        const id = card.dataset.videoId ?? '';
        const selected = selectedId != null && id !== '' && String(selectedId) === String(id);
        card.setAttribute('aria-selected', selected ? 'true' : 'false');
        card.querySelector('.vp-video-thumb')?.classList.toggle('is-selected', selected);

        // Keep option name in sync with visual selection (A7).
        const base = (card.querySelector('.vp-video-card-text')?.textContent ?? '').trim()
            || Craft.t('video-picker', 'Video');
        const isPrivate = Boolean(card.querySelector('.vp-icon-private'));
        const parts = [
            base,
            isPrivate ? Craft.t('video-picker', 'Private') : null,
            selected ? Craft.t('video-picker', 'Selected') : null,
        ].filter(Boolean);
        card.setAttribute('aria-label', parts.join(', '));

        if (selected) {
            focusIndex = list.indexOf(card);
        }
    });

    if (focusIndex < 0) {
        focusIndex = 0;
    }

    list.forEach((card, index) => {
        card.tabIndex = index === focusIndex ? 0 : -1;
    });
};

const columnCount = (grid: HTMLElement): number => {
    const raw = getComputedStyle(grid).gridTemplateColumns;
    const count = raw.split(/\s+/).filter(Boolean).length;

    return count > 0 ? count : 1;
};

export const createVideoCard = (
    video: VideoData,
    selected: boolean,
    handlers: VideoCardHandlers,
): HTMLElement => {
    const card = document.createElement('div');
    card.className = 'vp-video-card';
    card.setAttribute('role', 'option');
    card.setAttribute('aria-selected', selected ? 'true' : 'false');
    // Roving tabindex is finalized by the grid after all cards mount.
    card.tabIndex = -1;

    if (video.id != null) {
        card.dataset.videoId = String(video.id);
    }

    const labelParts = [
        (video.title ?? '').trim() || Craft.t('video-picker', 'Video'),
        video.private ? Craft.t('video-picker', 'Private') : null,
        selected ? Craft.t('video-picker', 'Selected') : null,
    ].filter(Boolean);
    card.setAttribute('aria-label', labelParts.join(', '));

    const { onPlay } = handlers;
    const thumb = createVideoThumb(video, {
        selected,
        onPlay: onPlay && (() => onPlay(video)),
    });

    const container = document.createElement('div');
    container.className = 'vp-video-card-container';

    if (video.private) {
        // Decorative lock — “Private” is included in the option aria-label (avoids double speak).
        const privateIcon = document.createElement('div');
        privateIcon.className = 'vp-icon-private';
        privateIcon.setAttribute('aria-hidden', 'true');
        privateIcon.appendChild(createInlineIcon('lock'));
        container.appendChild(privateIcon);
    }

    const text = document.createElement('div');
    text.className = 'vp-video-card-text';
    text.textContent = video.title ?? '';
    // Title is duplicated in the option aria-label — hide from the accessibility tree here.
    text.setAttribute('aria-hidden', 'true');
    container.appendChild(text);

    card.append(thumb, container);

    card.addEventListener('click', () => handlers.onSelect(video));
    card.addEventListener('dblclick', () => handlers.onUse(video));

    card.addEventListener('keydown', (event: KeyboardEvent) => {
        if (event.key === ' ' || event.key === 'Spacebar') {
            event.preventDefault();
            handlers.onSelect(video);
            return;
        }

        // Enter selects; when already selected, commit (keyboard stand-in for double-click).
        if (event.key === 'Enter') {
            event.preventDefault();

            if (card.getAttribute('aria-selected') === 'true') {
                handlers.onUse(video);
            } else {
                handlers.onSelect(video);
            }

            return;
        }

        // Play without nesting a second tab stop inside the listbox option.
        if (onPlay && (event.key === 'p' || event.key === 'P')) {
            event.preventDefault();
            onPlay(video);
        }
    });

    return card;
};

/** What the grid shows when there are no videos, so an empty collection reads differently from a search with no results. */
export type VideoGridEmptyState = {
    sourceName?: string;
    collectionName?: string;
    /** The search that returned nothing. Leave blank when browsing a collection. */
    query?: string;
    /** The provider has more pages. The page is empty only after filtering, so the text mustn't sound final. */
    hasMore?: boolean;
    onClearSearch?: () => void;
};

const createEmptyState = (empty: VideoGridEmptyState): HTMLElement => {
    const panel = document.createElement('pk-state-panel');
    panel.className = 'vp-videos-empty';
    panel.setAttribute('heading-level', '3');

    const source = empty.sourceName ?? '';
    const query = empty.query?.trim() ?? '';

    if (query) {
        panel.setAttribute('heading', Craft.t('video-picker', 'No matching videos'));
        panel.setAttribute('icon', 'magnifying-glass');
        panel.append(empty.hasMore
            ? Craft.t('video-picker', 'None of the videos loaded so far match “{query}”. Load more to keep looking.', { query })
            : Craft.t('video-picker', 'Nothing on {source} matches “{query}”. Try other words, or clear the search to browse.', { source, query }));

        if (empty.onClearSearch) {
            const clear = document.createElement('pk-button');
            clear.setAttribute('slot', 'actions');
            clear.setAttribute('variant', 'default');
            clear.textContent = Craft.t('video-picker', 'Clear search');
            clear.addEventListener('click', () => empty.onClearSearch?.());
            panel.appendChild(clear);
        }

        return panel;
    }

    // Field settings such as Public Videos Only can hide everything in a collection, so the text doesn't claim it's empty.
    panel.setAttribute('heading', Craft.t('video-picker', 'No videos here yet'));
    panel.append(empty.hasMore
        ? Craft.t('video-picker', 'None of the videos loaded so far can be used in this field. Load more to keep looking.')
        : empty.collectionName
        ? Craft.t('video-picker', '{collection} on {source} has no videos this field can use.', { collection: empty.collectionName, source })
        : Craft.t('video-picker', '{source} has no videos this field can use.', { source }));

    return panel;
};

export const createVideoGrid = (
    videos: VideoData[],
    selectedId: string | number | null | undefined,
    handlers: VideoCardHandlers,
    empty: VideoGridEmptyState = {},
): HTMLElement => {
    if (!videos.length) {
        return createEmptyState(empty);
    }

    const grid = document.createElement('div');
    grid.className = 'vp-video-cards';
    grid.setAttribute('role', 'listbox');
    grid.setAttribute('aria-label', Craft.t('video-picker', 'Videos'));
    // Single-select listbox — Space/Enter select; footer Select (or Enter again) commits.
    grid.setAttribute('aria-multiselectable', 'false');

    for (const video of videos) {
        const selected = selectedId != null && video.id != null && String(selectedId) === String(video.id);
        grid.appendChild(createVideoCard(video, selected, handlers));
    }

    const cards = () => [...grid.querySelectorAll<HTMLElement>('.vp-video-card')];

    syncVideoCardSelection(grid.querySelectorAll('.vp-video-card'), selectedId);

    // Arrow keys move focus (and selection) across the visual grid columns.
    grid.addEventListener('keydown', (event: KeyboardEvent) => {
        const target = event.target;
        if (!(target instanceof HTMLElement) || !target.classList.contains('vp-video-card')) {
            return;
        }

        const list = cards();
        const index = list.indexOf(target);
        if (index < 0) {
            return;
        }

        const cols = columnCount(grid);
        // In a right-to-left control panel the next card is to the left.
        const right = getComputedStyle(grid).direction === 'rtl' ? -1 : 1;
        const clamp = (target: number): number => Math.min(list.length - 1, Math.max(0, target));
        let next = -1;

        switch (event.key) {
            case 'ArrowRight':
                next = clamp(index + right);
                break;
            case 'ArrowLeft':
                next = clamp(index - right);
                break;
            case 'ArrowDown':
                next = Math.min(list.length - 1, index + cols);
                break;
            case 'ArrowUp':
                next = Math.max(0, index - cols);
                break;
            case 'Home':
                next = 0;
                break;
            case 'End':
                next = list.length - 1;
                break;
            default:
                return;
        }

        if (next === index) {
            return;
        }

        event.preventDefault();
        const videoId = list[next].dataset.videoId;
        const video = videos.find((item) => videoId != null && String(item.id) === String(videoId));

        if (video) {
            // Move selection with focus so Tab → Select commits the focused card.
            handlers.onSelect(video);
            list[next].focus();
        } else {
            list[next].tabIndex = 0;
            target.tabIndex = -1;
            list[next].focus();
        }
    });

    return grid;
};
