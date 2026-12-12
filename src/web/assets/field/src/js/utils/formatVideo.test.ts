import { afterEach, expect, it, vi } from 'vitest';

import { formatPlays } from './formatVideo.js';

afterEach(() => vi.unstubAllGlobals());

it('shows no play count when the provider reports none', () => {
    vi.stubGlobal('Craft', { t: (_category: string, message: string, params: { num: string }) => message.replace('{num}', params.num) });

    expect(formatPlays(null)).toBe('');
    expect(formatPlays(undefined)).toBe('');
    expect(formatPlays(0)).toBe('0 plays');
    expect(formatPlays(1234)).toBe('1.2K plays');
});
