import { type AjaxErrorInfo, formatErrorText } from '../utils/ajaxErrors.js';
import { createExplorerErrorPanel, toExplorerError } from '../utils/explorerErrorPanel.js';
import { createCollectionIcon } from '../utils/collectionIcons.js';
import { addDialogUiLayer } from '../utils/craftUiLayer.js';
import { debounce } from '../utils/formatVideo.js';
import { createVideoGrid, syncVideoCardSelection, type VideoData } from '../video/VideoCard.js';

type PkDialogElement = HTMLElement & { open: boolean };
type PkSelectElement = HTMLElement & { value: string };

type Collection = {
    name: string;
    method?: string | null;
    options?: Record<string, unknown> | unknown[];
    icon?: string | null;
};

type Section = {
    name: string;
    collections: Collection[];
};

type Source = {
    handle: string;
    name: string;
    supportsBrowse?: boolean;
    supportsSearch?: boolean;
    sections: Section[];
};

export type ExplorerDialogOptions = {
    mount: HTMLElement;
    fieldId?: number | null;
    elementId?: number | null;
    siteId?: number | null;
    /** Field setting — ANDed with each source’s supportsSearch. */
    allowSearch?: boolean;
    video?: VideoData | null;
    onSelect: (video: VideoData) => void;
    /** Shows the browser's stack for errors the server sends no details of. */
    devMode?: boolean;
    /** Left out when the field has Show Preview off. Call `onClosed` once the preview closes. */
    onPlay?: (video: VideoData, onClosed: () => void) => void;
    onClosed: () => void;
};

/**
 * Explorer browse dialog — ports Explorer.vue onto `pk-dialog` + `pk-select`.
 * AJAX contracts unchanged: get-sources / get-videos (+ nextPage pagination).
 */
export class ExplorerDialog {
    private readonly options: ExplorerDialogOptions;
    private readonly dialog: PkDialogElement;

    private loadingSources = false;
    private loadingVideos = false;
    private loadingMore = false;
    private nextPage: unknown = null;
    private sourcesError: AjaxErrorInfo | null = null;
    private videosError: AjaxErrorInfo | null = null;
    /** A failed Load More, shown beside its button so the loaded videos stay. */
    private moreError: string | null = null;
    private query = '';
    /** True while the grid is showing search results (not a sidebar collection). */
    private searching = false;
    private sources: Source[] = [];
    private videos: VideoData[] = [];
    private currentSource: Source | null = null;
    private currentCollection: Collection | null = null;
    private currentVideo: VideoData | null = null;
    private closed = false;
    private removeUiLayer: (() => void) | null = null;
    private requestVersion = 0;
    /**
     * The chosen source's collections while they load, or after they fail. Kept apart from `requestVersion`, so typing a
     * search doesn't drop them. A new request replaces it, which drops the answer to the one before.
     */
    private pendingSections: { failed: boolean } | null = null;

    private bodyEl!: HTMLElement;
    private footerRefresh!: HTMLElement;
    private footerCancel!: HTMLElement;
    private footerSelect!: HTMLElement;

    private mainEl: HTMLElement | null = null;
    private renderedSource: Source | null = null;
    private renderedCollection: Collection | null = null;
    private searchInput: (HTMLElement & { value?: string }) | null = null;
    /** Persistent polite region — survives body re-renders (Load More / search). */
    private liveRegion!: HTMLElement;

    private readonly debouncedSearch: (() => void) & { cancel: () => void };
    private readonly debouncedFetchVideos: (() => void) & { cancel: () => void };

