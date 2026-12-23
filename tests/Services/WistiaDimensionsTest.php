<?php

declare(strict_types=1);

use verbb\videopicker\sources\Wistia;

it('uses the size of the original file for a Wistia video', function(array $media, ?int $width, ?int $height) {
    $media += ['hashed_id' => 'abc123def4', 'name' => 'Promo', 'type' => 'Video', 'duration' => 61.2, 'thumbnail' => ['url' => 'https://example.test/t.jpg', 'width' => 200, 'height' => 120]];
    $source = new class(['handle' => 'wistia']) extends Wistia {
        public static array $media = [];

        public function cachedRequest(string $method = 'GET', string $uri = '', array $options = [])
        {
            return match ($uri) {
                'medias/abc123def4.json' => self::$media,
                'medias.json' => [self::$media],
                default => [],
            };
        }
    };
    $source::$media = $media;

    foreach ([$source->getVideoById('abc123def4'), $source->getVideos('medias', [], 6)['videos'][0]] as $video) {
        expect([$video->width, $video->height])->toBe([$width, $height]);
    }
})->with([
    'original file' => [['assets' => [
        ['type' => 'StillImageFile', 'width' => 640, 'height' => 360],
        ['type' => 'IphoneVideoFile', 'width' => 360, 'height' => 640],
        ['type' => 'OriginalFile', 'width' => 1080, 'height' => 1920],
    ]], 1080, 1920],
    'only other files' => [['assets' => [['type' => 'IphoneVideoFile', 'width' => 360, 'height' => 640]]], null, null],
    'audio' => [['type' => 'Audio', 'assets' => [
        ['type' => 'OriginalFile', 'width' => 0, 'height' => 0],
        ['type' => 'StillImageFile', 'width' => 640, 'height' => 360],
    ]], null, null],
    'no files' => [[], null, null],
    'size on the media itself' => [['width' => 1280, 'height' => 720, 'assets' => [['type' => 'OriginalFile', 'width' => 1080, 'height' => 1920]]], 1280, 720],
]);
