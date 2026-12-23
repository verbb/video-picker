<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Sources;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\YouTube;
use verbb\videopicker\variables\VideoPickerVariable;

class FailedVideoCachingYouTube extends YouTube
{
    public static bool $connected = true;
    public static bool $down = false;
    public static bool $broken = false;

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return self::$connected; }

    public function getVideoIdFromUrl(string $url): ?string
    {
        return self::$broken ? throw new RuntimeException('The URL can’t be read.') : parent::getVideoIdFromUrl($url);
    }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        if (self::$down) {
            throw new RuntimeException('The provider is down.');
        }

        $id = (string)($options['query']['id'] ?? '');

        return ['items' => [['id' => $id, 'snippet' => ['title' => 'Stub ' . $id, 'publishedAt' => '2026-09-16T00:00:00Z'], 'contentDetails' => ['duration' => 'PT1M'], 'status' => ['privacyStatus' => 'public']]]];
    }
}

/** How long Craft would cache a GraphQL result or `{% cache %}` block that reads this. */
function craftCacheDuration(callable $read, array $tags = ['failedVideoCaching']): ?int
{
    $elements = Craft::$app->getElements();
    $elements->startCollectingCacheInfo();

    try {
        $elements->collectCacheTags($tags);
        $read();
    } finally {
        [, $duration] = $elements->stopCollectingCacheInfo();
    }

    return $duration;
}

function withFailedVideoCaching(callable $test): void
{
    AdminUser::login();
    $plugin = VideoPicker::$plugin;
    $originalVideos = $plugin->getVideos();
    $originalSources = $plugin->getSources();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Failed caching ' . $suffix, 'handle' => 'failedCaching' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $source = new FailedVideoCachingYouTube(['name' => 'Failed caching ' . $suffix, 'handle' => 'failedCaching' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);
    expect($plugin->getSources()->saveSource($source))->toBeTrue();

    // Each state is read as a new request would read it.
    $newRequest = function() use ($plugin): void {
        $plugin->set('videos', new Videos());
        // Sources remember whether they're usable for the whole request.
        $plugin->set('sources', new Sources());
    };

    try {
        $test($field, $newRequest);
    } finally {
        FailedVideoCachingYouTube::$connected = true;
        FailedVideoCachingYouTube::$down = false;
        FailedVideoCachingYouTube::$broken = false;
        $plugin->set('videos', $originalVideos);
        $plugin->set('sources', $originalSources);
        $plugin->getSources()->deleteSource($source);
        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['like', 'videoUrl', 'cachingUrl']);
    }
}

it('only limits Craft’s caching of results whose video couldn’t be loaded', function() {
    withFailedVideoCaching(function(VideoPickerField $field, callable $newRequest) {
        $url = 'https://youtu.be/cachingUrl1';
        $usual = Craft::$app->getConfig()->getGeneral()->cacheDuration;
        $readField = fn(string $value = 'https://youtu.be/cachingUrl1') => craftCacheDuration(fn() => $field->normalizeValue($value, null));
        $readTemplate = fn(string $value = 'https://youtu.be/cachingUrl1') => craftCacheDuration(fn() => (new VideoPickerVariable())->getVideoByUrl($value));

        FailedVideoCachingYouTube::$connected = false;
        $newRequest();

        foreach ([$readField, $readTemplate] as $read) {
            // The second read is answered from the request's memo, and another cached block needs the limit too.
            expect($read())->toBeGreaterThan(890)->toBeLessThanOrEqual(900)
                ->and($read())->toBeGreaterThan(890)->toBeLessThanOrEqual(900);
        }

        FailedVideoCachingYouTube::$connected = true;
        FailedVideoCachingYouTube::$down = true;
        $newRequest();
        $downUrl = 'https://youtu.be/cachingUrl2';
        expect($readField($downUrl))->toBeGreaterThan(890)->toBeLessThanOrEqual(900)
            ->and($readTemplate($downUrl))->toBeGreaterThan(890)->toBeLessThanOrEqual(900);

        FailedVideoCachingYouTube::$down = false;
        $newRequest();
        expect($readField())->toBe($usual)
            ->and($readTemplate())->toBe($usual);

        // An outage with a saved copy still shows the video.
        VideoRecord::updateAll(['expiresAt' => '2020-01-01 00:00:00'], ['videoUrl' => $url]);
        FailedVideoCachingYouTube::$down = true;
        $newRequest();
        expect($readField())->toBe($usual)
            ->and($field->normalizeValue($url, null)->title)->toBe('Stub cachingUrl1');

        // Neither of these is waiting for a video, and nor is one the field's own limits refuse.
        FailedVideoCachingYouTube::$down = false;
        $field->maxDuration = 1;
        $newRequest();
        expect($readField('not a video'))->toBe($usual)
            ->and($readTemplate('https://example.com/not-a-video'))->toBe($usual)
            ->and($readField())->toBe($usual)
            ->and($readField())->toBe($usual);
    });
});

it('limits the caching of a block that reads nothing but a video that couldn’t be loaded', function() {
    withFailedVideoCaching(function(VideoPickerField $field, callable $newRequest) {
        // Craft drops the duration of a block without tags, and then uses its usual one.
        $read = fn() => craftCacheDuration(fn() => (new VideoPickerVariable())->getVideoByUrl('https://youtu.be/cachingUrl1'), []);

        FailedVideoCachingYouTube::$connected = false;
        $newRequest();
        expect($read())->toBeGreaterThan(890)->toBeLessThanOrEqual(900);

        FailedVideoCachingYouTube::$connected = true;
        $newRequest();
        expect($read())->toBeNull();
    });
});

it('still returns nothing to a template when a source can’t read the URL', function() {
    withFailedVideoCaching(function(VideoPickerField $field, callable $newRequest) {
        FailedVideoCachingYouTube::$broken = true;
        $newRequest();
        expect((new VideoPickerVariable())->getVideoByUrl('https://youtu.be/cachingUrl1'))->toBeNull();
    });
});