    constructor(options: ExplorerDialogOptions) {
        this.options = options;
        this.currentVideo = options.video ?? null;

        this.debouncedSearch = debounce(() => this.search(), 1000);
        // Collection clicks wait 400ms like BEFORE (rapid nav shouldn't spam get-videos).
        this.debouncedFetchVideos = debounce(() => this.fetchVideos(), 400);

        this.dialog = document.createElement('pk-dialog') as PkDialogElement;
        this.dialog.classList.add('vp-explorer-dialog');
        this.dialog.setAttribute('label', Craft.t('video-picker', 'Browse videos…'));

        this.liveRegion = document.createElement('div');
        this.liveRegion.className = 'vp-sr-only';
        this.liveRegion.setAttribute('role', 'status');
        this.liveRegion.setAttribute('aria-live', 'polite');
        this.liveRegion.setAttribute('aria-atomic', 'true');
        this.dialog.appendChild(this.liveRegion);
        this.dialog.setAttribute('without-body-padding', '');
        // Sizing lives in CSS (`.vp-explorer-dialog`) so mins can cap to the viewport.

        this.bodyEl = document.createElement('div');
        this.bodyEl.className = 'vp-explorer-body';
        this.dialog.appendChild(this.bodyEl);

        this.footerRefresh = document.createElement('pk-button');
        this.footerRefresh.className = 'vp-explorer-refresh';
        this.footerRefresh.setAttribute('slot', 'footer');
        // Default variant + default size so icon-only square matches Cancel height (BEFORE `btn`).
        this.footerRefresh.setAttribute('variant', 'default');
        this.footerRefresh.setAttribute('title', Craft.t('video-picker', 'Refresh'));
        this.footerRefresh.setAttribute('aria-label', Craft.t('video-picker', 'Refresh'));
        const refreshIcon = document.createElement('pk-icon');
        refreshIcon.setAttribute('slot', 'start');
        refreshIcon.setAttribute('icon', 'arrows-rotate');
        this.footerRefresh.appendChild(refreshIcon);

        this.footerCancel = document.createElement('pk-button');
        this.footerCancel.setAttribute('slot', 'footer');
        this.footerCancel.setAttribute('variant', 'default');
        this.footerCancel.textContent = Craft.t('app', 'Cancel');

        this.footerSelect = document.createElement('pk-button');
        this.footerSelect.setAttribute('slot', 'footer');
        this.footerSelect.setAttribute('variant', 'primary');
        this.footerSelect.textContent = Craft.t('video-picker', 'Select');
        // Keyboard path for mouse double-click: Select, or Enter again on a selected card.
        this.footerSelect.setAttribute(
            'title',
            Craft.t('video-picker', 'Use the selected video (or press Enter on a selected card)'),
        );

        this.dialog.append(this.footerRefresh, this.footerCancel, this.footerSelect);
        options.mount.appendChild(this.dialog);

        this.footerRefresh.addEventListener('click', (event) => {
            event.preventDefault();
            this.fetchSources(true);
        });
        this.footerCancel.addEventListener('click', (event) => {
            event.preventDefault();
            this.close();
        });
        this.footerSelect.addEventListener('click', (event) => {
            event.preventDefault();
            this.commitSelect();
        });

        // Nested `pk-select` / overlays also emit composed `pk-open-change` + `pk-after-hide`.
        // Only tear down when *this* dialog closed — otherwise light-dismissing the source
        // select tears down the whole explorer (event.target is the select, not the dialog).
        this.dialog.addEventListener('pk-open-change', (event) => {
            if (event.target !== this.dialog) {
                return;
            }

            if (event instanceof CustomEvent && event.detail?.open === false) {
                this.finishClose();
            }
        });
        this.dialog.addEventListener('pk-after-hide', (event) => {
            if (event.target !== this.dialog) {
                return;
            }

            this.finishClose();
        });
    }

    open(): void {
        this.render();
        requestAnimationFrame(() => {
            if (this.closed) {
                return;
            }

            this.dialog.open = true;
            this.removeUiLayer = addDialogUiLayer(this.dialog);
            this.fetchSources();
        });
    }

    close(): void {
        this.invalidateRequests();
        this.pendingSections = null;
        this.dialog.open = false;
    }

    private finishClose(): void {
        if (this.closed) {
            return;
        }

        this.closed = true;
        this.removeUiLayer?.();
        this.invalidateRequests();
        window.setTimeout(() => this.dialog.remove(), 0);
        this.options.onClosed();
    }

    private commitSelect(): void {
        if (!this.currentVideo) {
            return;
        }

        this.options.onSelect(this.currentVideo);
        this.close();
    }

    private supportsSearch(): boolean {
        if (this.options.allowSearch === false) {
            return false;
        }

        return this.currentSource?.supportsSearch ?? true;
    }

    private canSelect(): boolean {
        return Boolean(this.currentVideo);
    }

    private resolveVideoMethod(searching = false): string | null {
        if (searching) {
            return 'search';
        }

        if (this.currentCollection?.method) {
            return this.currentCollection.method;
        }

        if (this.supportsSearch()) {
            return 'search';
        }

        return null;
    }

    private handleHydrateError(error: unknown): void {
        this.videos = [];
        this.nextPage = null;
        this.loadingVideos = false;
        this.videosError = toExplorerError(error, this.options.devMode);
        this.render(true);
    }

    private noBrowseMethodError(): AjaxErrorInfo {
        return {
            heading: Craft.t('app', 'Error'),
            text: Craft.t(
                'video-picker',
                'No collections are available for this source. Configure the source or choose another provider.',
            ),
            trace: '',
        };
    }

    private reset(): void {
        this.query = '';
        this.searching = false;
        this.nextPage = null;
        this.videos = [];

        if (this.searchInput) {
            this.searchInput.value = '';
        }
    }

    private setCollection(collection: Collection | null): void {
        this.currentCollection = collection;

        // PHP sometimes sends options as [] — coerce to a plain object.
        if (this.currentCollection && Array.isArray(this.currentCollection.options)) {
            this.currentCollection.options = {};
        }

        // Never carry search `q` on collection options (GH-6: playlistItems + q + pageToken).
        if (this.currentCollection?.options && !Array.isArray(this.currentCollection.options)) {
            delete (this.currentCollection.options as Record<string, unknown>).q;
            delete (this.currentCollection.options as Record<string, unknown>).nextPage;
        }
    }

