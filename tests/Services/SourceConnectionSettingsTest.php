<?php

declare(strict_types=1);

use craft\helpers\Db;
use craft\helpers\Json;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use Tests\Support\NonAdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\CredentialsSource;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\services\Sources;
use verbb\videopicker\sources\Dailymotion;

class ConnectionSettingsDailymotion extends Dailymotion
{
    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        if ($uri === 'me') {
            return ['user_id' => 'fixture-user', 'profiles' => []];
        }

        throw new RuntimeException('Unexpected request: ' . $uri);
    }
}

class ConnectionSettingsUnclassifiedDailymotion extends ConnectionSettingsDailymotion
{
    // A custom provider that hasn't classified its settings, so every setting counts as a credential.
    public function getCredentialAttributes(): array
    {
        return CredentialsSource::getCredentialAttributes();
    }
}

function connectionSettingsSource(string $class, array $config = []): Dailymotion
{
    $suffix = bin2hex(random_bytes(4));
    $source = new $class(array_merge([
        'name' => 'Connection settings ' . $suffix, 'handle' => 'connectionSettings' . $suffix, 'enabled' => true,
        'apiKey' => 'fixture-key', 'apiSecret' => 'fixture-secret', 'channelUser' => 'first-channel', 'fields' => '*',
    ], $config));
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue()
        ->and($source->checkConnection(false))->toBeTrue();

    return connectionSettingsReload($source);
}

// Sources and their connection status are read again, as a later request would.
function connectionSettingsReload(Dailymotion $source): Dailymotion
{
    VideoPicker::$plugin->set('sources', Sources::class);

    return VideoPicker::$plugin->getSources()->getSourceById($source->id);
}

function connectionSettingsCleanup(?Dailymotion $source): void
{
    AdminUser::login();
    VideoPicker::$plugin->set('sources', Sources::class);

    if ($source?->id) {
        VideoPicker::$plugin->getSources()->deleteSourceById($source->id);
    }
}

it('keeps a Dailymotion source connected when only its Channel Username changes', function() {
    AdminUser::login();
    $source = null;

    try {
        $source = connectionSettingsSource(ConnectionSettingsDailymotion::class);
        $source->channelUser = 'second-channel';
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();

        $source = connectionSettingsReload($source);
        expect($source->channelUser)->toBe('second-channel')
            ->and($source->isConnected())->toBeTrue()
            ->and($source->isUsable())->toBeTrue();
    } finally {
        connectionSettingsCleanup($source);
    }
});

it('keeps the connection when a delegated manager changes the Channel Username', function() {
    AdminUser::login();
    $source = null;

    try {
        $source = connectionSettingsSource(ConnectionSettingsDailymotion::class);

        NonAdminUser::loginWithPermissions(['accessPlugin-video-picker', 'videoPicker-sources']);
        CpRequestContext::activate('actions/video-picker/sources/save');
        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setBodyParams([
            'sourceId' => $source->id,
            'type' => ConnectionSettingsDailymotion::class,
            'name' => $source->name,
            'handle' => $source->handle,
            'enabled' => true,
            'fields' => '*',
            'types' => [ConnectionSettingsDailymotion::class => ['channelUser' => 'delegated-channel']],
        ]);
        $response = (new SourcesController('sources', VideoPicker::$plugin))->actionSave();

        $source = connectionSettingsReload($source);
        expect($response->getStatusCode())->toBe(200)
            ->and($source->channelUser)->toBe('delegated-channel')
            ->and($source->isConnected())->toBeTrue();
    } finally {
        connectionSettingsCleanup($source);
    }
});

it('disconnects a Dailymotion source when its credentials change', function() {
    AdminUser::login();
    $envName = 'VIDEO_PICKER_TEST_CONNECTION_KEY';
    $previousEnv = getenv($envName);
    putenv($envName . '=first-key');
    $source = null;

    try {
        $source = connectionSettingsSource(ConnectionSettingsDailymotion::class, ['apiKey' => '$' . $envName]);

        // A credential read from the environment that resolves to another value.
        putenv($envName . '=second-key');
        expect(connectionSettingsReload($source)->isConnected())->toBeFalse();
        putenv($envName . '=first-key');
        $source = connectionSettingsReload($source);
        expect($source->isConnected())->toBeTrue();

        $source->apiSecret = 'other-secret';
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue()
            ->and(connectionSettingsReload($source)->isConnected())->toBeFalse();
    } finally {
        putenv($previousEnv === false ? $envName : $envName . '=' . $previousEnv);
        connectionSettingsCleanup($source);
    }
});

it('still disconnects providers that do not classify their settings', function() {
    AdminUser::login();
    $source = null;

    try {
        $source = connectionSettingsSource(ConnectionSettingsUnclassifiedDailymotion::class);

        // Available Fields never affected the connection.
        $source->fields = [];
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();
        $source = connectionSettingsReload($source);
        expect($source->isConnected())->toBeTrue();

        $source->channelUser = 'second-channel';
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue()
            ->and(connectionSettingsReload($source)->isConnected())->toBeFalse();
    } finally {
        connectionSettingsCleanup($source);
    }
});

it('keeps connection statuses saved before the connection fingerprint', function() {
    AdminUser::login();
    $source = null;

    try {
        $source = connectionSettingsSource(ConnectionSettingsDailymotion::class);

        // Earlier versions keyed the status to the fingerprint of every setting.
        $accountIdentity = (new ReflectionMethod($source, '_accountCacheGeneration'))->invoke($source);
        Db::update('{{%video_picker_sources}}', ['cache' => Json::encode([
            'explorer' => [], 'connection' => 'success', 'connectionIdentity' => $accountIdentity,
        ])], ['id' => $source->id]);

        expect(connectionSettingsReload($source)->isConnected())->toBeTrue();
    } finally {
        connectionSettingsCleanup($source);
    }
});

it('keeps a connection status saved before the connection fingerprint when the Channel Username changes', function() {
    AdminUser::login();
    $source = null;

    try {
        $source = connectionSettingsSource(ConnectionSettingsDailymotion::class);

        $accountIdentity = (new ReflectionMethod($source, '_accountCacheGeneration'))->invoke($source);
        Db::update('{{%video_picker_sources}}', ['cache' => Json::encode([
            'explorer' => [], 'connection' => 'success', 'connectionIdentity' => $accountIdentity,
        ])], ['id' => $source->id]);

        $source = connectionSettingsReload($source);
        $source->channelUser = 'second-channel';
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();

        // The status now uses the connection fingerprint, so later changes keep it too.
        $source = connectionSettingsReload($source);
        expect($source->isConnected())->toBeTrue();
        $source->channelUser = 'third-channel';
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue()
            ->and(connectionSettingsReload($source)->isConnected())->toBeTrue();
    } finally {
        connectionSettingsCleanup($source);
    }
});
