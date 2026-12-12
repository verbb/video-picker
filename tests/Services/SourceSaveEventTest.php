<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use Tests\Support\NonAdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\events\SourceEvent;
use verbb\videopicker\services\Sources;
use verbb\videopicker\sources\YouTube;
use yii\base\Event;

function sourceSaveEventPost(array $bodyParams): mixed
{
    CpRequestContext::activate('actions/video-picker/sources/save');
    $request = Craft::$app->getRequest();
    $request->getHeaders()->set('Accept', 'application/json');
    $request->setBodyParams($bodyParams + ['enabled' => '', 'fields' => '*']);

    return (new SourcesController('sources', VideoPicker::$plugin))->actionSave();
}

/**
 * Save a source through the CP as `$login` with a `beforeSaveSource` listener that turns on
 * Privacy Enhanced Mode and tries to change the client secret, then return the stored source.
 */
function sourceSaveEventSaveAs(callable $login, array $settings): YouTube
{
    $sources = VideoPicker::$plugin->getSources();
    $handle = 'saveEvent' . bin2hex(random_bytes(4));
    $fixture = new YouTube([
        'name' => 'Save event ' . $handle,
        'handle' => $handle,
        'enabled' => false,
        'clientId' => 'stored-id',
        'clientSecret' => 'stored-secret',
        'privacyEnhanced' => false,
    ]);
    $listener = function(SourceEvent $event) use ($handle) {
        if ($event->source->handle === $handle) {
            $event->source->privacyEnhanced = true;
            $event->source->clientSecret = 'listener-secret';
        }
    };

    AdminUser::login();
    expect($sources->saveSource($fixture, false))->toBeTrue();
    Event::on(Sources::class, Sources::EVENT_BEFORE_SAVE_SOURCE, $listener);

    try {
        $login();
        $response = sourceSaveEventPost([
            'sourceId' => $fixture->id,
            'type' => YouTube::class,
            'name' => 'Renamed ' . $handle,
            'handle' => $handle,
            'types' => [YouTube::class => $settings],
        ]);

        expect($response->data['message'] ?? null)->toBe('Source saved.')
            ->and($response->data)->not->toHaveKey('errors');

        return $sources->getStoredSourceById($fixture->id);
    } finally {
        Event::off(Sources::class, Sources::EVENT_BEFORE_SAVE_SOURCE, $listener);
        AdminUser::login();

        if ($source = $sources->getSourceById($fixture->id)) {
            $sources->deleteSource($source);
        }
    }
}

it('saves beforeSaveSource changes when the user can’t manage source credentials', function() {
    $stored = sourceSaveEventSaveAs(
        fn() => NonAdminUser::loginWithPermissions(['videoPicker-sources']),
        ['privacyEnhanced' => ''],
    );

    // Ordinary settings follow the listener; credentials stay as stored.
    expect($stored->name)->toStartWith('Renamed ')
        ->and($stored->privacyEnhanced)->toBeTrue()
        ->and($stored->clientId)->toBe('stored-id')
        ->and($stored->clientSecret)->toBe('stored-secret');
});

it('saves beforeSaveSource changes for admins', function() {
    $stored = sourceSaveEventSaveAs(
        fn() => AdminUser::login(),
        ['clientId' => 'stored-id', 'clientSecret' => 'stored-secret', 'privacyEnhanced' => ''],
    );

    expect($stored->privacyEnhanced)->toBeTrue()
        ->and($stored->clientSecret)->toBe('listener-secret');
});