    private isCollectionSelected(collection: Collection): boolean {
        return JSON.stringify(collection) === JSON.stringify(this.currentCollection);
    }

    /**
     * Base options for the active sidebar collection (playlist id, etc.).
     * Search query / pagination live on the dialog — never mutate this bag with `q`.
     */
    private browseOptions(): Record<string, unknown> {
        if (!this.currentCollection) {
            return {};
        }

        if (!this.currentCollection.options || Array.isArray(this.currentCollection.options)) {
            this.currentCollection.options = {};
        }

        const options = { ...(this.currentCollection.options as Record<string, unknown>) };
        delete options.q;
        delete options.nextPage;

        return options;
    }

    /** Params that bind AJAX to element canView + layout membership. */
    private elementContextParams(): Record<string, number> {
        const params: Record<string, number> = {};

        if (this.options.elementId) {
            params.elementId = this.options.elementId;
        }

        if (this.options.siteId) {
            params.siteId = this.options.siteId;
        }

        return params;
    }

    // -------------------------------------------------------------------------
    // AJAX
    // -------------------------------------------------------------------------

    private invalidateRequests(): number {
        this.debouncedSearch.cancel();
        this.debouncedFetchVideos.cancel();
        this.loadingMore = false;
        this.moreError = null;
        return ++this.requestVersion;
    }

    private isCurrentRequest(version: number): boolean {
        return !this.closed && version === this.requestVersion;
    }

    private fetchSources(refresh = false): void {
        const version = this.invalidateRequests();
        this.pendingSections = null;
        this.loadingSources = true;
        this.sourcesError = null;
        this.render();

        const data: Record<string, unknown> = {
            fieldId: this.options.fieldId,
            ...this.elementContextParams(),
        };

        Craft.sendActionRequest('POST', 'video-picker/videos/get-sources', { data })
            .then(async (response: { data: Source[] }) => {
                if (!this.isCurrentRequest(version)) {
                    return;
                }

                this.sources = response.data ?? [];
                this.loadingSources = false;

                if (!this.sources.length) {
                    this.currentSource = null;
                    this.setCollection(null);
                    this.currentVideo = null;
                    this.videos = [];
                    this.nextPage = null;
                    this.loadingVideos = false;
                    this.videosError = null;
                    this.render();
                    return;
                }

                // Prefer the previously selected source if it still exists.
                const previousHandle = this.currentSource?.handle;
                this.currentSource =
                    this.sources.find((s) => s.handle === previousHandle) ?? this.sources[0];

                if (this.currentSource.handle !== previousHandle) {
                    this.setCollection(null);
                }

                try {
                    await this.ensureSourceSections(this.currentSource, refresh);
                } catch (error: unknown) {
                    if (!this.isCurrentRequest(version)) {
                        return;
                    }

                    this.handleHydrateError(error);
                    return;
                }

                if (!this.isCurrentRequest(version)) {
                    return;
                }

                const collections = this.currentSource?.sections?.flatMap((section) => section.collections ?? []) ?? [];
                const previousCollection = refresh && this.currentSource?.handle === previousHandle
                    ? collections.find((collection) => collection.method === this.currentCollection?.method
                        && JSON.stringify(Array.isArray(collection.options) ? {} : collection.options ?? {})
                            === JSON.stringify(this.currentCollection?.options ?? {}))
                    : null;
                this.setCollection(previousCollection ?? collections[0] ?? null);

                if (this.query.trim() && this.supportsSearch()) {
                    this.searchVideos();
                } else {
                    this.query = '';
                    this.fetchVideos();
                }
            })
            .catch((error: unknown) => {
                if (!this.isCurrentRequest(version)) {
                    return;
                }

                this.sourcesError = toExplorerError(error, this.options.devMode);
                this.loadingSources = false;
                this.render();
            });
    }

    /**
     * Fetch the chosen source's sections separately from the source inventory,
     * so a provider failure leaves other sources available. Resolves to false when
     * the editor has moved on, and the answer was dropped.
     */
    private async ensureSourceSections(source: Source | null, refresh = false): Promise<boolean> {
        this.pendingSections = null;

        if (!source) {
            return true;
        }

        if (!refresh && (source.sections?.length ?? 0) > 0) {
            return true;
        }

        const pending = { failed: false };
        this.pendingSections = pending;
        const isCurrent = (): boolean => !this.closed && this.pendingSections === pending
            && this.currentSource?.handle === source.handle;

        const data: Record<string, unknown> = {
            fieldId: this.options.fieldId,
            hydrate: source.handle,
            ...this.elementContextParams(),
        };

        if (refresh) {
            data.refresh = true;
        }

        let response: { data: Source[] };

        try {
            response = await Craft.sendActionRequest('POST', 'video-picker/videos/get-sources', { data });
        } catch (error: unknown) {
            if (!isCurrent()) {
                return false;
            }

            pending.failed = true;
            throw error;
        }

        if (!isCurrent()) {
            return false;
        }

        this.pendingSections = null;
        const list = (response.data ?? []) as Source[];
        const hydrated = list.find((s) => s.handle === source.handle);

        if (!hydrated) {
            return true;
        }

        // Merge into the in-memory source list so the select stays consistent.
        this.sources = this.sources.map((s) => (s.handle === hydrated.handle ? hydrated : s));
        this.currentSource = hydrated;

        return true;
    }

