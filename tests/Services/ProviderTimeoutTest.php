<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\BunnyStream;
use verbb\videopicker\sources\CloudflareStream;
use verbb\videopicker\sources\Dailymotion;
use verbb\videopicker\sources\Mux;
use verbb\videopicker\sources\SproutVideo;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\Wistia;
use verbb\videopicker\sources\YouTube;
use yii\caching\ArrayCache;

class ProviderTimeoutWistia extends Wistia
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }
}

class ProviderTimeoutCustomSource extends ProviderTimeoutWistia
{
    public function getCredentialsProviderConfig(): array
    {
        return array_merge(parent::getCredentialsProviderConfig(), ['timeout' => 30]);
    }
}

/**
 * Run `$callback` with `config/guzzle.php` holding `$contents`, or with no file when it's null, then put back whatever
 * was there before.
 */
function withProviderTimeoutGuzzleConfig(?string $contents, Closure $callback): mixed
{
    $path = Craft::$app->getConfig()->getConfigFilePath('guzzle');
    $original = is_file($path) ? file_get_contents($path) : null;
    $write = fn(?string $contents) => $contents === null ? @unlink($path) : file_put_contents($path, $contents);
    $write($contents);

    try {
        return $callback();
    } finally {
        $write($original);
    }
}

/** Run `$callback` with every Guzzle client Craft creates sending through `$handler`. */
function withProviderTimeoutHandler(callable $handler, Closure $callback): mixed
{
    $originalDefinition = Craft::$container->getDefinitions()[Client::class] ?? null;
    Craft::$container->set(Client::class, fn($container, $params) => new Client(array_merge($params[0], ['handler' => HandlerStack::create($handler)])));

    try {
        return $callback();
    } finally {
        Craft::$container->clear(Client::class);

        if ($originalDefinition !== null) {
            Craft::$container->set(Client::class, $originalDefinition);
        }
    }
}

/**
 * Record the effective timeouts of every provider API request, answering each from a mock handler.
 */
function providerTimeoutOptions(): array
{
    $seen = [];
    $handler = function(RequestInterface $request, array $options) use (&$seen) {
        $host = $request->getUri()->getHost();
        $seen[$host] = [$options['timeout'] ?? null, $options['connect_timeout'] ?? null];
        $body = $host === 'oauth2.dailymotion.com' ? '{"access_token":"fixture-token","expires_in":3600}' : '{}';

        return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], $body));
    };

    $handle = fn() => 'timeout' . bin2hex(random_bytes(4));
    $sources = [
        [new Wistia(['handle' => $handle(), 'accessToken' => 'fixture']), 'abc123def4'],
        [new BunnyStream(['handle' => $handle(), 'libraryId' => '123', 'streamApiKey' => 'fixture']), '00000000-0000-4000-8000-000000000000'],
        [new SproutVideo(['handle' => $handle(), 'apiKey' => 'fixture']), 'a1b2c3d4e5f6a7b8'],
        [new CloudflareStream(['handle' => $handle(), 'accountId' => 'acc', 'apiToken' => 'fixture']), '0000000000000000000000000000000a'],
        [new Mux(['handle' => $handle(), 'tokenId' => 'fixture', 'tokenSecret' => 'fixture']), 'playbackid123'],
        [new Dailymotion(['handle' => $handle(), 'apiKey' => 'fixture', 'apiSecret' => 'fixture']), 'x8abcd1'],
    ];

    // An empty cache, so Dailymotion has no token and requests one.
    $cache = Craft::$app->getCache();
    Craft::$app->set('cache', new ArrayCache());

    try {
        withProviderTimeoutHandler($handler, function() use ($sources) {
            foreach ($sources as [$source, $id]) {
                try {
                    $source->getVideoById($id);
                } catch (Throwable) {
                    // The empty fixture response isn't a video. Only the request options matter here.
                }
            }
        });
    } finally {
        Craft::$app->set('cache', $cache);
    }

    foreach ([YouTube::class, Vimeo::class] as $class) {
        $client = (new $class(['handle' => $handle(), 'clientId' => 'fixture', 'clientSecret' => 'fixture']))->getClient();
        $seen[$class] = [$client->getConfig('timeout'), $client->getConfig('connect_timeout')];
    }

    return $seen;
}

