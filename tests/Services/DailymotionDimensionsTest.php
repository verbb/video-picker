<?php

declare(strict_types=1);

use verbb\videopicker\sources\Dailymotion;

/**
 * A Dailymotion source whose API returns the given `source` and `thumbnail` objects.
 */
function dailymotionDimensionsSource(array $sourceData, array $thumbnail): Dailymotion
{
    $source = new class(['handle' => 'dailymotionDimensions' . bin2hex(random_bytes(4))]) extends Dailymotion {
        public array $sourceData = [];
        public array $thumbnail = [];

        public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
        {
            return [
                'video_id' => 'x8abc12',
                'title' => 'Dimensions fixture',
                'created_at' => '2025-01-02T03:04:05+00:00',
                'source' => $this->sourceData,
                'thumbnail' => $this->thumbnail,
                'visibility' => 'public',
                'video_url' => 'https://www.dailymotion.com/video/x8abc12',
            ];
        }
    };

    $source->sourceData = $sourceData;
    $source->thumbnail = $thumbnail;
    $source->clearLocalCache();

    return $source;
}

it('reads Dailymotion video dimensions onto the video, not its thumbnail', function(array $sourceData, array $thumbnail, ?int $width, ?int $height, string $thumbnailUrl) {
    $video = dailymotionDimensionsSource($sourceData, $thumbnail)->getVideoById('x8abc12');

    expect($video->width)->toBe($width)
        ->and($video->height)->toBe($height)
        ->and($video->thumbnails)->toBe([['url' => $thumbnailUrl, 'width' => null, 'height' => null]]);
})->with([
    'landscape' => [['duration' => 125, 'width' => 1920, 'height' => 1080], ['h720_url' => 'https://s1.example.com/x720', 'h480_url' => 'https://s1.example.com/x480'], 1920, 1080, 'https://s1.example.com/x720'],
    'vertical' => [['duration' => 30, 'width' => 1080, 'height' => 1920], ['h720_url' => 'https://s1.example.com/x720'], 1080, 1920, 'https://s1.example.com/x720'],
    'only 480 thumbnail' => [['width' => '1280', 'height' => '720'], ['h480_url' => 'https://s1.example.com/x480'], 1280, 720, 'https://s1.example.com/x480'],
    'no dimensions' => [['duration' => 10], ['h720_url' => 'https://s1.example.com/x720'], null, null, 'https://s1.example.com/x720'],
]);