    private chooseSource(source: Source): void {
        this.pendingSections = null;
        this.currentSource = source;
        // The last source's collection and search mean nothing to this one.
        this.setCollection(null);
        this.reset();
        this.browseSource();
    }

    /**
     * Browse the chosen source from its first collection, once its collections load. A search typed in the meantime
     * carries on, and only the sidebar changes.
     */
    private browseSource(): void {
        this.invalidateRequests();
        this.searching = false;
        this.nextPage = null;
        this.loadingVideos = true;
        this.videosError = null;
        this.render(true);

        if (this.pendingSections && !this.pendingSections.failed) {
            return;
        }

        void this.ensureSourceSections(this.currentSource)
            .then((current) => {
                if (!current) {
                    return;
                }

                this.setCollection(this.currentSource?.sections?.[0]?.collections?.[0] ?? null);
                this.renderCollections();

                if (!this.query.trim()) {
                    this.fetchVideos();
                }
            })
            .catch((error: unknown) => {
                // A search can still work. Emptying it tries the collections again.
                if (!this.query.trim()) {
                    this.invalidateRequests();
                    this.handleHydrateError(error);
                }
            });
    }

    private fetchVideos(): void {
        const version = this.invalidateRequests();

        if (!this.currentSource || this.closed) {
            return;
        }

        // Nothing to browse until the source's collections load.
        if (this.pendingSections && !this.currentCollection) {
            this.browseSource();
            return;
        }

        const method = this.resolveVideoMethod(false);

        if (!method) {
            this.searching = false;
            this.nextPage = null;
            this.loadingVideos = false;
            this.videos = [];
            this.videosError = this.noBrowseMethodError();
            this.render(true);
            return;
        }

        this.searching = false;
        this.nextPage = null;
        this.loadingVideos = true;
        this.videosError = null;
        this.render(true);

        const data = {
            source: this.currentSource.handle,
            method,
            options: method === 'search' && !this.query.trim() ? {} : this.browseOptions(),
            fieldId: this.options.fieldId,
            ...this.elementContextParams(),
        };

        Craft.sendActionRequest('POST', 'video-picker/videos/get-videos', { data })
            .then((response: { data: { videos: VideoData[]; nextPage: unknown } }) => {
                if (!this.isCurrentRequest(version)) {
                    return;
                }

                this.videos = response.data.videos ?? [];
                this.nextPage = response.data.nextPage;
            })
            .catch((error: unknown) => {
                if (!this.isCurrentRequest(version)) {
                    return;
                }

                this.videosError = toExplorerError(error, this.options.devMode);
            })
            .finally(() => {
                if (!this.isCurrentRequest(version)) {
                    return;
                }

                this.loadingVideos = false;
                this.render(true);
                this.announceVideoCount();
            });
    }

    private fetchMoreVideos(): void {
        const version = this.requestVersion;
        // Loading replaces the button, so note now whether it had focus.
        const fromLoadMore = Boolean(document.activeElement?.closest('.vp-videos-more'));

        if (!this.currentSource || this.closed || this.loadingMore || this.loadingVideos || !this.nextPage) {
            return;
        }

        this.loadingMore = true;
        this.videosError = null;
        this.moreError = null;
        this.renderMoreState();

        const searching = this.searching && Boolean(this.query.trim());
        const method = this.resolveVideoMethod(searching);

        if (!method) {
            this.loadingMore = false;
            this.videosError = this.noBrowseMethodError();
            this.render(true);
            return;
        }

        const options = searching
            ? { q: this.query.trim(), nextPage: this.nextPage }
            : { ...this.browseOptions(), nextPage: this.nextPage };

        const data: Record<string, unknown> = {
            source: this.currentSource.handle,
            method,
            options,
            fieldId: this.options.fieldId,
            ...this.elementContextParams(),
        };

        const previousCount = this.videos.length;

        Craft.sendActionRequest('POST', 'video-picker/videos/get-videos', { data })
            .then((response: { data: { videos: VideoData[]; nextPage: unknown } }) => {
                if (!this.isCurrentRequest(version)) {
                    return;
                }

                this.videos = this.videos.concat(response.data.videos ?? []);
                this.nextPage = response.data.nextPage;
            })
            .catch((error: unknown) => {
                if (!this.isCurrentRequest(version)) {
                    return;
                }

                this.moreError = formatErrorText(error);
            })
            .finally(() => {
                if (!this.isCurrentRequest(version)) {
                    return;
                }

                this.loadingMore = false;
                // Full re-render replaces the grid (and kills focus). Capture before
                // rebuild so keyboard nav can continue on the same / selected card.
                const restoreId = this.captureFocusedVideoId();
                const scrollTop = this.mainEl?.scrollTop ?? 0;
                const reveal = fromLoadMore && this.isLoadMoreInView();
                this.render(true);
                if (this.mainEl) {
                    this.mainEl.scrollTop = scrollTop;
                }
                this.restoreVideoCardFocus(restoreId);

                if (fromLoadMore && restoreId == null) {
                    this.focusAfterLoadMore(previousCount, reveal);
                }

                this.announceVideoCount(previousCount);
            });
    }

