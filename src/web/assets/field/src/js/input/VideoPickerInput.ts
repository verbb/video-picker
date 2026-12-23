// Video Picker field input — Plugin Kit v2 web components.
//
// Translates `video-picker-before/.../VideoPickerInput.vue` (+ Explorer / Preview /
// VideoCard / VideoThumb) onto imperative DOM + `pk-*`. Plugin Kit wins on chrome;
// AJAX endpoints and the posted URL value contract stay the same.

import { ExplorerDialog } from '../explorer/ExplorerDialog.js';
import { PreviewDialog } from '../preview/PreviewDialog.js';
import { formatErrorText } from '../utils/ajaxErrors.js';
import { debounce, formatPlays, formatTimeAgo } from '../utils/formatVideo.js';
import { isHttpVideoUrl, isResolvableVideoUrl } from '../utils/videoUrl.js';
import { createVideoThumb, type VideoData } from '../video/VideoCard.js';

export type VideoValue = VideoData;

export interface VideoPickerSettings {
    inputId: string;
    inputName: string;
    fieldId?: number | null;
    /** Owning element for AJAX canView / layout checks (Matrix block or entry). */
    elementId?: number | null;
    siteId?: number | null;
    value?: VideoValue | null;
    showExplorer?: boolean;
    showPreview?: boolean;
    showProviderIcon?: boolean;
    allowUrlInput?: boolean;
    allowSearch?: boolean;
    /** False when the user lacks Explore videos, which every lookup request needs. */
    allowLookup?: boolean;
    /** Empty URL control hint; falls back to “Enter a video URL” when unset. */
    placeholder?: string | null;
    devMode?: boolean;
    sourceCount?: number;
    sourceWarning?: string;
}

type PkInputElement = HTMLElement & { value: string; focus?: () => void };

const parseJson = <T>(raw: string | null | undefined, fallback: T): T => {
    if (!raw) {
        return fallback;
    }

    try {
        return JSON.parse(raw) as T;
    } catch {
        return fallback;
    }
};

const isPlainObject = (value: unknown): value is Record<string, unknown> =>
    Boolean(value) && typeof value === 'object' && !Array.isArray(value);

export class VideoPickerInput {
    private readonly root: HTMLElement;
    private readonly settings: VideoPickerSettings;

    private loadingVideo = false;
    private videoError: string | null = null;
    private videoUrl: string | null = null;
    private enableExplorer = true;
    private enablePreview = true;
    private showProviderIcon = false;
    private allowUrlInput = true;
    private allowSearch = true;
    private allowLookup = true;
    /** Craft rendered the field read-only (`getStaticHtml()`), so the value can't be posted. */
    private readOnly = false;
    private currentVideo: VideoData | null = null;
    /** The URL `currentVideo` was resolved for, which can differ from the canonical URL it holds. */
    private resolvedUrl: string | null = null;
    private requestVersion = 0;

    private wrap!: HTMLElement;
    /** Visible chrome only — nameless so it never participates in FormObserver serialize. */
    private urlInput!: PkInputElement;
    /** SSR native control Craft serializes / posts (name = inputName). */
    private valueInput!: HTMLInputElement;
    private previewHost!: HTMLElement;
    /** Tells screen readers which video a URL turned out to be. It stays in place while the preview is rebuilt. */
    private liveRegion!: HTMLElement;
    private browseButton: HTMLElement | null = null;
    /** The preview card's Refresh, which is rebuilt with the card. */
    private refreshButton: HTMLElement | null = null;
    private explorerOpen = false;
    private previewOpen = false;
    /** Debounced get-video — only runs for complete provider URLs (D05). */
    private readonly debouncedFetchVideo: (() => void) & { cancel: () => void };

    constructor(root: HTMLElement) {
        this.root = root;
        this.settings = parseJson<VideoPickerSettings>(root.getAttribute('data-settings'), {
            inputId: '',
            inputName: '',
        });
        this.debouncedFetchVideo = debounce(() => this.fetchVideo(), 400);
    }

