<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Wistia;

// Wistia answers a missing media with a 404, which becomes a null video.
class LookupFailureWistia extends Wistia
{
    public static int $requests = 0;
    public static int $status = 404;

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        if ($uri === 'account.json') {
            return ['name' => 'Acme', 'url' => 'https://acme.wistia.com'];
        }

        if (!preg_match('~^medias/(\w+)\.json$~', $uri, $matches)) {
            return [];
        }

        self::$requests++;
        $request = new Request($method, $uri);

        return match (self::$status) {
            404 => throw new ClientException('Not found', $request, new Response(404)),
            500 => throw new ServerException('Server error', $request, new Response(500)),
            default => [
                'id' => 1, 'hashed_id' => $matches[1], 'name' => 'Media ' . $matches[1], 'type' => 'Video',
                'duration' => 12.5, 'created' => '2026-01-01T00:00:00+00:00',
            ],
        };
    }
}

function lookupFailureSource(string $suffix): LookupFailureWistia
{
    $source = new LookupFailureWistia([
        'name' => 'Lookup failure ' . $suffix, 'handle' => 'lookupFailure' . $suffix, 'enabled' => true,
        'accessToken' => 'fixture', 'fields' => '*',
    ]);
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();

    return $source;
}

/** Each read stands in for a separate request, with no request memo. */
function lookupFailureRead(string $url, bool $refresh = false, ?VideoPickerField $field = null): ?Video
{
    return (new Videos())->getVideoByUrl($url, $refresh, $field);
}

function lookupFailureCleanup(?LookupFailureWistia $source, string $suffix, ?VideoPickerField $field = null): void
{
    if ($source?->id) {
        VideoPicker::$plugin->getSources()->deleteSource($source);
    }

    if ($field?->id) {
        Craft::$app->getFields()->deleteField($field);
    }

    VideoRecord::deleteAll(['like', 'videoUrl', $suffix]);
    LookupFailureWistia::$requests = 0;
    LookupFailureWistia::$status = 404;
    Craft::$app->getCache()->flush();
}

it('remembers briefly that the provider could not find a video', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $url = 'https://home.wistia.com/medias/dead' . $suffix;
    $source = null;

    try {
        Craft::$app->getCache()->flush();
        $source = lookupFailureSource($suffix);
        LookupFailureWistia::$requests = 0;

        for ($i = 0; $i < 5; $i++) {
            expect(lookupFailureRead($url))->toBeNull();
        }

        expect(LookupFailureWistia::$requests)->toBe(1)
            ->and(VideoRecord::find()->where(['videoUrl' => $url])->exists())->toBeFalse();
    } finally {
        lookupFailureCleanup($source, $suffix);
    }
});

it('remembers briefly that a lookup failed, with its error', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $url = 'https://home.wistia.com/medias/fail' . $suffix;
    $source = null;

    try {
        Craft::$app->getCache()->flush();
        $source = lookupFailureSource($suffix);
        LookupFailureWistia::$status = 500;
        LookupFailureWistia::$requests = 0;
        $first = lookupFailureRead($url);
        expect($first?->hasErrors('url'))->toBeTrue();

        for ($i = 0; $i < 4; $i++) {
            $video = lookupFailureRead($url);
            expect($video?->getFirstError('url'))->toBe($first->getFirstError('url'))
                ->and($video->url)->toBe($url)
                ->and($video->title)->toBeNull();
        }

        expect(LookupFailureWistia::$requests)->toBe(1);
    } finally {
        lookupFailureCleanup($source, $suffix);
    }
});

it('remembers a failed field lookup too', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $url = 'https://home.wistia.com/medias/field' . $suffix;
    $field = new VideoPickerField(['name' => 'Lookup failure ' . $suffix, 'handle' => 'lookupFailure' . $suffix]);
    $source = null;

    try {
        Craft::$app->getCache()->flush();
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        $source = lookupFailureSource($suffix);
        LookupFailureWistia::$requests = 0;

        for ($i = 0; $i < 3; $i++) {
            expect(lookupFailureRead($url, false, $field))->toBeNull();
        }

        expect(LookupFailureWistia::$requests)->toBe(1);
    } finally {
        lookupFailureCleanup($source, $suffix, $field);
    }
});