    private searchVideos(): void {
        const version = this.invalidateRequests();

        if (!this.currentSource || this.closed) {
            return;
        }

        const q = this.query.trim();

        // Empty search returns to the active collection browse (clear bleed state).
        if (!q) {
            this.searching = false;
            this.fetchVideos();
            return;
        }

        this.searching = true;
        this.nextPage = null;
        this.loadingVideos = true;
        this.videosError = null;
        this.render(true);

        const data = {
            source: this.currentSource.handle,
            method: 'search',
            options: { q },
            fieldId: this.options.fieldId,
            ...this.elementContextParams(),
        };

        Craft.sendActionRequest('POST', 'video-picker/videos/get-videos', { data })
            .then((response: { data: { videos: VideoData[]; nextPage: unknown } }) => {
                if (!this.isCurrentRequest(version)) {
                    return;
                }

                this.videos = response.data.videos ?? [];
                this.nextPage = response.data.nextPage;
            })
            .catch((error: unknown) => {
                if (!this.isCurrentRequest(version)) {
                    return;
                }

                this.videosError = toExplorerError(error, this.options.devMode);
            })
            .finally(() => {
                if (!this.isCurrentRequest(version)) {
                    return;
                }

                this.loadingVideos = false;
                this.render(true);
                this.announceVideoCount();
            });
    }

    private search(): void {
        this.debouncedSearch.cancel();
        this.searchVideos();
    }

    /** Empty the search box and go back to browsing the active collection. */
    private clearSearch(): void {
        this.debouncedSearch.cancel();
        this.query = '';

        if (this.searchInput) {
            this.searchInput.value = '';
            this.searchInput.focus();
        }

        this.searchVideos();
    }

    private maybeLoadMore(): void {
        // Restoring the scroll position after a failed page scrolls to the bottom again, so leave the retry to Load More.
        if (!this.nextPage || this.loadingMore || this.moreError || !this.mainEl) {
            return;
        }

        const { scrollHeight, scrollTop, clientHeight } = this.mainEl;

        if (scrollHeight - scrollTop <= clientHeight + 15) {
            this.fetchMoreVideos();
        }
    }

    // -------------------------------------------------------------------------
    // DOM
    // -------------------------------------------------------------------------

    private render(preserveNavigation = false): void {
        this.footerSelect.toggleAttribute('disabled', !this.canSelect());

        // Keep connected controls and their focus/caret while asynchronous results change.
        if (preserveNavigation && !this.loadingSources && !this.sourcesError && this.mainEl?.isConnected
            && this.renderedSource === this.currentSource && this.renderedCollection === this.currentCollection) {
            this.renderVideoResults(this.mainEl);
            return;
        }

        const sidebar = this.bodyEl.querySelector('.vp-explorer-sidebar');

        // Loading the source list clears the sidebar, so a sidebar still here lists the current sources. Keep its source
        // select, which has keyboard focus while switching source, and rebuild what depends on the source.
        if (sidebar && this.mainEl && !this.loadingSources && !this.sourcesError) {
            this.renderedSource = this.currentSource;
            this.renderedCollection = this.currentCollection;
            sidebar.querySelector('nav')?.replaceWith(this.buildCollections());
            this.mainEl.replaceWith(this.buildMain());
            return;
        }

        this.bodyEl.replaceChildren();

        if (this.loadingSources) {
            this.bodyEl.appendChild(this.centeredSpinner('md', Craft.t('video-picker', 'Loading sources…')));
            return;
        }

        if (this.sourcesError) {
            this.bodyEl.appendChild(createExplorerErrorPanel(this.sourcesError));
            return;
        }

        const explorer = document.createElement('div');
        explorer.className = 'vp-explorer';
        this.renderedSource = this.currentSource;
        this.renderedCollection = this.currentCollection;

        explorer.append(this.buildSidebar(), this.buildMain());
        this.bodyEl.appendChild(explorer);
    }

    /** Fill in the sidebar's collections, keeping the source select and search box the editor may be using. */
    private renderCollections(): void {
        const nav = this.buildSidebar().querySelector('nav');

        if (nav) {
            this.bodyEl.querySelector('nav')?.replaceWith(nav);
        }

        this.renderedSource = this.currentSource;
        this.renderedCollection = this.currentCollection;
    }

