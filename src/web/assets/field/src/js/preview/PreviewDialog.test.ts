import { afterEach, expect, it, vi } from 'vitest';
import { PreviewDialog } from './PreviewDialog.js';

afterEach(() => vi.unstubAllGlobals());

it('is removed before a timeout set by its close callback runs', async () => {
    vi.stubGlobal('window', { setTimeout });
    const order: string[] = [];
    const preview = Object.assign(Object.create(PreviewDialog.prototype), {
        closed: false,
        dialog: { remove: () => order.push('removed') },
        // The explorer checks focus like this, and focus only leaves the preview once it's removed.
        onClosed: () => setTimeout(() => order.push('focus checked'), 0),
    });
    preview.finishClose();
    await new Promise((resolve) => setTimeout(resolve, 5));
    expect(order).toEqual(['removed', 'focus checked']);
});

it('closes from its close button', () => {
    const element = (tag: string): any => {
        const el: any = {
            tag, children: [], attributes: {}, listeners: {}, classList: { add: vi.fn() },
            setAttribute: (name: string, value: string) => { el.attributes[name] = value; },
            appendChild: (child: unknown) => el.children.push(child),
            addEventListener: (type: string, listener: unknown) => { el.listeners[type] = listener; },
        };
        return el;
    };
    vi.stubGlobal('Craft', { t: (_category: string, message: string) => message });
    vi.stubGlobal('document', { createElement: element });
    const mount = element('div');
    new PreviewDialog({ mount, video: { title: 'Product tour', embedHtml: '<iframe></iframe>' }, onClosed: vi.fn() } as any);

    const [dialog] = mount.children;
    const close = dialog.children[0].children.find((child: any) => child.className === 'vp-preview-close');
    expect(close.attributes['aria-label']).toBe('Close');
    dialog.open = true;
    close.listeners.click({ preventDefault: vi.fn() });
    expect(dialog.open).toBe(false);
});
