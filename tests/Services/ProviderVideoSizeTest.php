<?php

declare(strict_types=1);

use verbb\videopicker\sources\CloudflareStream;
use verbb\videopicker\sources\Mux;

it('reads a Cloudflare Stream video’s size', function(array $data, ?int $width, ?int $height) {
    $parser = new ReflectionMethod(CloudflareStream::class, '_parseVideo');
    $video = $parser->invoke(new CloudflareStream(['handle' => 'cloudflare']), $data + ['uid' => '0123456789abcdef0123456789abcdef', 'creator' => 'fixture']);

    expect([$video->width, $video->height])->toBe([$width, $height]);
})->with([
    'portrait' => [['input' => ['width' => 1080, 'height' => 1920]], 1080, 1920],
    // Stream reports -1 while a video is still uploading or processing.
    'still processing' => [['input' => ['width' => -1, 'height' => -1]], null, null],
    'missing' => [[], null, null],
]);

it('reads a Mux video’s size from its video track', function(array $data, ?int $width, ?int $height) {
    $parser = new ReflectionMethod(Mux::class, '_parseAsset');
    $video = $parser->invoke(new Mux(['handle' => 'mux']), $data + ['id' => 'asset', 'meta' => ['creator_id' => 'fixture']], 'playback');

    expect([$video->width, $video->height])->toBe([$width, $height]);
})->with([
    'portrait, after an audio track' => [['tracks' => [['type' => 'audio', 'max_channels' => 2], ['type' => 'video', 'max_width' => 1080, 'max_height' => 1920]]], 1080, 1920],
    'audio only' => [['tracks' => [['type' => 'audio', 'max_channels' => 2]]], null, null],
    'still preparing' => [['status' => 'preparing'], null, null],
    'size not known yet' => [['tracks' => [['type' => 'video']]], null, null],
]);
