import { afterEach, expect, it, vi } from 'vitest';

import { formatPlays } from './formatVideo.js';

afterEach(() => vi.unstubAllGlobals());

function stubCraft(locale = 'en-US', messages?: Record<string, string>) {
    vi.stubGlobal('Craft', {
        // Craft only registers the messages a site has translated.
        translations: messages ? { 'video-picker': messages } : {},
        t: (_category: string, message: string, params: { num: string }) => (messages?.[message] ?? message).replace('{num}', params.num),
        // Craft's takes a d3 format. These two are the only ones play counts use.
        formatNumber: (num: number, format: ',.0f' | ',.1f') => num.toLocaleString(locale, { minimumFractionDigits: format === ',.1f' ? 1 : 0, maximumFractionDigits: format === ',.1f' ? 1 : 0 }),
    });
}

it('shows no play count when the provider reports none', () => {
    stubCraft();

    expect(formatPlays(null)).toBe('');
    expect(formatPlays(undefined)).toBe('');
    expect(formatPlays(0)).toBe('0 plays');
    expect(formatPlays(1234)).toBe('1.2K plays');
});

it.each([
    [1, '1 play'],
    [2, '2 plays'],
    [999, '999 plays'],
    [1_000, '1K plays'],
    [999_949, '999.9K plays'],
    [999_950, '1M plays'],
    [999_999, '1M plays'],
    [1_500_000, '1.5M plays'],
    [999_949_999, '999.9M plays'],
    [999_950_000, '1B plays'],
    [2_500_000_000, '2.5B plays'],
])('shows %i plays as “%s”', (plays, text) => {
    stubCraft();

    expect(formatPlays(plays)).toBe(text);
});

it('uses the decimal separator of the user’s formatting locale', () => {
    stubCraft('de');

    expect(formatPlays(1500)).toBe('1,5K plays');
    expect(formatPlays(2000)).toBe('2K plays');
});

it.each<{ translated: string; messages: Record<string, string>; one: string }>([
    { translated: 'only “{num} plays”', messages: { '{num} plays': '{num} Wiedergaben' }, one: '1 Wiedergaben' },
    { translated: 'both messages', messages: { '{num} plays': '{num} Wiedergaben', '{num} play': '{num} Wiedergabe' }, one: '1 Wiedergabe' },
    { translated: 'only “{num} play”', messages: { '{num} play': '{num} Wiedergabe' }, one: '1 Wiedergabe' },
    { translated: 'other messages', messages: { 'Remove': 'Entfernen' }, one: '1 play' },
])('keeps a site’s own wording for one play ($translated)', ({ messages, one }) => {
    stubCraft('de', messages);

    expect(formatPlays(1)).toBe(one);
});
