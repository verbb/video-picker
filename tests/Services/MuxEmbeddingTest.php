<?php

declare(strict_types=1);

use verbb\videopicker\sources\Mux;

it('uses the Mux player start time parameter', function() {
    $source = new Mux(['handle' => 'mux']);
    parse_str(parse_url($source->getEmbedUrl('video-id', ['start' => 12]), PHP_URL_QUERY) ?? '', $query);
    expect($query['start-time'] ?? null)->toBe('12')->and($query)->not->toHaveKey('start');
    expect($source->getEmbedHtml('video-id', ['start' => 0]))->toContain('start-time=0');
});

it('hides Mux player controls with the value the player accepts', function() {
    $source = new Mux(['handle' => 'mux']);

    // player.mux.com treats any present boolean other than `false` as on, so `controls=0` leaves them visible.
    parse_str(parse_url($source->getEmbedUrl('video-id', ['controls' => false]), PHP_URL_QUERY) ?? '', $query);
    expect($query['controls'] ?? null)->toBe('false');

    parse_str(parse_url($source->getEmbedUrl('video-id', ['controls' => false, 'autoplay' => true, 'muted' => true, 'loop' => true]), PHP_URL_QUERY) ?? '', $query);
    expect($query)->toMatchArray(['controls' => 'false', 'autoplay' => '1', 'muted' => '1', 'loop' => '1']);

    expect($source->getEmbedUrl('video-id', ['controls' => true]))->not->toContain('controls');
});