    init(): void {
        this.enableExplorer = Boolean(this.settings.showExplorer);
        this.enablePreview = Boolean(this.settings.showPreview);
        this.showProviderIcon = Boolean(this.settings.showProviderIcon);
        this.allowUrlInput = this.settings.allowUrlInput !== false;
        this.allowSearch = this.settings.allowSearch !== false;
        this.allowLookup = this.settings.allowLookup !== false;
        this.currentVideo = this.settings.value ?? null;
        this.videoUrl = this.currentVideo?.url ?? null;

        this.buildDom();
        this.resolvedUrl = this.currentVideo ? this.videoUrl : null;
        this.bindEvents();
        this.syncPreview();
    }

    // -------------------------------------------------------------------------
    // DOM
    // -------------------------------------------------------------------------

    private buildDom(): void {
        // Keep the Twig-rendered named hidden — recreating it after FormObserver’s
        // first serialize looks like a form change (false provisional draft).
        this.adoptValueInput();

        // Craft disables the posted input when the field isn't editable (a revision, the
        // field's Editable condition, or view-only access). Any change would be silently
        // dropped on save, so show the selection without the editing controls.
        this.readOnly = this.valueInput.disabled;

        [...this.root.children].forEach((child) => {
            if (child === this.valueInput) {
                return;
            }

            child.remove();
        });

        this.wrap = document.createElement('div');
        this.wrap.className = 'vp-input';

        const urlRow = document.createElement('div');
        urlRow.className = 'vp-input-row';

        if (this.allowUrlInput && !this.readOnly) {
            // Nameless on purpose — Craft FormObserver uses jQuery serialize, which
            // ignores ElementInternals / form-associated custom elements.
            this.urlInput = document.createElement('pk-input') as PkInputElement;
            this.urlInput.setAttribute('placeholder', this.placeholder);
            this.associateCraftFieldLabel();

            // Display only — posted value stays on the SSR hidden unless it actually differs.
            const displayUrl = this.valueInput.value || this.videoUrl || '';
            this.videoUrl = displayUrl || null;

            if (displayUrl) {
                this.urlInput.value = displayUrl;
            }

            urlRow.appendChild(this.urlInput);
        } else {
            // Browse-only: keep a display-only URL when a video is already selected.
            this.urlInput = document.createElement('pk-input') as PkInputElement;
            this.urlInput.setAttribute('readonly', '');
            this.urlInput.toggleAttribute('disabled', true);
            this.urlInput.setAttribute(
                'placeholder',
                this.readOnly ? '' : Craft.t('video-picker', 'Browse videos to select…'),
            );
            const displayUrl = this.valueInput.value || this.videoUrl || '';
            this.videoUrl = displayUrl || null;
            if (displayUrl) {
                this.urlInput.value = displayUrl;
            }
            urlRow.appendChild(this.urlInput);
        }

        if (this.hasSources() && this.enableExplorer && !this.readOnly) {
            // Link chrome + absolute placement matches BEFORE’s in-field “Browse videos…” control.
            // Text won’t fit pk-input’s ≤1.25rem end adornment, so overlay instead of slot=end.
            const browse = document.createElement('pk-button');
            browse.className = 'vp-browse';
            browse.setAttribute('variant', 'link');
            browse.setAttribute('size', 'sm');
            browse.textContent = Craft.t('video-picker', 'Browse videos…');
            browse.addEventListener('click', (event) => {
                event.preventDefault();
                this.openExplorer();
            });
            this.browseButton = browse;
            urlRow.appendChild(browse);
            urlRow.classList.add('has-browse');
        }

        this.wrap.appendChild(urlRow);

        this.previewHost = document.createElement('div');
        this.previewHost.className = 'vp-preview-host';
        this.wrap.appendChild(this.previewHost);

        this.liveRegion = document.createElement('div');
        this.liveRegion.className = 'vp-sr-only';
        this.liveRegion.setAttribute('role', 'status');
        this.wrap.appendChild(this.liveRegion);

        // Value input first so serialize order stays stable if other named nodes appear later.
        this.root.append(this.valueInput, this.wrap);
        this.syncBusyState();
    }

    /**
     * Mark the field as busy during a lookup. Screen readers don't announce this, and the lookup isn't announced on
     * purpose, because one can start with every keystroke. Only its result is, once.
     */
    private syncBusyState(): void {
        this.wrap.toggleAttribute('aria-busy', this.loadingVideo);
        this.previewHost.toggleAttribute('aria-busy', this.loadingVideo);
    }

