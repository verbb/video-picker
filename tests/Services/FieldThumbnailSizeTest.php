<?php

declare(strict_types=1);

use craft\elements\Entry;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;

/** The srcset candidates in thumbnail markup, as URL => width descriptor. */
function fieldThumbnailSrcset(string $html): array
{
    preg_match('/data-srcset="([^"]*)"/', $html, $matches);
    $candidates = [];

    foreach (array_filter(explode(', ', html_entity_decode($matches[1] ?? ''))) as $candidate) {
        [$url, $width] = explode(' ', $candidate);
        $candidates[$url] = $width;
    }

    return $candidates;
}

function fieldThumbnailSizes(string $base, array $widths): array
{
    return array_map(static fn(array $size) => [
        'url' => $base . $size[0] . '.jpg', 'width' => $size[0], 'height' => $size[1],
    ], $widths);
}

$youTube = fieldThumbnailSizes('https://i.ytimg.com/vi/dQw4w9WgXcQ/', [[120, 90], [320, 180], [480, 360], [640, 480], [1280, 720]]);
$vimeo = fieldThumbnailSizes('https://i.vimeocdn.com/video/1-', [[100, 75], [200, 150], [295, 166], [640, 360], [960, 540], [1280, 720], [1920, 1080]]);

it('uses the smallest stored thumbnail that covers the size Craft asks for, and its 2x', function(array $thumbnails, int $size, array $expected) {
    $field = new VideoPickerField(['name' => 'Thumbnail size', 'handle' => 'thumbnailSize']);
    $html = $field->getThumbHtml(new Video(['thumbnails' => $thumbnails]), new Entry(), $size);

    expect(fieldThumbnailSrcset($html))->toBe($expected)
        ->and($html)->toContain(sprintf('calc(%srem/16)', $size));
})->with([
    // Chips in table views and relation fields.
    'YouTube chip' => [$youTube, 30, ['https://i.ytimg.com/vi/dQw4w9WgXcQ/120.jpg' => '30w']],
    'Vimeo chip' => [$vimeo, 30, ['https://i.vimeocdn.com/video/1-100.jpg' => '30w']],
    // Cards.
    'YouTube card' => [$youTube, 120, [
        'https://i.ytimg.com/vi/dQw4w9WgXcQ/120.jpg' => '120w',
        'https://i.ytimg.com/vi/dQw4w9WgXcQ/320.jpg' => '240w',
    ]],
    'Vimeo card' => [$vimeo, 120, [
        'https://i.vimeocdn.com/video/1-200.jpg' => '120w',
        'https://i.vimeocdn.com/video/1-295.jpg' => '240w',
    ]],
    // Providers and generic embeds with one thumbnail keep a single candidate.
    'single thumbnail' => [[['url' => 'https://example.com/thumb.jpg', 'width' => 640, 'height' => 360]], 120, ['https://example.com/thumb.jpg' => '120w']],
    'thumbnail without a width' => [[['url' => 'https://example.com/thumb.jpg']], 30, ['https://example.com/thumb.jpg' => '30w']],
    // With nothing wide enough, the closest stored size is used, as getThumbnail() picks it.
    'nothing wide enough' => [fieldThumbnailSizes('https://example.com/', [[60, 45], [90, 68]]), 120, ['https://example.com/90.jpg' => '120w']],
]);

it('covers the 120px card box with a Vimeo thumbnail', function() use ($vimeo) {
    $field = new VideoPickerField(['name' => 'Thumbnail size', 'handle' => 'thumbnailSize']);
    $widths = array_column($vimeo, 'width', 'url');
    $srcset = fieldThumbnailSrcset($field->getThumbHtml(new Video(['thumbnails' => $vimeo]), new Entry(), 120));

    // Craft's card styles never stretch the image, so a stored width below the descriptor would underfill the box.
    expect($srcset)->not->toBeEmpty();

    foreach ($srcset as $url => $descriptor) {
        expect($widths[$url])->toBeGreaterThanOrEqual((int)$descriptor);
    }
});

it('renders no thumbnail for a video without one', function() {
    $field = new VideoPickerField(['name' => 'Thumbnail size', 'handle' => 'thumbnailSize']);

    expect($field->getThumbHtml(new Video(), new Entry(), 30))->toBe('')
        ->and($field->getThumbHtml(null, new Entry(), 30))->toBe('');
});
