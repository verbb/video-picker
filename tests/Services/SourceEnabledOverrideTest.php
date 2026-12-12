<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\sources\Dailymotion;

/**
 * Save a Dailymotion source (never connected, so no provider calls), set config overrides
 * for its handle, and run the callback. The overrides are restored afterwards.
 */
function withEnabledOverrideFixture(bool $storedEnabled, array $overrides, callable $callback): void
{
    $sources = VideoPicker::$plugin->getSources();
    $suffix = bin2hex(random_bytes(4));
    $source = new Dailymotion([
        'name' => 'Enabled override ' . $suffix,
        'handle' => 'enabledOverride' . $suffix,
        'enabled' => $storedEnabled,
        'apiKey' => 'stored-key',
        'apiSecret' => 'stored-secret',
    ]);
    expect($sources->saveSource($source))->toBeTrue();

    $overridesProperty = new ReflectionProperty($sources, '_overrides');
    $sourcesProperty = new ReflectionProperty($sources, '_sources');
    $originalOverrides = $overridesProperty->getValue($sources);
    $overridesProperty->setValue($sources, $overrides === [] ? [] : ['sources' => [$source->handle => $overrides]]);
    $sourcesProperty->setValue($sources, null);

    try {
        $callback($source, function() use ($sources, $overridesProperty, $sourcesProperty) {
            $overridesProperty->setValue($sources, []);
            $sourcesProperty->setValue($sources, null);
        });
    } finally {
        $overridesProperty->setValue($sources, $originalOverrides);
        $sourcesProperty->setValue($sources, null);
        $sources->deleteSourceById($source->id);
    }
}

/**
 * Post the source edit form as an admin, as the CP does.
 */
function saveSourceFromCp(Dailymotion $source, string $name, bool $enabled, ?string $handle = null): void
{
    AdminUser::login();
    CpRequestContext::activate('actions/video-picker/sources/save');
    $request = Craft::$app->getRequest();
    $request->getHeaders()->set('Accept', 'application/json');
    $request->setBodyParams([
        'sourceId' => $source->id,
        'type' => Dailymotion::class,
        'name' => $name,
        'handle' => $handle ?? $source->handle,
        'enabled' => $enabled ? '1' : '',
        'fields' => '*',
        'types' => [
            Dailymotion::class => [
                'apiKey' => 'stored-key',
                'apiSecret' => 'stored-secret',
            ],
        ],
    ]);

    $response = (new SourcesController('sources', VideoPicker::$plugin))->actionSave();
    expect($response->getStatusCode())->toBe(200);
}

it('keeps the stored enabled state when config overrides it', function(bool $storedEnabled) {
    withEnabledOverrideFixture($storedEnabled, ['enabled' => !$storedEnabled], function(Dailymotion $source, callable $removeOverrides) use ($storedEnabled) {
        $sources = VideoPicker::$plugin->getSources();
        expect($sources->getSourceById($source->id)->enabled)->toBe(!$storedEnabled);

        // The form shows the config value, so a rename posts it back with the new name.
        saveSourceFromCp($source, 'Renamed override', !$storedEnabled);

        $stored = $sources->getStoredSourceById($source->id);
        expect($stored->name)->toBe('Renamed override')
            ->and($stored->enabled)->toBe($storedEnabled)
            ->and($sources->getSourceById($source->id)->enabled)->toBe(!$storedEnabled);

        // Saving the effective model directly keeps the stored state too.
        $effective = $sources->getSourceById($source->id);
        $effective->name = 'Renamed again';
        expect($sources->saveSource($effective))->toBeTrue()
            ->and($sources->getStoredSourceById($source->id)->enabled)->toBe($storedEnabled);

        // Without the override, the source is back to its own state.
        $removeOverrides();
        expect($sources->getSourceById($source->id)->enabled)->toBe($storedEnabled);
    });
})->with([
    'stored enabled, config disabled' => [true],
    'stored disabled, config enabled' => [false],
]);

it('keeps the stored enabled state when a CP save changes the handle', function(bool $storedEnabled) {
    withEnabledOverrideFixture($storedEnabled, ['enabled' => !$storedEnabled], function(Dailymotion $source) use ($storedEnabled) {
        $sources = VideoPicker::$plugin->getSources();
        $newHandle = $source->handle . 'Renamed';

        // The override is set for the old handle, whose value the form posts back.
        saveSourceFromCp($source, $source->name, !$storedEnabled, $newHandle);

        $stored = $sources->getStoredSourceById($source->id);
        expect($stored->handle)->toBe($newHandle)
            ->and($stored->enabled)->toBe($storedEnabled);
    });
})->with([
    'stored enabled, config disabled' => [true],
    'stored disabled, config enabled' => [false],
]);

it('saves a source without an enabled value through the service', function() {
    $sources = VideoPicker::$plugin->getSources();
    $suffix = bin2hex(random_bytes(4));
    $source = new Dailymotion([
        'name' => 'No enabled ' . $suffix,
        'handle' => 'noEnabled' . $suffix,
        'apiKey' => 'stored-key',
        'apiSecret' => 'stored-secret',
    ]);

    try {
        expect($sources->saveSource($source))->toBeTrue()
            ->and($sources->getStoredSourceById($source->id)->enabled)->toBeNull();

        // Saving the existing source again keeps its empty value too.
        $stored = $sources->getStoredSourceById($source->id);
        $stored->name = 'No enabled renamed ' . $suffix;
        expect($sources->saveSource($stored))->toBeTrue()
            ->and($sources->getStoredSourceById($source->id)->enabled)->toBeNull();
    } finally {
        if ($source->id) {
            $sources->deleteSourceById($source->id);
        }
    }
});

it('still saves the enabled state without a config override', function() {
    withEnabledOverrideFixture(true, ['apiKey' => 'config-key'], function(Dailymotion $source) {
        $sources = VideoPicker::$plugin->getSources();

        saveSourceFromCp($source, $source->name, false);
        expect($sources->getStoredSourceById($source->id)->enabled)->toBeFalse();

        saveSourceFromCp($source, $source->name, true);
        expect($sources->getStoredSourceById($source->id)->enabled)->toBeTrue();
    });
});