    /** Field setting when set; otherwise the historical default URL hint. */
    private get placeholder(): string {
        const raw = this.settings.placeholder;
        if (typeof raw === 'string' && raw.trim()) {
            return raw.trim();
        }

        return Craft.t('video-picker', 'Enter a video URL');
    }

    /**
     * Wire Craft’s field <label> to pk-input.
     * `label[for]` must match the host id (click-to-focus). Craft namespaces both on the
     * server, so move the id from the root, which a label can't focus. The shadow <input> also
     * needs aria-label — pk-input does not forward host labelling into its textbox,
     * so without this the accessible name falls back to the placeholder.
     */
    private associateCraftFieldLabel(): void {
        const field = this.root.closest('.field');
        const label = field?.querySelector<HTMLLabelElement>('.heading label');
        const labelFor = label?.getAttribute('for');
        const target = labelFor ? document.getElementById(labelFor) : null;
        let inputId = this.root.id || this.settings.inputId;

        if (labelFor && (!target || target === this.root)) {
            // Also covers a label given its own id, which matches nothing here until the URL input takes it.
            inputId = labelFor;
        } else if (label && target && !field?.contains(target)) {
            // Another copy of the field already has that id, so the label would focus that one.
            inputId = this.root.id || Craft.formatInputId(this.valueInput.name);
            label.setAttribute('for', inputId);
        }

        if (inputId) {
            this.root.removeAttribute('id');
            this.urlInput.id = inputId;
        }

        const name = label?.textContent?.replace(/\s+/g, ' ').trim();
        if (!name) {
            return;
        }

        const applyName = (): void => {
            this.urlInput.setAttribute('aria-label', name);
            this.urlInput.shadowRoot
                ?.querySelector('input')
                ?.setAttribute('aria-label', name);
        };

        applyName();
        void customElements.whenDefined('pk-input').then(() => {
            requestAnimationFrame(applyName);
        });
    }

    /**
     * Prefer Twig `data-video-picker-value`. Fallback create is only for remounts
     * without SSR — that path can still false-dirty ElementEditor, so keep it rare.
     */
    private adoptValueInput(): void {
        let input = this.root.querySelector<HTMLInputElement>('input[data-video-picker-value]');

        if (!input) {
            // Remount without SSR — name must already be fully namespaced
            // (namespaceInputs already ran). Prefer keeping SSR so this stays rare.
            input = document.createElement('input');
            input.type = 'hidden';
            input.dataset.videoPickerValue = '';
            input.name = this.settings.inputName;
            input.value = this.videoUrl ?? '';
            this.root.appendChild(input);
        }

        // Never rewrite `name` on an adopted SSR input — Craft already namespaced it.

        this.valueInput = input;
    }

