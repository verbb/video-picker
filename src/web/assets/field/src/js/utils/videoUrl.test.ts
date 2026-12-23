import { describe, expect, it } from 'vitest';

import { isHttpVideoUrl, isResolvableVideoUrl } from './videoUrl.js';

describe('isResolvableVideoUrl', () => {
    it.each([
        'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'https://www.youtube.com/live/dQw4w9WgXcQ?si=abc',
        'https://www.youtube.com/watch?time_continue=12&v=dQw4w9WgXcQ',
        'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
        'https://vimeo.com/123456789',
        'https://vimeo.com/showcase/1234567/video/123456789',
        'https://dai.ly/x8abc12',
        'https://www.dailymotion.com/embed/video/x8abc12',
        'https://geo.dailymotion.com/player.html?video=x8abc12',
        'https://geo.dailymotion.com/player/xa1b2.html?mute=true&video=x8abc12',
        'https://www.youtube.com/embed/videoseries1',
        'https://player.mux.com/abc123',
        'https://player.mux.com/watch/abc123',
        'https://player.mux.com/watch/abc123?title=0',
        'https://stream.mux.com/abc123.m3u8',
        'https://fast.wistia.net/embed/iframe/abc123',
        'https://videodelivery.net/0123456789abcdef0123456789abcdef',
        'https://player.mediadelivery.net/embed/1/123e4567-e89b-12d3-a456-426614174000',
        'https://player.mediadelivery.net/play/1/123e4567-e89b-12d3-a456-426614174000',
        'https://iframe.mediadelivery.net/play/1/123e4567-e89b-12d3-a456-426614174000',
        'https://sproutvideo.com/videos/abc123',
    ])('accepts a complete supported provider URL: %s', (url) => {
        expect(isResolvableVideoUrl(url)).toBe(true);
    });

    it.each([
        '',
        'https://www.youtube.com/watch?v=short',
        'https://example.com/video/123',
        'https://www.youtube.com/embed/videoseries?list=PL123',
        'https://www.youtube.com/embed/live_stream?channel=UC123',
        'https://geo.dailymotion.com/player.html?playlist=x8abc12',
        'https://player.mux.com/watch',
        'https://player.mux.com/watch/',
        'https://player.mux.com/watch?title=0',
        'javascript:alert(1)',
    ])('does not resolve incomplete or unsupported input: %s', (url) => {
        expect(isResolvableVideoUrl(url)).toBe(false);
    });

    it.each([
        'https://vimeo.com/2020films/our-story',
        'https://vimeo.com/1stavemachine/reel-2024',
    ])('does not read a Vimeo custom URL as a video ID: %s', (url) => {
        expect(isResolvableVideoUrl(url)).toBe(false);
    });

    it.each([
        'https://vimeo.com/76979871/913062c8ff',
        'https://vimeo.com/76979871?share=copy',
        'https://player.vimeo.com/video/76979871',
    ])('accepts Vimeo ID URLs with a hash, query or player path: %s', (url) => {
        expect(isResolvableVideoUrl(url)).toBe(true);
    });
});

describe('isHttpVideoUrl', () => {
    it.each([
        'https://vimeo.com/acme/promo',
        'http://videos.example.com/watch/1',
        'vimeo.com/acme/promo',
        'www.tiktok.com/@user/video/7300000000000000001',
        'videos.example.com:8443/watch/1',
    ])('accepts a URL with or without its scheme: %s', (url) => {
        expect(isHttpVideoUrl(url)).toBe(true);
    });

    // The field refuses to save these, so a lookup would only show a preview that can't be kept.
    it.each([
        'not a video',
        'vimeo.com/acme/promo and more text',
        'My video vimeo.com/acme/promo',
        '//www.youtube.com/embed/dQw4w9WgXcQ',
        '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>',
        'javascript:alert(1)',
        'localhost/video',
    ])('refuses other text: %s', (url) => {
        expect(isHttpVideoUrl(url)).toBe(false);
    });
});
