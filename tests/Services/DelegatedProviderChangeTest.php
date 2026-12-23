<?php

declare(strict_types=1);

use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\sources\BunnyStream;
use verbb\videopicker\sources\CloudflareStream;
use verbb\videopicker\sources\Dailymotion;
use verbb\videopicker\sources\Mux;
use verbb\videopicker\sources\SproutVideo;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\Wistia;
use verbb\videopicker\sources\YouTube;

/**
 * Post the source form as a saved user who has the Sources permission but not the credentials one, and return the
 * response's status and errors.
 */
function saveProviderChangeAsSourceManager(array $bodyParams): array
{
    $edition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;
    $name = 'provider-change-' . bin2hex(random_bytes(4));
    $user = new User(['username' => $name, 'email' => $name . '@example.test', 'active' => true]);

    try {
        expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp', 'accessPlugin-video-picker', 'videoPicker-sources']);
        expect($user->can('videoPicker-sources'))->toBeTrue()
            ->and($user->can(VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION))->toBeFalse();

        Craft::$app->getUser()->setIdentity($user);
        CpRequestContext::activate('actions/video-picker/sources/save');
        Craft::$app->getRequest()->getHeaders()->set('Accept', 'application/json');
        Craft::$app->getRequest()->setBodyParams($bodyParams);

        $response = (new SourcesController('sources', VideoPicker::$plugin))->actionSave();

        return [$response->getStatusCode(), $response->data['errors'] ?? []];
    } finally {
        AdminUser::login();
        // Craft's own delete ends the user's sessions, which console tests don't have. The rest cascades.
        Db::delete('{{%elements}}', ['id' => $user->id]);
        Craft::$app->edition = $edition;
    }
}

const PROVIDER_CHANGE_ERROR = 'You do not have permission to change a source’s provider type.';

it('refuses a delegated provider change with an error for every pair of providers', function(string $from, array $credentials) {
    $sources = VideoPicker::$plugin->getSources();
    $source = new $from(['name' => 'Provider change', 'handle' => 'providerChange' . bin2hex(random_bytes(4)), 'enabled' => false] + $credentials);
    expect($sources->saveSource($source))->toBeTrue();

    try {
        $before = $sources->getStoredSourceById($source->id)->getSettings();

        foreach (array_diff($sources->getAllSourceTypes(), [$from]) as $to) {
            [$status, $errors] = saveProviderChangeAsSourceManager([
                'sourceId' => $source->id,
                'type' => $to,
                'name' => $source->name,
                'handle' => $source->handle,
                'enabled' => '',
                'fields' => '*',
            ]);

            $stored = $sources->getStoredSourceById($source->id);
            expect($status)->toBe(400)
                ->and($errors)->toBe(['type' => [PROVIDER_CHANGE_ERROR]])
                ->and($stored)->toBeInstanceOf($from)
                ->and($stored->getSettings())->toBe($before);
        }
    } finally {
        $sources->deleteSourceById($source->id);
    }
})->with([
    'YouTube' => [YouTube::class, ['clientId' => 'id', 'clientSecret' => 'secret']],
    'Vimeo' => [Vimeo::class, ['clientId' => 'id', 'clientSecret' => 'secret']],
    'Bunny Stream' => [BunnyStream::class, ['libraryId' => '1', 'streamApiKey' => 'key']],
    'Cloudflare Stream' => [CloudflareStream::class, ['accountId' => 'id', 'apiToken' => 'token']],
    'Dailymotion' => [Dailymotion::class, ['apiKey' => 'key', 'apiSecret' => 'secret']],
    'Mux' => [Mux::class, ['tokenId' => 'id', 'tokenSecret' => 'secret']],
    'Sprout Video' => [SproutVideo::class, ['apiKey' => 'key']],
    'Wistia' => [Wistia::class, ['accessToken' => 'token']],
]);

it('still refuses credentials entered for the new provider', function() {
    $sources = VideoPicker::$plugin->getSources();
    $source = new YouTube(['name' => 'Provider change', 'handle' => 'providerChange' . bin2hex(random_bytes(4)), 'enabled' => false, 'clientId' => 'id', 'clientSecret' => 'secret']);
    expect($sources->saveSource($source))->toBeTrue();

    try {
        [$status, $errors] = saveProviderChangeAsSourceManager([
            'sourceId' => $source->id,
            'type' => Wistia::class,
            'name' => $source->name,
            'handle' => $source->handle,
            'enabled' => '',
            'fields' => '*',
            'types' => [Wistia::class => ['accessToken' => 'new-token']],
        ]);

        expect($status)->toBe(400)
            ->and($errors)->toBe([
                'type' => [PROVIDER_CHANGE_ERROR],
                'accessToken' => ['You do not have permission to add or change source credentials.'],
            ])
            ->and($sources->getStoredSourceById($source->id))->toBeInstanceOf(YouTube::class);
    } finally {
        $sources->deleteSourceById($source->id);
    }
});
