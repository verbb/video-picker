import { afterEach, expect, it, vi } from 'vitest';
import { confirmDisconnect } from './confirmDisconnect.js';

afterEach(() => vi.unstubAllGlobals());

const click = ({ connected = true, onButton = true, answer = false } = {}) => {
    const confirm = vi.fn(() => answer);
    vi.stubGlobal('window', { confirm });
    const root = { addEventListener: vi.fn() };
    confirmDisconnect(root);
    const [type, handler, capture] = root.addEventListener.mock.calls[0];
    expect([type, capture]).toEqual(['click', true]);

    const row = { dataset: { confirmDisconnect: 'Sure?' } };
    const closest = (selector) => {
        if (selector === '.pk-connect__action') {
            return onButton ? {} : null;
        }

        return connected && selector === 'pk-connect-oauth[connected][data-confirm-disconnect]' ? row : null;
    };
    const event = { target: { closest }, preventDefault: vi.fn(), stopImmediatePropagation: vi.fn() };
    handler(event);

    return { confirm, stopped: event.stopImmediatePropagation.mock.calls.length > 0 };
};

it('stops Disconnect when the message is declined', () => {
    const { confirm, stopped } = click();
    expect(confirm).toHaveBeenCalledWith('Sure?');
    expect(stopped).toBe(true);
});

it('lets Disconnect through when the message is accepted', () => {
    expect(click({ answer: true }).stopped).toBe(false);
});

it('doesn’t ask before Connect or for clicks beside the button', () => {
    for (const result of [click({ connected: false }), click({ onButton: false })]) {
        expect(result.confirm).not.toHaveBeenCalled();
        expect(result.stopped).toBe(false);
    }
});