    /** Avoid full re-render while appending — only swap the Load More / spinner row. */
    private renderMoreState(): void {
        const more = this.bodyEl.querySelector('.vp-videos-more');

        if (!more) {
            this.render();
            return;
        }

        more.replaceChildren();

        if (this.loadingMore) {
            const spinner = document.createElement('pk-spinner');
            spinner.setAttribute('size', 'sm');
            spinner.setAttribute('aria-hidden', 'true');
            more.setAttribute('role', 'status');
            more.setAttribute('aria-live', 'polite');
            more.setAttribute('aria-busy', 'true');
            const sr = document.createElement('span');
            sr.className = 'vp-sr-only';
            sr.textContent = Craft.t('video-picker', 'Loading more videos…');
            more.append(spinner, sr);
        } else {
            more.removeAttribute('role');
            more.removeAttribute('aria-live');
            more.removeAttribute('aria-busy');
            const btn = document.createElement('pk-button');
            btn.setAttribute('variant', 'secondary');
            btn.textContent = Craft.t('video-picker', 'Load More');
            btn.addEventListener('click', () => this.fetchMoreVideos());
            more.appendChild(btn);
        }
    }

    private centeredSpinner(
        size: 'sm' | 'md' | 'lg' = 'md',
        statusText = Craft.t('video-picker', 'Loading…'),
    ): HTMLElement {
        const wrap = document.createElement('div');
        // Absolute to `.vp-explorer-main` (BEFORE `.vp-no-videos`) — not the short videos wrap.
        wrap.className = 'vp-centered';
        wrap.setAttribute('role', 'status');
        wrap.setAttribute('aria-live', 'polite');
        wrap.setAttribute('aria-busy', 'true');
        const spinner = document.createElement('pk-spinner');
        // BEFORE `vp-loading-lg` is 2rem → kit `md` (kit `lg` is 3rem and reads huge).
        spinner.setAttribute('size', size);
        spinner.setAttribute('aria-hidden', 'true');
        const sr = document.createElement('span');
        sr.className = 'vp-sr-only';
        sr.textContent = statusText;
        wrap.append(spinner, sr);

        return wrap;
    }

    private buildSidebar(): HTMLElement {
        const sidebar = document.createElement('div');
        sidebar.className = 'vp-explorer-sidebar';

        const selectWrap = document.createElement('div');
        selectWrap.className = 'vp-sidebar-select';

        const select = document.createElement('pk-select') as PkSelectElement;
        select.setAttribute('width', 'full');
        select.setAttribute('aria-label', Craft.t('video-picker', 'Source'));

        for (const source of this.sources) {
            const option = document.createElement('pk-option');
            option.setAttribute('value', source.handle);
            option.setAttribute('label', source.name);
            option.textContent = source.name;

            if (this.currentSource?.handle === source.handle) {
                option.setAttribute('selected', '');
            }

            select.appendChild(option);
        }

        if (this.currentSource) {
            select.value = this.currentSource.handle;
        }

        select.addEventListener('pk-change', () => {
            const handle = select.value;
            const next = this.sources.find((s) => s.handle === handle);

            if (!next || next === this.currentSource) {
                return;
            }

            this.chooseSource(next);
        });

        selectWrap.appendChild(select);
        sidebar.append(selectWrap, this.buildCollections());

        return sidebar;
    }

    private buildCollections(): HTMLElement {
        const nav = document.createElement('nav');
        const list = document.createElement('ul');
        const links = new Map<HTMLAnchorElement, Collection>();

        const syncSelection = (): void => {
            links.forEach((collection, link) => {
                const selected = this.isCollectionSelected(collection);
                link.classList.toggle('sel', selected);

                if (selected) {
                    link.setAttribute('aria-current', 'true');
                } else {
                    link.removeAttribute('aria-current');
                }
            });
        };

        if (this.currentSource) {
            for (const section of this.currentSource.sections ?? []) {
                const heading = document.createElement('li');
                heading.className = 'heading';
                const span = document.createElement('span');
                span.textContent = section.name;
                heading.appendChild(span);
                list.appendChild(heading);

                for (const collection of section.collections ?? []) {
                    const li = document.createElement('li');
                    const a = document.createElement('a');
                    a.href = '#';
                    links.set(a, collection);

                    if (collection.icon) {
                        a.appendChild(createCollectionIcon(collection.icon));
                    }

                    a.append(document.createTextNode(collection.name));
                    a.addEventListener('click', (event) => {
                        event.preventDefault();
                        this.invalidateRequests();
                        this.loadingVideos = true;
                        this.setCollection(collection);
                        // Leave search mode so browse never inherits q / search pageToken (GH-6).
                        this.query = '';
                        this.searching = false;
                        this.nextPage = null;
                        if (this.searchInput) {
                            this.searchInput.value = '';
                        }
                        // Move the selection in place, so the chosen link keeps keyboard focus.
                        syncSelection();
                        this.renderedCollection = this.currentCollection;
                        this.render(true);
                        this.debouncedFetchVideos();
                    });
                    li.appendChild(a);
                    list.appendChild(li);
                }
            }
        }

        syncSelection();
        nav.appendChild(list);

        return nav;
    }

