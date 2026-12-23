<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\sources\MissingSource;
use verbb\videopicker\sources\Wistia;
use verbb\videopicker\sources\YouTube;

/**
 * Run the callback with the given overrides standing in for config/video-picker.php.
 */
function withProviderOverrides(array $overrides, callable $callback): void
{
    $sources = VideoPicker::$plugin->getSources();
    $overridesProperty = new ReflectionProperty($sources, '_overrides');
    $sourcesProperty = new ReflectionProperty($sources, '_sources');
    $original = $overridesProperty->getValue($sources);
    $overridesProperty->setValue($sources, ['sources' => $overrides]);
    $sourcesProperty->setValue($sources, null);

    try {
        $callback($sources);
    } finally {
        $overridesProperty->setValue($sources, $original);
        $sourcesProperty->setValue($sources, null);
    }
}

function saveWistiaOverOverrides(?int $sourceId, string $handle): int
{
    AdminUser::login();
    CpRequestContext::activate('actions/video-picker/sources/save');
    $request = Craft::$app->getRequest();
    $request->getHeaders()->set('Accept', 'application/json');
    $request->setBodyParams([
        'sourceId' => $sourceId,
        'type' => Wistia::class,
        'name' => 'Now Wistia ' . $handle,
        'handle' => $handle,
        'enabled' => '1',
        'fields' => '*',
        'types' => [Wistia::class => ['accessToken' => 'wistia-token']],
    ]);

    $response = (new SourcesController('sources', VideoPicker::$plugin))->actionSave();
    expect($response->getStatusCode())->toBe(200);

    return (int)$response->data['source']['id'];
}

it('saves a source whose handle has config overrides for another provider', function(bool $existing) {
    $handle = 'overrideProvider' . bin2hex(random_bytes(4));

    // The documented OAuth example, with a setting every provider has.
    withProviderOverrides([$handle => ['enabled' => true, 'clientId' => '$ID', 'clientSecret' => '$SECRET', 'scopes' => ['a'], 'authorizationOptions' => ['b' => 'c']]], function($sources) use ($existing, $handle) {
        $id = null;

        if ($existing) {
            $source = new YouTube(['name' => $handle, 'handle' => $handle, 'enabled' => false]);
            expect($sources->saveSource($source))->toBeTrue()
                // YouTube has them all, so they still apply.
                ->and($sources->getSourceById($source->id)->clientId)->toBe('$ID')
                ->and($sources->getSourceById($source->id)->scopes)->toBe(['a'])
                ->and($sources->getSourceById($source->id)->enabled)->toBeTrue();
            $id = $source->id;
        }

        try {
            $id = saveWistiaOverOverrides($id, $handle);
            $stored = $sources->getStoredSourceById($id);

            expect($stored)->toBeInstanceOf(Wistia::class)
                ->and($stored->accessToken)->toBe('wistia-token')
                ->and($sources->getSourceByHandle($handle))->toBeInstanceOf(Wistia::class)
                // Config still owns the shared setting.
                ->and($sources->getSourceByHandle($handle)->enabled)->toBeTrue();
        } finally {
            if ($id) {
                $sources->deleteSourceById($id);
            }
        }
    });
})->with(['changing provider' => [true], 'creating a source' => [false]]);

it('loads a source when config overrides its handle with settings it does not have', function(string $type, array $overrides, array $expected) {
    withProviderOverrides(['mismatched' => $overrides], function($sources) use ($type, $expected) {
        $source = $sources->createSource(['type' => $type, 'name' => 'Mismatched', 'handle' => 'mismatched', 'enabled' => true, 'settings' => '{"fields":"*"}']);

        expect($source)->toBeInstanceOf($type);

        foreach ($expected as $name => $value) {
            expect($source->$name)->toBe($value);
        }
    });
})->with([
    'OAuth settings on a credentials source' => [Wistia::class, ['clientId' => 'x', 'accessToken' => 'from-config', 'enabled' => false], ['accessToken' => 'from-config', 'enabled' => false]],
    // OAuth sources have a read-only `accessToken`.
    'read-only setting on an OAuth source' => [YouTube::class, ['accessToken' => 'x', 'clientId' => 'from-config', 'privacyEnhanced' => true], ['clientId' => 'from-config', 'privacyEnhanced' => true]],
]);

it('still returns a placeholder for a missing provider with config overrides', function() {
    withProviderOverrides(['mismatched' => ['enabled' => false]], function($sources) {
        $source = $sources->createSource(['type' => 'modules\\missing\\Provider', 'name' => 'Missing', 'handle' => 'mismatched', 'enabled' => true, 'settings' => ['fields' => '*']]);

        expect($source)->toBeInstanceOf(MissingSource::class);
    });
});
