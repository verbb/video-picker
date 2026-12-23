<?php

declare(strict_types=1);

use verbb\videopicker\VideoPicker;
use verbb\videopicker\sources\YouTube;

it('refuses the source handle that clashes with the new source URL', function() {
    // `video-picker/sources/new` is the create route, so a source with this handle could never be opened for editing.
    $source = new YouTube(['name' => 'New', 'handle' => 'new', 'enabled' => false]);
    $sources = VideoPicker::$plugin->getSources();

    try {
        expect($sources->saveSource($source))->toBeFalse()
            ->and($source->id)->toBeNull()
            ->and($source->getFirstError('handle'))->toBe('“new” is a reserved word.');
    } finally {
        if ($source->id) {
            $sources->deleteSourceById($source->id);
        }
    }
});

it('still accepts handles that only differ from new by case or start with it', function(string $handle) {
    // CP routes are case-sensitive, so `New` reaches the edit route and keeps working.
    $source = new YouTube(['name' => 'Newest', 'handle' => $handle, 'enabled' => false]);

    expect($source->validate(['handle']))->toBeTrue();
})->with(['New', 'NEW', 'newest']);
