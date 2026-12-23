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