it('gives provider API requests a timeout', function(?string $guzzleConfig) {
    $seen = withProviderTimeoutGuzzleConfig($guzzleConfig, fn() => providerTimeoutOptions());

    expect($seen)->toBe([
        'api.wistia.com' => [8, 5],
        'video.bunnycdn.com' => [8, 5],
        'api.sproutvideo.com' => [8, 5],
        'api.cloudflare.com' => [8, 5],
        'api.mux.com' => [8, 5],
        'oauth2.dailymotion.com' => [8, 5],
        'api.dailymotion.com' => [8, 5],
        // League's OAuth client only accepts `timeout`, which also bounds connecting.
        YouTube::class => [8, null],
        Vimeo::class => [8, null],
    ]);
})->with([
    'no config/guzzle.php' => [null],
    'a config/guzzle.php without a timeout' => ['<?php return ["verify" => true];'],
    // Craft can load a closure from any config file, but its Guzzle client ignores it.
    'a config/guzzle.php that returns a closure' => ['<?php return fn() => ["timeout" => 20];'],
]);

it('lets config/guzzle.php set provider API timeouts', function(string $guzzleConfig, array $credentials, array $oauth) {
    $seen = withProviderTimeoutGuzzleConfig($guzzleConfig, fn() => providerTimeoutOptions());

    foreach ($seen as $key => $timeouts) {
        expect($timeouts)->toBe(in_array($key, [YouTube::class, Vimeo::class], true) ? $oauth : $credentials, $key);
    }

    expect($seen)->toHaveCount(9);
})->with([
    'both' => ['<?php return ["timeout" => 20, "connect_timeout" => 2];', [20, 2], [20, 2]],
    // The site's own limit covers connecting, so a slow connection isn't cut off sooner than that.
    'only timeout' => ['<?php return ["timeout" => 20];', [20, null], [20, null]],
    'only connect_timeout' => ['<?php return ["connect_timeout" => 2];', [8, 2], [8, 2]],
]);

it('lets a custom source set its own timeout', function() {
    $client = withProviderTimeoutGuzzleConfig(null, fn() => (new ProviderTimeoutCustomSource(['handle' => 'timeoutCustom', 'accessToken' => 'fixture']))->getCredentialsProvider());

    expect([$client->getConfig('timeout'), $client->getConfig('connect_timeout')])->toBe([30, null]);
});

it('gives up on a stalled provider after 8 seconds and keeps the saved copy', function() {
    $handle = 'timeoutStalled' . bin2hex(random_bytes(4));
    $source = new ProviderTimeoutWistia(['name' => $handle, 'handle' => $handle, 'enabled' => true, 'accessToken' => 'fixture']);
    $sources = VideoPicker::$plugin->getSources();
    $id = 'timeoutstall1';
    $url = 'https://home.wistia.com/medias/' . $id;

    // Stands in for a provider that takes a minute to answer. It records how long each request would have held the
    // page instead of waiting, and fails as cURL does when the request's own timeout runs out first.
    $held = [];
    $stalled = function(RequestInterface $request, array $options) use (&$held) {
        $timeout = ($options['timeout'] ?? 0) ?: INF;
        $held[] = min(60, $timeout);

        return $timeout < 60
            ? Create::rejectionFor(new ConnectException("cURL error 28: Operation timed out after {$timeout}000 milliseconds with 0 bytes received", $request))
            : Create::promiseFor(new Response(503));
    };

    try {
        expect($sources->saveSource($source))->toBeTrue();
        (new Videos())->saveVideo(new Video(['id' => $id, 'url' => $url, 'title' => 'Saved title', 'sourceHandle' => $handle]));
        VideoRecord::updateAll(['expiresAt' => '2020-01-01 00:00:00'], ['videoUrl' => $url]);

        $read = fn() => withProviderTimeoutGuzzleConfig(null, fn() => withProviderTimeoutHandler($stalled, fn() => (new Videos())->getVideoByUrl($url)));
        $video = $read();
        $record = VideoRecord::findOne(['videoUrl' => $url]);

        expect($held)->toBe([8])
            ->and($video->title)->toBe('Saved title')
            ->and($video->cacheStatus)->toBe(Videos::CACHE_UNAVAILABLE)
            ->and($record->lastError)->toBe('Unable to connect to the provider.')
            ->and(strtotime((string)$record->expiresAt))->toBeGreaterThan(time());

        // The revalidate backoff now holds, so the next read doesn't ask the provider again.
        expect($read()->title)->toBe('Saved title')
            ->and($held)->toBe([8]);
    } finally {
        if ($source->id) {
            $source->clearLocalCache();
            $sources->deleteSource($source);
        }

        VideoRecord::deleteAll(['videoUrl' => $url]);
    }
});
