<?php

declare(strict_types=1);

use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\Source;
use verbb\videopicker\sources\BunnyStream;
use verbb\videopicker\sources\CloudflareStream;
use verbb\videopicker\sources\SproutVideo;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\Wistia;
use verbb\videopicker\sources\YouTube;
use yii\caching\ArrayCache;

// Records the duration of every provider response written to the cache.
class SearchCacheDurationTestCache extends ArrayCache
{
    public array $durations = [];

    public function set($key, $value, $duration = null, $dependency = null)
    {
        $this->durations[] = $duration;

        return parent::set($key, $value, $duration, $dependency);
    }
}

// Real provider request building and caching; only the HTTP request is stubbed.
trait SearchCacheDurationTestStub
{
    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        return [];
    }
}

class SearchCacheDurationTestYouTube extends YouTube
{
    use SearchCacheDurationTestStub;
}

class SearchCacheDurationTestVimeo extends Vimeo
{
    use SearchCacheDurationTestStub;
}

class SearchCacheDurationTestWistia extends Wistia
{
    use SearchCacheDurationTestStub;
}

class SearchCacheDurationTestBunny extends BunnyStream
{
    use SearchCacheDurationTestStub;
}

class SearchCacheDurationTestCloudflare extends CloudflareStream
{
    use SearchCacheDurationTestStub;
}

class SearchCacheDurationTestSprout extends SproutVideo
{
    use SearchCacheDurationTestStub;
}

/**
 * Run a video request with `providerCacheDuration` 3600 and `providerSearchCacheDuration` 60,
 * and return the cache durations it used.
 */
function searchCacheDurations(Source $source, string $method, array $options = []): array
{
    $settings = VideoPicker::$plugin->getSettings();
    $originalDurations = [$settings->providerCacheDuration, $settings->providerSearchCacheDuration];
    $originalCache = Craft::$app->getCache();
    $cache = new SearchCacheDurationTestCache();
    $settings->providerCacheDuration = 3600;
    $settings->providerSearchCacheDuration = 60;
    Craft::$app->set('cache', $cache);

    try {
        $source->getVideos($method, $options);

        return array_values(array_unique($cache->durations));
    } finally {
        Craft::$app->set('cache', $originalCache);
        [$settings->providerCacheDuration, $settings->providerSearchCacheDuration] = $originalDurations;
    }
}

function searchCacheDurationSource(string $class): Source
{
    $credentials = match (get_parent_class($class)) {
        Wistia::class => ['accessToken' => 'fixture'],
        BunnyStream::class => ['libraryId' => '123', 'streamApiKey' => 'fixture'],
        CloudflareStream::class => ['accountId' => 'acc', 'apiToken' => 'fixture'],
        SproutVideo::class => ['apiKey' => 'fixture'],
        default => [],
    };

    return new $class(['handle' => 'searchCache' . bin2hex(random_bytes(4))] + $credentials);
}

it('caches provider search results for providerSearchCacheDuration', function(string $class) {
    expect(searchCacheDurations(searchCacheDurationSource($class), 'search', ['q' => 'launch']))->toBe([60]);
})->with([
    'YouTube' => SearchCacheDurationTestYouTube::class,
    'Vimeo' => SearchCacheDurationTestVimeo::class,
    'Wistia' => SearchCacheDurationTestWistia::class,
    'Bunny Stream' => SearchCacheDurationTestBunny::class,
    'Cloudflare Stream' => SearchCacheDurationTestCloudflare::class,
    'Sprout Video' => SearchCacheDurationTestSprout::class,
]);

it('keeps caching provider video lists for providerCacheDuration', function(string $class, string $method) {
    expect(searchCacheDurations(searchCacheDurationSource($class), $method))->toBe([3600]);
})->with([
    'Vimeo uploads' => [SearchCacheDurationTestVimeo::class, 'uploads'],
    'Wistia medias' => [SearchCacheDurationTestWistia::class, 'medias'],
    'Bunny Stream videos' => [SearchCacheDurationTestBunny::class, 'videos'],
    'Cloudflare Stream videos' => [SearchCacheDurationTestCloudflare::class, 'videos'],
]);