    /**
     * Write the posted URL only when it changes. Programmatic paths (explorer /
     * remove) also fire a bubbling `input` so FormObserver re-serializes — property
     * writes alone do not update the `value` attribute MutationObserver watches.
     * Typing already emits composed `input` from pk-input; skip a second dispatch.
     */
    private setPostedUrl(url: string | null, options: { notifyForm?: boolean } = {}): void {
        const next = url ?? '';

        if (next !== (this.videoUrl ?? '')) {
            this.cancelVideoFetch();
        }

        this.videoUrl = next || null;

        if (this.urlInput.value !== next) {
            this.urlInput.value = next;
        }

        if (this.valueInput.value === next) {
            return;
        }

        this.valueInput.value = next;

        if (options.notifyForm) {
            this.valueInput.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    private bindEvents(): void {
        if (!this.allowUrlInput || this.readOnly) {
            return;
        }

        this.urlInput.addEventListener('input', () => {
            // Sync hidden before FormObserver’s delayed checkForm (100–1000ms).
            // Do not notifyForm — pk-input’s composed input already woke the observer.
            this.setPostedUrl(this.urlInput.value || null);
            this.scheduleVideoFetch();
        });

        // Commit incomplete typing: resolve once the URL is complete (or clear).
        this.urlInput.addEventListener('change', () => {
            this.commitVideoFetch();
        });
        this.urlInput.addEventListener('blur', () => {
            this.commitVideoFetch();
        });

        // Listen while capturing. pk-input treats Enter as an implicit submit of its form and stops the event at its
        // shadow input, so a bubbling listener never sees it in Craft's edit form or a slideout. Preventing the
        // default first also tells pk-input not to request that submit.
        this.urlInput.addEventListener('keydown', (event: Event) => {
            const { key, isComposing, keyCode } = event as KeyboardEvent;

            // Enter can also confirm an IME suggestion. Safari only marks that one with key code 229.
            if (key !== 'Enter' || isComposing || keyCode === 229) {
                return;
            }

            event.preventDefault();
            this.commitVideoFetch();
        }, { capture: true });
    }

    /**
     * While typing: only queue get-video when the URL matches a provider pattern.
     * Always keep the posted URL in sync so save works without a preview.
     */
    private scheduleVideoFetch(): void {
        const url = (this.urlInput.value || '').trim();

        if (!url) {
            this.debouncedFetchVideo.cancel();
            this.currentVideo = null;
            this.videoError = null;
            this.loadingVideo = false;
            this.syncPreview();
            return;
        }

        // Drop stale preview/errors while the typed URL no longer matches the resolved one.
        if (this.currentVideo?.url && this.currentVideo.url !== url) {
            this.currentVideo = null;
            this.videoError = null;
            this.syncPreview();
        }

        if (!isResolvableVideoUrl(url)) {
            this.debouncedFetchVideo.cancel();
            this.videoError = null;
            this.loadingVideo = false;
            this.syncPreview();
            return;
        }

        this.debouncedFetchVideo();
    }

    /** Blur / Enter — let the server resolve URLs from registered custom providers too. */
    private commitVideoFetch(): void {
        this.debouncedFetchVideo.cancel();
        const url = (this.urlInput.value || '').trim();

        if (!url) {
            this.currentVideo = null;
            this.videoError = null;
            this.loadingVideo = false;
            this.syncPreview();
            return;
        }

        if (!isResolvableVideoUrl(url) && !isHttpVideoUrl(url)) {
            this.videoError = null;
            this.syncPreview();
            return;
        }

        // Pressing a preview control blurs the input first. Looking up the same URL again would replace the card
        // under the pointer and lose the click.
        if (this.currentVideo && !this.loadingVideo && !this.collectErrors().length && url === this.resolvedUrl) {
            return;
        }

        this.fetchVideo();
    }

    private hasSources(): boolean {
        return (this.settings.sourceCount ?? 0) > 0;
    }

    // -------------------------------------------------------------------------
    // Preview card
    // -------------------------------------------------------------------------

    private collectErrors(): string[] {
        const all: string[] = [];

        if (this.videoError) {
            all.push(this.videoError);
        }

        if (this.currentVideo && isPlainObject(this.currentVideo.errors)) {
            Object.values(this.currentVideo.errors).forEach((errors) => {
                if (Array.isArray(errors)) {
                    errors.forEach((error) => all.push(String(error)));
                }
            });
        }

        return all;
    }

    private syncPreview(): void {
        this.previewHost.replaceChildren();
        this.refreshButton = null;
        this.syncBusyState();

        const errors = this.collectErrors();
        const hasPreview = !this.loadingVideo && errors.length === 0 && this.currentVideo && this.enablePreview;

        // Browse-only inputs cannot be emptied by typing. Keep a clear action
        // available when no preview card can supply its normal Remove button.
        if (!this.allowUrlInput && !this.readOnly && this.videoUrl && !hasPreview) {
            const remove = this.createRemoveButton();
            remove.textContent = Craft.t('video-picker', 'Remove');
            this.previewHost.appendChild(remove);
        }

        if (this.loadingVideo) {
            const loading = document.createElement('div');
            loading.className = 'vp-single-video-container';
            // The lookup's result is announced, so keep the spinner decorative.
            const spinner = document.createElement('pk-spinner');
            // BEFORE `.vp-loading` ::after is 1rem — kit `xs`. (`sm`/omit = 1.5rem, too large here.)
            spinner.setAttribute('size', 'xs');
            spinner.setAttribute('aria-hidden', 'true');
            loading.appendChild(spinner);
            this.previewHost.appendChild(loading);
            return;
        }

        if (errors.length) {
            const errWrap = document.createElement('div');
            errWrap.className = 'error vp-single-video-errors';
            errWrap.setAttribute('role', 'alert');

            for (const error of errors) {
                const row = document.createElement('div');
                // Provider errors are external input. Keep them as text even when the
                // upstream response body contains markup.
                row.textContent = error;
                errWrap.appendChild(row);
            }

            this.previewHost.appendChild(errWrap);
        }

        // Public video URLs resolve without a source, so only warn while there's no video to show. After a failed
        // lookup, the missing source is the likely reason.
        if (!this.hasSources() && (errors.length || !this.currentVideo)) {
            const warning = document.createElement('div');
            warning.className = 'vp-source-warning';
            warning.setAttribute('role', 'status');
            warning.innerHTML = `<span class="warning with-icon">${this.settings.sourceWarning ?? ''}</span>`;
            this.previewHost.appendChild(warning);
        }

        if (errors.length) {
            return;
        }

        if (!this.currentVideo || !this.enablePreview) {
            return;
        }

        const container = document.createElement('div');
        container.className = 'vp-single-video-container';

        const thumbWrap = document.createElement('div');
        thumbWrap.className = 'vp-single-video-thumb';
        thumbWrap.appendChild(
            createVideoThumb(this.currentVideo, {
                onPlay: () => this.openPreview(this.currentVideo!),
                playInTabOrder: true,
                showProviderIcon: this.showProviderIcon,
            }),
        );

        const meta = document.createElement('div');
        meta.className = 'vp-single-video-meta';

        const titleRow = document.createElement('div');
        titleRow.className = 'vp-single-video-title-row';

        const title = document.createElement('div');
        title.className = 'vp-single-video-title';
        const titleLink = document.createElement('a');
        titleLink.href = this.currentVideo.url ?? '#';
        titleLink.target = '_blank';
        titleLink.rel = 'noopener noreferrer';
        const titleText = this.currentVideo.title ?? '';
        titleLink.textContent = titleText;
        titleLink.setAttribute('aria-label', this.newTabLabel(titleText || Craft.t('video-picker', 'Video')));
        title.appendChild(titleLink);
        titleRow.appendChild(title);

        if (this.currentVideo.private) {
            const lock = document.createElement('span');
            lock.className = 'vp-single-video-private-icon';
            lock.setAttribute('aria-label', Craft.t('video-picker', 'Private'));
            lock.title = Craft.t('video-picker', 'Private');
            const lockGlyph = document.createElement('pk-icon');
            lockGlyph.setAttribute('icon', 'lock');
            lockGlyph.setAttribute('aria-hidden', 'true');
            lock.appendChild(lockGlyph);
            titleRow.appendChild(lock);
        }

        const details = document.createElement('div');
        details.className = 'vp-single-video-meta-details';

        // Several providers give the author's name but no page to link to.
        const { authorName, authorUrl } = this.currentVideo;
        let author: HTMLElement = document.createElement('span');
        if (authorName && authorUrl) {
            const authorLink = document.createElement('a');
            authorLink.href = authorUrl;
            authorLink.target = '_blank';
            authorLink.rel = 'noopener noreferrer';
            authorLink.setAttribute('aria-label', this.newTabLabel(authorName));
            author = authorLink;
        }
        author.className = 'vp-single-video-meta-author';
        author.textContent = authorName ?? '';

        const plays = document.createElement('span');
        plays.className = 'vp-single-video-meta-plays';
        plays.textContent = formatPlays(this.currentVideo.plays);

        const date = document.createElement('span');
        date.className = 'vp-single-video-meta-date';
        date.textContent = formatTimeAgo(this.currentVideo.date);

        // Any of these can be missing, so only separate the ones there are.
        [author, plays, date].filter((part) => part.textContent).forEach((part, index) => {
            if (index > 0) {
                details.append(document.createTextNode(' • '));
            }

            details.append(part);
        });

        const description = document.createElement('div');
        description.className = 'vp-single-video-meta-description';
        description.textContent = this.currentVideo.description ?? '';

        const buttons = document.createElement('div');
        buttons.className = 'vp-single-video-buttons';

        // Title already links to the video URL — this is the explicit open-on-provider control.
        const openLabel = this.currentVideo.providerName
            ? Craft.t('video-picker', 'Open on {provider}', { provider: this.currentVideo.providerName })
            : Craft.t('video-picker', 'Open video');
        const open = this.iconButton('arrow-up-right-from-square', openLabel);
        open.addEventListener('click', (event) => {
            event.preventDefault();
            if (this.currentVideo?.url) {
                window.open(this.currentVideo.url, '_blank', 'noopener,noreferrer');
            }
        });

        // BEFORE Rotate/Remove paths (registered as vp-refresh / vp-remove) — heavier
        // filled art than kit arrows-rotate / xmark; explorer still uses kit glyphs.
        const refresh = this.iconButton('vp-refresh', Craft.t('video-picker', 'Refresh'));
        refresh.addEventListener('click', (event) => {
            event.preventDefault();
            // The lookup replaces the card and this button with it, so give focus back once the card is rebuilt.
            this.fetchVideo(true, document.activeElement === refresh);
        });

        buttons.append(open);

        // Refresh and Remove are editing actions, so a read-only field only offers Open.
        if (!this.readOnly) {
            // Refresh looks the video up again, which needs Explore videos.
            if (this.allowLookup) {
                buttons.append(refresh);
                this.refreshButton = refresh;
            }

            buttons.append(this.createRemoveButton());
        }

        meta.append(titleRow, details);

        // A03: surface stale / unavailable after a failed revalidate (last snapshot still shown).
        const cacheStatus = this.currentVideo.cacheStatus;
        if (cacheStatus === 'stale' || cacheStatus === 'unavailable') {
            const notice = document.createElement('div');
            notice.className = 'vp-single-video-cache-status';
            notice.setAttribute('role', 'status');
            notice.textContent = cacheStatus === 'unavailable'
                ? Craft.t('video-picker', 'This video may be unavailable. Showing the last saved metadata.')
                : Craft.t('video-picker', 'Metadata may be out of date. Showing the last saved snapshot.');
            meta.appendChild(notice);
        }

        meta.append(description, buttons);
        container.append(thumbWrap, meta);
        this.previewHost.appendChild(container);
    }

    // -------------------------------------------------------------------------
    // Actions
    // -------------------------------------------------------------------------

    // Icon-only square control. `transparent` keeps rest state empty and uses the
    // kit’s regular slate hover fill (`variant="none"` opts out of hover entirely).
    private iconButton(iconName: string, label: string): HTMLElement {
        const button = document.createElement('pk-button');
        button.setAttribute('variant', 'transparent');
        button.setAttribute('size', 'sm');
        button.setAttribute('title', label);
        button.setAttribute('aria-label', label);

        const glyph = document.createElement('pk-icon');
        glyph.setAttribute('slot', 'start');
        glyph.setAttribute('icon', iconName);
        button.appendChild(glyph);

        return button;
    }

    /** Visible link text plus an AT cue that target=_blank opens a new tab (A14). */
    private newTabLabel(label: string): string {
        return Craft.t('video-picker', '{label} (opens in a new tab)', { label });
    }

    private createRemoveButton(): HTMLElement {
        const remove = this.iconButton('vp-remove', Craft.t('video-picker', 'Remove'));
        remove.addEventListener('click', (event) => {
            event.preventDefault();
            const hadFocus = document.activeElement === remove;
            this.removeVideo();

            // Removing the video removes this button too, so keep keyboard focus in the field.
            if (hadFocus) {
                this.focusControl(this.fieldStartControl());
            }
        });

        return remove;
    }

    /** The URL box, or Browse videos… when the field only browses. */
    private fieldStartControl(): HTMLElement | null {
        return this.allowUrlInput && !this.readOnly ? this.urlInput : this.browseButton;
    }

    /**
     * Focus a control after the preview was rebuilt under the focused one. Plugin Kit controls render after they
     * connect, so wait for that, and leave focus alone if the editor has moved on meanwhile.
     */
    private focusControl(control: HTMLElement | null, options: FocusOptions = {}): void {
        if (!control) {
            return;
        }

        const rendered = (control as HTMLElement & { updateComplete?: Promise<unknown> }).updateComplete;

        void Promise.resolve(rendered).then(() => {
            const active = document.activeElement;

            if (control.isConnected && (!active || active === document.body)) {
                control.focus(options);
            }
        });
    }

    private removeVideo(): void {
        this.cancelVideoFetch();
        this.currentVideo = null;
        this.videoError = null;
        this.setPostedUrl(null, { notifyForm: true });
        this.syncPreview();
    }

    /** Params that bind AJAX to element canView + layout membership. */
    private elementContextParams(): Record<string, number> {
        const params: Record<string, number> = {};

        if (this.settings.elementId) {
            params.elementId = this.settings.elementId;
        }

        if (this.settings.siteId) {
            params.siteId = this.settings.siteId;
        }

        return params;
    }

    private openExplorer(): void {
        if (this.explorerOpen || !this.enableExplorer) {
            return;
        }

        this.explorerOpen = true;

        new ExplorerDialog({
            mount: this.root,
            fieldId: this.settings.fieldId,
            elementId: this.settings.elementId,
            siteId: this.settings.siteId,
            allowSearch: this.allowSearch,
            devMode: this.settings.devMode,
            video: this.currentVideo,
            onSelect: (video) => {
                this.cancelVideoFetch();
                this.currentVideo = video;
                this.resolvedUrl = video.url ?? null;
                this.videoError = null;
                this.setPostedUrl(video.url ?? null, { notifyForm: true });
                if (this.urlInput) {
                    this.urlInput.value = video.url ?? '';
                }
                this.syncPreview();
            },
            // Show Preview off also turns off previews in the explorer, so don't offer them there.
            onPlay: this.enablePreview ? (video, onClosed) => this.openPreview(video, onClosed) : undefined,
            onClosed: () => {
                this.explorerOpen = false;
            },
        }).open();
    }

    private openPreview(video: VideoData, onClosed?: () => void): void {
        if (this.previewOpen || !this.enablePreview) {
            return;
        }

        this.previewOpen = true;

        new PreviewDialog({
            mount: this.root,
            video,
            onClosed: () => {
                this.previewOpen = false;
                onClosed?.();
            },
        }).open();
    }

    private fetchVideo(refresh = false, keepFocus = false): void {
        // Without Explore videos the request is refused. A pasted URL still resolves on save.
        if (!this.allowLookup) {
            return;
        }

        const requestedUrl = (this.videoUrl || '').trim();

        // Typing only debounces known patterns; an explicit commit can resolve any
        // HTTP URL through the server's configured providers. Refresh is always allowed.
        if (!refresh && requestedUrl && !isResolvableVideoUrl(requestedUrl) && !isHttpVideoUrl(requestedUrl)) {
            return;
        }

        this.cancelVideoFetch();
        const requestVersion = this.requestVersion;
        this.loadingVideo = true;
        this.currentVideo = null;
        this.videoError = null;
        this.syncPreview();

        if (!requestedUrl) {
            this.loadingVideo = false;
            this.syncPreview();
            return;
        }

        const data: Record<string, unknown> = {
            url: requestedUrl,
            fieldId: this.settings.fieldId,
            ...this.elementContextParams(),
        };

        if (refresh) {
            data.refresh = true;
        }

        Craft.sendActionRequest('POST', 'video-picker/videos/get-video', { data })
            .then((response: { data: VideoData & { error?: string } }) => {
                // A later lookup or selection owns the result, even for the same URL.
                if (this.requestVersion !== requestVersion) {
                    return;
                }

                if (response.data.error) {
                    this.videoError = response.data.error;
                } else {
                    this.currentVideo = response.data;
                    this.resolvedUrl = requestedUrl;
                    this.liveRegion.textContent = Craft.t('video-picker', 'Video found: {title}', {
                        title: response.data.title?.trim() || requestedUrl,
                    });
                }
            })
            .catch((error: unknown) => {
                if (this.requestVersion !== requestVersion) {
                    return;
                }

                this.videoError = formatErrorText(error);
            })
            .finally(() => {
                if (this.requestVersion !== requestVersion) {
                    return;
                }

                this.loadingVideo = false;
                this.syncPreview();

                // Refresh had focus. Return it to the new card's Refresh, or to the field when no card came back.
                if (keepFocus) {
                    // The editor may have scrolled on during a slow lookup, so don't pull the page back to the field.
                    this.focusControl(this.refreshButton ?? this.fieldStartControl(), { preventScroll: true });
                }
            });
    }

    private cancelVideoFetch(): void {
        this.debouncedFetchVideo.cancel();
        this.requestVersion++;
        this.loadingVideo = false;
        // It names a video that's no longer selected, or one being looked up again, which is a change to announce.
        this.liveRegion.textContent = '';
    }
}
