import { afterEach, expect, it, vi } from 'vitest';
import { ExplorerDialog } from '../explorer/ExplorerDialog.js';
import { PreviewDialog } from '../preview/PreviewDialog.js';
import { addDialogUiLayer } from './craftUiLayer.js';

function stubGarnish() {
    const manager = { addLayer: vi.fn(), registerShortcut: vi.fn(), removeLayer: vi.fn() };
    vi.stubGlobal('Garnish', { ESC_KEY: 27, uiLayerManager: manager });
    return manager;
}

type Layer = { container: unknown; bubble: boolean; shortcuts: Map<string, () => void> };

/**
 * A small stand-in for Garnish's UI layer stack. A shortcut runs on the top layer that has it, and only passes down
 * from a layer added with `bubble`. Craft pops the top layer when a slideout closes.
 */
function stubLayerStack() {
    const layers: Layer[] = [{ container: 'page', bubble: false, shortcuts: new Map() }];
    const manager = {
        layers,
        addLayer: (container: unknown, options: { bubble?: boolean } = {}) => {
            layers.push({ container, bubble: Boolean(options.bubble), shortcuts: new Map() });
        },
        registerShortcut: (key: string | number, callback: () => void) => {
            layers[layers.length - 1].shortcuts.set(String(key), callback);
        },
        removeLayer: (container?: unknown) => {
            const index = container === undefined ? layers.length - 1 : layers.findIndex((layer) => layer.container === container);

            if (index > 0) {
                layers.splice(index, 1);
            }
        },
        trigger: (key: string | number) => {
            for (let i = layers.length - 1; i >= 0; i--) {
                const callback = layers[i].shortcuts.get(String(key));

                if (callback) {
                    callback();
                    return;
                }

                if (!layers[i].bubble) {
                    return;
                }
            }
        },
    };
    vi.stubGlobal('Garnish', { ESC_KEY: 27, uiLayerManager: manager });
    return manager;
}

afterEach(() => vi.unstubAllGlobals());

it('gives an open dialog its own Craft UI layer that keeps Escape from the layers below', () => {
    const manager = stubGarnish();
    const dialog = {} as HTMLElement;
    const remove = addDialogUiLayer(dialog);

    // No `bubble` option, as with Craft's own modals.
    expect(manager.addLayer.mock.calls).toEqual([[dialog]]);
    const [key, callback] = manager.registerShortcut.mock.calls[0];
    expect(key).toBe(27);
    expect(callback()).toBeUndefined();

    remove();
    remove();
    expect(manager.removeLayer).toHaveBeenCalledOnce();
    expect(manager.removeLayer).toHaveBeenCalledWith(dialog);
});

it('keeps Ctrl/Cmd+S from saving and closing a slideout under an open dialog', () => {
    const manager = stubLayerStack();
    const save = vi.fn(() => manager.removeLayer());
    const closeSlideout = vi.fn();
    manager.addLayer('slideout');
    manager.registerShortcut('ctrl+s', save);
    manager.registerShortcut(27, closeSlideout);

    const dialog = {} as HTMLElement;
    const remove = addDialogUiLayer(dialog);
    manager.trigger('ctrl+s');
    manager.trigger(27);
    expect(save).not.toHaveBeenCalled();
    expect(closeSlideout).not.toHaveBeenCalled();

    // Once the dialog closes, the slideout's shortcuts work again and its close pops its own layer.
    remove();
    manager.trigger('ctrl+s');
    expect(save).toHaveBeenCalledOnce();
    expect(manager.layers.map((layer) => layer.container)).toEqual(['page']);
});

it('does nothing outside the control panel', () => {
    expect(() => addDialogUiLayer({} as HTMLElement)()).not.toThrow();
});

it.each([
    ['explorer', ExplorerDialog, { render: vi.fn(), fetchSources: vi.fn(), invalidateRequests: vi.fn(), options: { onClosed: vi.fn() } }],
    ['preview', PreviewDialog, { onClosed: vi.fn(), accessibleName: 'Video' }],
])('holds the layer while the %s dialog is open', (_name, Dialog, state) => {
    const manager = stubGarnish();
    vi.stubGlobal('requestAnimationFrame', (callback: () => void) => callback());
    vi.stubGlobal('window', { setTimeout: vi.fn() });
    const element = { open: false, remove: vi.fn() };
    const dialog = Object.assign(Object.create(Dialog.prototype), state, { dialog: element, closed: false, removeUiLayer: null });

    dialog.open();
    expect(element.open).toBe(true);
    expect(manager.addLayer.mock.calls).toEqual([[element]]);

    dialog.finishClose();
    expect(manager.removeLayer).toHaveBeenCalledWith(element);
});
