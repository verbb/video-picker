<?php

declare(strict_types=1);

use verbb\videopicker\models\Video;
use verbb\videopicker\sources\BunnyStream;

class BunnyVideoSizeSource extends BunnyStream
{
    public array $response = [];

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        return $this->response;
    }
}

it('leaves out the size of a Bunny Stream video that hasn’t been measured yet', function(array $size, ?int $width, ?int $height) {
    $data = $size + ['guid' => '11111111-2222-3333-4444-555555555555', 'videoLibraryId' => 111, 'title' => 'New upload', 'status' => 2];
    $source = new BunnyVideoSizeSource(['handle' => 'bunnySize' . bin2hex(random_bytes(4)), 'libraryId' => '111']);

    // A single lookup, Browse videos and the saved copy all have to agree.
    $source->response = $data;
    $single = $source->getVideoById($data['guid']);
    $source->response = ['items' => [$data], 'totalItems' => 1];
    $listed = $source->getVideos('videos')['videos'][0];
    $saved = new Video(json_decode($single->serializeData(), true));

    foreach ([$single, $listed, $saved] as $video) {
        expect([$video->width, $video->height])->toBe([$width, $height]);
    }
})->with([
    'still processing' => [['width' => 0, 'height' => 0], null, null],
    'finished' => [['width' => 1080, 'height' => 1920], 1080, 1920],
    'missing' => [[], null, null],
]);
