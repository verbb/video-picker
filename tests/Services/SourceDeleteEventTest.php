<?php

declare(strict_types=1);

use verbb\videopicker\VideoPicker;
use verbb\videopicker\events\SourceEvent;
use verbb\videopicker\services\Sources;
use verbb\videopicker\sources\Wistia;
use yii\base\Event;

it('no longer returns the deleted source to afterDeleteSource listeners', function() {
    $sources = VideoPicker::$plugin->getSources();
    $suffix = bin2hex(random_bytes(4));
    $deleted = new Wistia(['name' => 'Deleted ' . $suffix, 'handle' => 'deleted' . $suffix, 'enabled' => false]);
    $kept = new Wistia(['name' => 'Kept ' . $suffix, 'handle' => 'kept' . $suffix, 'enabled' => false]);
    expect($sources->saveSource($deleted))->toBeTrue()
        ->and($sources->saveSource($kept))->toBeTrue();

    $seen = null;
    $listener = function(SourceEvent $event) use (&$seen, $sources) {
        $seen = [
            'event' => $event->source->handle,
            'all' => array_column($sources->getAllSources(), 'handle'),
            'byId' => $sources->getSourceById($event->source->id),
            'byHandle' => $sources->getSourceByHandle($event->source->handle),
        ];
    };
    Event::on(Sources::class, Sources::EVENT_AFTER_DELETE_SOURCE, $listener);

    try {
        expect($sources->deleteSourceById($deleted->id))->toBeTrue()
            ->and($seen['event'])->toBe($deleted->handle)
            ->and($seen['all'])->toContain($kept->handle)
            ->and($seen['all'])->not->toContain($deleted->handle)
            ->and($seen['byId'])->toBeNull()
            ->and($seen['byHandle'])->toBeNull();
    } finally {
        Event::off(Sources::class, Sources::EVENT_AFTER_DELETE_SOURCE, $listener);
        $sources->deleteSourceById($kept->id);
        $sources->deleteSourceById($deleted->id);
    }
});
