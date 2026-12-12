import { afterEach, expect, it, vi } from 'vitest';
import { forwardLightswitchChanges } from './lightswitchChanges.js';

afterEach(() => vi.unstubAllGlobals());

it('passes a lightswitch change on to its hidden input as a native input event', () => {
    vi.stubGlobal('document', {});
    const on = vi.fn();
    const $ = vi.fn(() => ({ on }));
    forwardLightswitchChanges($);

    expect($).toHaveBeenCalledWith(document);
    const [type, selector, handler] = on.mock.calls[0];
    expect([type, selector]).toEqual(['change', '.lightswitch']);

    const input = { dispatchEvent: vi.fn() };
    handler({ currentTarget: { querySelector: (query) => (query === 'input' ? input : null) } });
    expect(input.dispatchEvent).toHaveBeenCalledOnce();
    const [event] = input.dispatchEvent.mock.calls[0];
    expect(event.type).toBe('input');
    expect(event.bubbles).toBe(false);
});

it('does nothing without jQuery', () => {
    expect(() => forwardLightswitchChanges(undefined)).not.toThrow();
});