    /** Update selection chrome in place so the scroll position survives a card click. */
    private selectCurrentVideo(video: VideoData): void {
        this.currentVideo = video;
        this.footerSelect.toggleAttribute('disabled', !this.canSelect());

        syncVideoCardSelection(
            this.bodyEl.querySelectorAll('.vp-video-card'),
            video.id ?? null,
        );
    }

    /**
     * The videos can be rebuilt while a preview is open, which removes the card it would give focus back to. Use the
     * video's new card, or the search box or Refresh when the video isn't listed any more.
     */
    private restorePreviewFocus(video: VideoData): void {
        // Focus only leaves the preview in timeouts set as it closes: `pk-dialog` gives it back to a card that's still
        // here, or removing the preview drops it on the body. Check after both.
        window.setTimeout(() => {
            if (document.activeElement !== document.body) {
                return;
            }

            this.restoreVideoCardFocus(video.id != null ? String(video.id) : null);

            if (document.activeElement === document.body) {
                const search = this.bodyEl.querySelector<HTMLElement>('.vp-videos-search-wrapper pk-input');

                (search ?? this.footerRefresh).focus();
            } else {
                // New results start at the top, which can leave the card out of view.
                document.activeElement?.scrollIntoView({ block: 'nearest' });
            }
        }, 0);
    }

    /** Prefer the focused card; fall back to the current selection (Load More / spinner). */
    private captureFocusedVideoId(): string | null {
        const active = document.activeElement;

        if (active instanceof HTMLElement) {
            const card = active.closest('.vp-video-card');

            if (card instanceof HTMLElement && card.dataset.videoId) {
                return card.dataset.videoId;
            }

            // The editor may have moved to search or another control during pagination.
            if (active !== document.body && !active.closest('.vp-videos-more')) {
                return null;
            }
        }

        // The selection can be the field's saved video or one from another collection, without a card here.
        const selectedId = this.currentVideo?.id != null ? String(this.currentVideo.id) : null;

        return this.videos.some((video) => String(video.id) === selectedId) ? selectedId : null;
    }

    private restoreVideoCardFocus(videoId: string | null): void {
        if (videoId == null || videoId === '') {
            return;
        }

        const card = this.bodyEl.querySelector(
            `.vp-video-card[data-video-id="${CSS.escape(videoId)}"]`,
        ) as HTMLElement | null;

        if (card) {
            this.focusCard(card);
        }
    }

    /** Focus a card and make it the grid's tab stop, so leaving and re-entering the grid comes back to it. */
    private focusCard(card: HTMLElement): void {
        this.bodyEl.querySelectorAll<HTMLElement>('.vp-video-card').forEach((other) => {
            other.tabIndex = other === card ? 0 : -1;
        });

        card.focus({ preventScroll: true });
    }

    /**
     * Load More had focus and there's no card to return to. Carry on from the first video the page added. When it added
     * none, stay on the new Load More, or go to the last card once there are no more pages. `reveal` scrolls the target
     * fully into view.
     */
    private focusAfterLoadMore(firstNewIndex: number, reveal: boolean): void {
        const focusIsFree = (): boolean => !document.activeElement || document.activeElement === document.body;

        // The editor may have moved to search or another control while the page loaded.
        if (!focusIsFree()) {
            return;
        }

        const cards = this.bodyEl.querySelectorAll<HTMLElement>('.vp-video-card');
        const button = this.bodyEl.querySelector<HTMLElement & { updateComplete?: Promise<unknown> }>('.vp-videos-more pk-button');

        if (!cards[firstNewIndex] && button) {
            // A new `pk-button` can't take focus until it has rendered.
            void Promise.resolve(button.updateComplete).then(() => {
                if (!this.closed && button.isConnected && focusIsFree()) {
                    button.focus({ preventScroll: true });

                    if (reveal) {
                        button.scrollIntoView({ block: 'nearest' });
                    }
                }
            });

            return;
        }

        const card = cards[firstNewIndex] ?? cards[cards.length - 1];

        if (card) {
            this.focusCard(card);

            if (reveal) {
                card.scrollIntoView({ block: 'nearest' });
            }
        }
    }

    /** Whether the Load More row is at least partly in view. When it isn't, the editor has scrolled away from it. */
    private isLoadMoreInView(): boolean {
        const row = this.bodyEl.querySelector('.vp-videos-more')?.getBoundingClientRect();
        const panel = this.mainEl?.getBoundingClientRect();

        return Boolean(row && panel && row.top < panel.bottom && row.bottom > panel.top);
    }