it('asks the provider again once a remembered failure is cleared', function(string $path) {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $url = 'https://home.wistia.com/medias/cleared' . $suffix;
    $source = null;

    try {
        Craft::$app->getCache()->flush();
        $source = lookupFailureSource($suffix);
        LookupFailureWistia::$requests = 0;
        expect(lookupFailureRead($url))->toBeNull();

        // The video turns up at the provider, but the failure is still remembered.
        LookupFailureWistia::$status = 200;
        expect(lookupFailureRead($url))->toBeNull()
            ->and(LookupFailureWistia::$requests)->toBe(1);

        $video = match ($path) {
            'refresh' => lookupFailureRead($url, true),
            'clearVideoCache' => VideoPicker::$plugin->getVideos()->clearVideoCache($url),
            // As the CP actions do: Clear Source Cache uses the stored source, while the edit form builds one.
            'clearSourceCache' => VideoPicker::$plugin->getSources()->getSourceById($source->id)->clearExplorerCache(),
            'credentialChange' => VideoPicker::$plugin->getSources()->saveSource(VideoPicker::$plugin->getSources()->createSource([
                'id' => $source->id, 'type' => LookupFailureWistia::class, 'name' => $source->name,
                'handle' => $source->handle, 'enabled' => true, 'fields' => '*', 'settings' => ['accessToken' => 'changed'],
            ])),
        };

        expect(($video instanceof Video ? $video : lookupFailureRead($url))?->title)->toBe('Media cleared' . $suffix)
            ->and(LookupFailureWistia::$requests)->toBe(2);
    } finally {
        lookupFailureCleanup($source, $suffix);
    }
})->with([
    'Refresh' => 'refresh',
    'Utilities → Clear Video Cache' => 'clearVideoCache',
    'Clear Source Cache (clearLocalCache)' => 'clearSourceCache',
    'a source credential change' => 'credentialChange',
]);

it('always asks the provider for a CP lookup', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $url = 'https://home.wistia.com/medias/cp' . $suffix;
    $originalRequest = Craft::$app->getRequest();
    $originalResponse = Craft::$app->getResponse();
    $source = null;

    try {
        Craft::$app->getCache()->flush();
        $source = lookupFailureSource($suffix);
        LookupFailureWistia::$requests = 0;
        CpRequestContext::activate('actions/video-picker/videos/get-video');

        expect(lookupFailureRead($url))->toBeNull()
            ->and(lookupFailureRead($url))->toBeNull()
            ->and(LookupFailureWistia::$requests)->toBe(2);

        // The CP's failure still spares front-end page views.
        CpRequestContext::activate('videos', 'GET', false);
        expect(lookupFailureRead($url))->toBeNull()
            ->and(LookupFailureWistia::$requests)->toBe(2);

        // An editor fixes the video at the provider and looks it up again.
        LookupFailureWistia::$status = 200;
        CpRequestContext::activate('actions/video-picker/videos/get-video');
        expect(lookupFailureRead($url)?->title)->toBe('Media cp' . $suffix)
            ->and(LookupFailureWistia::$requests)->toBe(3);

        CpRequestContext::activate('videos', 'GET', false);
        expect(lookupFailureRead($url)?->title)->toBe('Media cp' . $suffix)
            ->and(LookupFailureWistia::$requests)->toBe(3);
    } finally {
        Craft::$app->set('request', $originalRequest);
        Craft::$app->set('response', $originalResponse);
        lookupFailureCleanup($source, $suffix);
    }
});

it('does not use the Embed Error Cache Duration setting', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $url = 'https://home.wistia.com/medias/setting' . $suffix;
    $settings = VideoPicker::$plugin->getSettings();
    $originalDuration = $settings->embedErrorCacheDuration;
    $source = null;

    try {
        Craft::$app->getCache()->flush();
        $settings->embedErrorCacheDuration = 0;
        $source = lookupFailureSource($suffix);
        LookupFailureWistia::$requests = 0;

        for ($i = 0; $i < 3; $i++) {
            expect(lookupFailureRead($url))->toBeNull();
        }

        expect(LookupFailureWistia::$requests)->toBe(1);
    } finally {
        $settings->embedErrorCacheDuration = $originalDuration;
        lookupFailureCleanup($source, $suffix);
    }
});
