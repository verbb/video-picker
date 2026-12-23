import { afterEach, expect, it, vi } from 'vitest';
import { PreviewDialog } from '../preview/PreviewDialog.js';

afterEach(() => vi.unstubAllGlobals());

const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

/** Open a preview in a field, over Browse videos when `explorer` is given. `opened()` finishes the dialog's own update. */
function openPreview(explorer: { inert: boolean } | null) {
    vi.stubGlobal('requestAnimationFrame', (callback: () => void) => callback());
    vi.stubGlobal('window', { setTimeout: vi.fn() });
    const field = { querySelector: (selector: string) => (explorer && selector === '.vp-explorer-dialog' ? { shadowRoot: { querySelector: () => explorer } } : null) };
    let opened!: () => void;
    let updateComplete: Promise<void> | undefined;
    const dialog = {
        parentElement: field, remove: vi.fn(),
        // Plugin Kit's elements start an update when a property is set, and this one opens during it.
        set open(_value: boolean) { updateComplete = new Promise((resolve) => { opened = resolve; }); },
        get updateComplete() { return updateComplete; },
    };
    const preview = Object.assign(Object.create(PreviewDialog.prototype), { dialog, closed: false, onClosed: vi.fn(), accessibleName: 'Video' });
    preview.open();
    return { preview, opened: async () => { opened(); await settle(); } };
}

it('makes Browse videos inert once a preview has opened over it, until it closes', async () => {
    const explorer = { inert: false };
    for (let i = 0; i < 2; i++) {
        const { preview, opened } = openPreview(explorer);
        await settle();
        // Any earlier, and the preview couldn't note the focused video to go back to.
        expect(explorer.inert).toBe(false);
        await opened();
        expect(explorer.inert).toBe(true);
        // Focus goes back once the preview reports that it closed, so it has to be off by then.
        preview.onClosed = vi.fn(() => expect(explorer.inert).toBe(false));
        preview.finishClose();
        expect(preview.onClosed).toHaveBeenCalledOnce();
    }
});

it('leaves Browse videos usable when the preview closes before it has opened', async () => {
    const explorer = { inert: false };
    const { preview, opened } = openPreview(explorer);
    preview.finishClose();
    await opened();
    expect(explorer.inert).toBe(false);
});

it('previews the field’s own video with no dialog behind', async () => {
    const { preview, opened } = openPreview(null);
    await opened();
    expect(() => preview.finishClose()).not.toThrow();
});
