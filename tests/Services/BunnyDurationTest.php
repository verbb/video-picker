<?php

declare(strict_types=1);

use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\sources\BunnyStream;

it('treats a Bunny Stream video that is still encoding as having no duration', function(?int $length, ?int $expected, string $formatted, string $iso8601) {
    $data = ['guid' => '11111111-2222-3333-4444-555555555555', 'videoLibraryId' => 111, 'title' => 'New upload'];

    if ($length !== null) {
        $data['length'] = $length;
    }

    $parser = new ReflectionMethod(BunnyStream::class, '_parseVideo');
    $video = $parser->invoke(new BunnyStream(['handle' => 'bunny', 'libraryId' => '111']), $data);
    $field = new VideoPickerField(['minDuration' => 5]);

    expect($video->duration)->toBe($expected)
        ->and($video->getFormattedDuration())->toBe($formatted)
        ->and($video->getDuration8601())->toBe($iso8601)
        ->and($field->selectionPolicyError($video))->toBeNull()
        ->and($field->applyExplorerVideoPolicy([$video]))->toHaveCount(1);
})->with([
    'still encoding' => [0, null, '', ''],
    'missing' => [null, null, '', ''],
    'known' => [125, 125, '02:05', 'PT2M5S'],
]);

it('still refuses a Bunny Stream video shorter than the minimum', function() {
    $parser = new ReflectionMethod(BunnyStream::class, '_parseVideo');
    $video = $parser->invoke(new BunnyStream(['handle' => 'bunny', 'libraryId' => '111']), ['guid' => '11111111-2222-3333-4444-555555555555', 'videoLibraryId' => 111, 'length' => 4]);

    expect((new VideoPickerField(['minDuration' => 5]))->selectionPolicyError($video))->toContain('shorter than the minimum duration');
});
