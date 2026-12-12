<?php

declare(strict_types=1);

use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\sources\CloudflareStream;

it('treats an unknown Cloudflare Stream duration as no duration', function(mixed $duration, ?int $expected, string $formatted, string $iso8601) {
    $data = ['uid' => '0123456789abcdef0123456789abcdef', 'meta' => ['name' => 'Processing clip']];

    if ($duration !== null) {
        $data['duration'] = $duration;
    }

    $parser = new ReflectionMethod(CloudflareStream::class, '_parseVideo');
    $video = $parser->invoke(new CloudflareStream(['handle' => 'cloudflare']), $data);
    $field = new VideoPickerField(['minDuration' => 5]);

    expect($video->duration)->toBe($expected)
        ->and($video->getFormattedDuration())->toBe($formatted)
        ->and($video->getDuration8601())->toBe($iso8601)
        ->and($field->selectionPolicyError($video))->toBeNull();
})->with([
    // Stream reports -1 while a video is still uploading or processing.
    'still processing' => [-1, null, '', ''],
    'missing' => [null, null, '', ''],
    'known' => [12.6, 13, '00:13', 'PT13S'],
]);