    private buildMain(): HTMLElement {
        const main = document.createElement('div');
        main.className = 'vp-explorer-main';
        main.addEventListener('scroll', () => this.maybeLoadMore());
        this.mainEl = main;

        if (this.currentSource && this.supportsSearch()) {
            const searchWrap = document.createElement('div');
            searchWrap.className = 'vp-videos-search-wrapper';

            const search = document.createElement('pk-input') as HTMLElement & { value?: string };
            search.setAttribute('type', 'search');
            const searchLabel = Craft.t('video-picker', 'Search {source} videos…', {
                source: this.currentSource.name,
            });
            search.setAttribute('placeholder', searchLabel);
            // Accessible name must not rely on placeholder alone (A6).
            search.setAttribute('aria-label', searchLabel);
            const searchIcon = document.createElement('pk-icon');
            searchIcon.setAttribute('slot', 'start');
            searchIcon.setAttribute('icon', 'magnifying-glass');
            search.appendChild(searchIcon);
            search.value = this.query;
            this.searchInput = search;

            const applySearchName = (): void => {
                search.setAttribute('aria-label', searchLabel);
                search.shadowRoot?.querySelector('input')?.setAttribute('aria-label', searchLabel);
            };
            applySearchName();
            void customElements.whenDefined('pk-input').then(() => {
                requestAnimationFrame(applySearchName);
            });

            search.addEventListener('input', () => {
                this.invalidateRequests();
                this.query = search.value ?? '';
                this.debouncedSearch();
            });
            // Capture Enter before pk-input stops it as an implicit form submit, and leave an Enter that confirms an IME
            // suggestion alone, as the field's URL box does.
            search.addEventListener('keydown', (event: Event) => {
                const { key, isComposing, keyCode } = event as KeyboardEvent;

                if (key !== 'Enter' || isComposing || keyCode === 229) {
                    return;
                }

                event.preventDefault();
                this.search();
            }, { capture: true });

            searchWrap.appendChild(search);
            main.appendChild(searchWrap);
        }

        this.renderVideoResults(main);

        return main;
    }

    private renderVideoResults(main: HTMLElement): void {
        const { onPlay } = this.options;

        for (const child of Array.from(main.children)) {
            if (!child.classList.contains('vp-videos-search-wrapper')) {
                child.remove();
            }
        }

        const videosWrap = document.createElement('div');
        videosWrap.className = 'vp-videos-wrapper';

        if (this.loadingVideos) {
            // Mount on `main` so absolute centering uses the full panel (search + body), like BEFORE.
            main.appendChild(this.centeredSpinner('md', Craft.t('video-picker', 'Loading videos…')));
        } else if (this.videosError) {
            main.appendChild(createExplorerErrorPanel(this.videosError));
        } else {
            videosWrap.appendChild(
                createVideoGrid(this.videos, this.currentVideo?.id ?? null, {
                    onSelect: (video) => this.selectCurrentVideo(video),
                    onUse: (video) => {
                        this.currentVideo = video;
                        this.commitSelect();
                    },
                    onPlay: onPlay && ((video) => onPlay(video, () => this.restorePreviewFocus(video))),
                }, {
                    sourceName: this.currentSource?.name,
                    collectionName: this.currentCollection?.name,
                    query: this.searching ? this.query : '',
                    hasMore: Boolean(this.nextPage),
                    onClearSearch: () => this.clearSearch(),
                }),
            );

            if (this.nextPage) {
                const more = document.createElement('div');
                more.className = 'vp-videos-more';

                if (this.loadingMore) {
                    const spinner = document.createElement('pk-spinner');
                    spinner.setAttribute('size', 'sm');
                    spinner.setAttribute('aria-hidden', 'true');
                    more.setAttribute('role', 'status');
                    more.setAttribute('aria-live', 'polite');
                    more.setAttribute('aria-busy', 'true');
                    const sr = document.createElement('span');
                    sr.className = 'vp-sr-only';
                    sr.textContent = Craft.t('video-picker', 'Loading more videos…');
                    more.append(spinner, sr);
                } else {
                    if (this.moreError) {
                        const error = document.createElement('p');
                        error.className = 'error vp-videos-more-error';
                        error.setAttribute('role', 'alert');
                        error.textContent = this.moreError;
                        more.appendChild(error);
                    }

                    const btn = document.createElement('pk-button');
                    btn.setAttribute('variant', 'secondary');
                    btn.textContent = Craft.t('video-picker', 'Load More');
                    btn.addEventListener('click', () => this.fetchMoreVideos());
                    more.appendChild(btn);
                }

                videosWrap.appendChild(more);
            }

            main.appendChild(videosWrap);
        }
    }

    /**
     * Announce total (and optional newly appended) video counts after grid updates.
     * Clears first so identical strings still fire for successive Load More calls.
     */
    private announceVideoCount(previousCount?: number): void {
        if (this.videosError || this.moreError) {
            return;
        }

        const total = this.videos.length;
        const message =
            previousCount != null && total > previousCount
                ? Craft.t(
                      'video-picker',
                      '{added, number} more {added, plural, =1{video} other{videos}} loaded. {total, number} total.',
                      { added: total - previousCount, total },
                  )
                : Craft.t(
                      'video-picker',
                      '{count, number} {count, plural, =1{video} other{videos}} loaded.',
                      { count: total },
                  );

        this.liveRegion.textContent = '';
        requestAnimationFrame(() => {
            this.liveRegion.textContent = message;
        });
    }
}
