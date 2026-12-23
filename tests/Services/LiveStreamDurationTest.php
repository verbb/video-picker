<?php

declare(strict_types=1);

use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;

it('doesn’t check a live stream’s length', function() {
    $field = new VideoPickerField(['minDuration' => 60, 'maxDuration' => 600]);
    $video = fn(?int $duration) => new Video(['id' => 'live', 'url' => 'https://youtu.be/live', 'duration' => $duration]);

    // YouTube reports a length of zero for a live stream.
    expect($field->selectionPolicyError($video(0)))->toBeNull()
        ->and($field->applyExplorerVideoPolicy([$video(0)]))->toHaveCount(1)
        ->and($video(0)->getFormattedDuration())->toBe('∞')
        ->and($field->selectionPolicyError($video(null)))->toBeNull()
        ->and($field->selectionPolicyError($video(59)))->toContain('shorter than the minimum duration')
        ->and($field->selectionPolicyError($video(601)))->toContain('longer than the maximum duration')
        ->and($field->selectionPolicyError($video(60)))->toBeNull();
});
