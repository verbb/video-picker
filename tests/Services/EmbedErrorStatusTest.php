<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\RequestInterface;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\helpers\PinnedHttpClient;
use verbb\videopicker\services\Videos;
use yii\caching\ArrayCache;

const EMBED_ERROR_STATUS_URL = 'https://93.184.215.14/watch/1';

/** Discovers embeds through the plugin's own client, with `$page` and `$oembed` answering in place of the network. */
class EmbedErrorStatusVideos extends Videos
{
    public ?Response $page = null;
    public ?Response $oembed = null;
    public array $requests = [];

    protected function createEmbedClient(array $allowedDomains, array $clientSettings): PinnedHttpClient
    {
        // The host is a public IP address, so nothing needs DNS.
        return new PinnedHttpClient($allowedDomains, $clientSettings, null, function(RequestInterface $request, array $options): Response {
            $this->requests[] = $request->getUri()->getPath();

            if (!$this->page) {
                throw new ConnectException('cURL error 28: Operation timed out', $request);
            }

            $options['on_stats'](new TransferStats($request, null, 0.01, null, ['primary_ip' => '93.184.215.14']));

            return $request->getUri()->getPath() === '/oembed' ? $this->oembed ?? new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'type' => 'video',
                'version' => '1.0',
                'title' => 'Fixture video',
                'html' => '<iframe src="https://93.184.215.14/player/1" width="640" height="360"></iframe>',
            ])) : $this->page;
        });
    }
}

/** Remembers how long each embed lookup is cached for. */
class EmbedErrorStatusCache extends ArrayCache
{
    public array $durations = [];

    public function set($key, $value, $duration = null, $dependency = null)
    {
        if (is_string($key) && str_starts_with($key, 'video-picker:embed:')) {
            $this->durations[] = $duration;
        }

        return parent::set($key, $value, $duration, $dependency);
    }
}

function embedErrorStatusPage(int $status, string $title, bool $player = false): Response
{
    return new Response($status, ['Content-Type' => 'text/html; charset=utf-8'], '<!doctype html><html><head><title>' . $title . '</title>'
        . ($player ? '<link rel="alternate" type="application/json+oembed" href="https://93.184.215.14/oembed?url=1">' : '')
        . '</head><body></body></html>');
}

/** Run `$callback` with an empty cache and known cache durations, then restore the app's own. */
function withEmbedErrorStatusCache(Closure $callback, int $errorDuration = 90): void
{
    $settings = VideoPicker::$plugin->getSettings();
    $original = [Craft::$app->getCache(), $settings->embedCacheDuration, $settings->embedErrorCacheDuration];
    $cache = new EmbedErrorStatusCache();
    Craft::$app->set('cache', $cache);
    [$settings->embedCacheDuration, $settings->embedErrorCacheDuration] = [7200, $errorDuration];

    try {
        $callback(new EmbedErrorStatusVideos(), $cache);
    } finally {
        Craft::$app->set('cache', $original[0]);
        [$settings->embedCacheDuration, $settings->embedErrorCacheDuration] = [$original[1], $original[2]];
    }
}

it('caches an error page with no player for as long as a failed lookup', function(Response $page) {
    withEmbedErrorStatusCache(function(EmbedErrorStatusVideos $videos, EmbedErrorStatusCache $cache) use ($page) {
        $videos->page = $page;
        $data = $videos->getEmbedData(EMBED_ERROR_STATUS_URL);

        // The page is still framed, since a visitor's browser may be able to open what the server couldn't.
        expect($data['hasProviderCode'])->toBeFalse()
            ->and($data['code'])->toBe('<iframe src="' . EMBED_ERROR_STATUS_URL . '"></iframe>')
            ->and(array_key_exists('error', $data))->toBeFalse()
            ->and($cache->durations)->toBe([90]);

        // Until then the cached answer is used, even once the page has recovered.
        $videos->page = embedErrorStatusPage(200, 'Fixture video', true);
        expect($videos->getEmbedData(EMBED_ERROR_STATUS_URL))->toBe($data)
            ->and($videos->requests)->toBe(['/watch/1']);

        $cache->flush();
        expect($videos->getEmbedData(EMBED_ERROR_STATUS_URL)['code'])->toContain('https://93.184.215.14/player/1')
            ->and($cache->durations)->toBe([90, 7200]);
    });
})->with([
    '429' => [new Response(429, ['Content-Type' => 'text/plain', 'Retry-After' => '30'], 'Too Many Requests')],
    '403 challenge' => [embedErrorStatusPage(403, 'Just a moment...')],
    '404' => [embedErrorStatusPage(404, 'Page not found')],
    '500' => [embedErrorStatusPage(500, '500 Internal Server Error')],
    '503' => [embedErrorStatusPage(503, 'Service Unavailable')],
]);

it('keeps the usual cache duration for other pages', function(Response $page, string $src) {
    withEmbedErrorStatusCache(function(EmbedErrorStatusVideos $videos, EmbedErrorStatusCache $cache) use ($page, $src) {
        $videos->page = $page;

        expect($videos->getEmbedData(EMBED_ERROR_STATUS_URL)['code'])->toContain('src="' . $src . '"')
            ->and($cache->durations)->toBe([7200]);
    });
})->with([
    'a page with a player' => [embedErrorStatusPage(200, 'Fixture video', true), 'https://93.184.215.14/player/1'],
    // A provider can still offer a player for a page that refuses the server's request.
    'a refused page with a player' => [embedErrorStatusPage(403, 'Just a moment...', true), 'https://93.184.215.14/player/1'],
    'a page with no player' => [embedErrorStatusPage(200, 'Plain page'), EMBED_ERROR_STATUS_URL],
]);

it('doesn’t cache an error page when failed lookups aren’t cached', function() {
    withEmbedErrorStatusCache(function(EmbedErrorStatusVideos $videos, EmbedErrorStatusCache $cache) {
        $videos->page = embedErrorStatusPage(503, 'Service Unavailable');
        $videos->getEmbedData(EMBED_ERROR_STATUS_URL);
        $videos->getEmbedData(EMBED_ERROR_STATUS_URL);

        expect($cache->durations)->toBe([])
            ->and($videos->requests)->toBe(['/watch/1', '/watch/1']);
    }, 0);
});

it('caches a lookup that throws as before', function() {
    withEmbedErrorStatusCache(function(EmbedErrorStatusVideos $videos, EmbedErrorStatusCache $cache) {
        expect(array_keys($videos->getEmbedData(EMBED_ERROR_STATUS_URL)))->toBe(['error'])
            ->and($cache->durations)->toBe([90]);
    });
});

it('asks a failing oEmbed endpoint once per lookup', function(Response $page, Response $oembed, int $duration) {
    withEmbedErrorStatusCache(function(EmbedErrorStatusVideos $videos, EmbedErrorStatusCache $cache) use ($page, $oembed, $duration) {
        $videos->page = $page;
        $videos->oembed = $oembed;
        $videos->getEmbedData(EMBED_ERROR_STATUS_URL);

        expect($videos->requests)->toBe(['/watch/1', '/oembed'])
            ->and($cache->durations)->toBe([$duration]);

        // The next lookup asks both again, and finds the player once the provider has recovered.
        $cache->flush();
        $videos->page = embedErrorStatusPage(200, 'Fixture video', true);
        $videos->oembed = null;

        expect($videos->getEmbedData(EMBED_ERROR_STATUS_URL)['code'])->toContain('https://93.184.215.14/player/1')
            ->and($videos->requests)->toBe(['/watch/1', '/oembed', '/watch/1', '/oembed']);
    });
})->with([
    'both rate limited' => [embedErrorStatusPage(429, 'Too Many Requests', true), new Response(429, [], 'Too Many Requests'), 90],
    'both missing' => [embedErrorStatusPage(404, 'Page not found', true), new Response(404, ['Content-Type' => 'application/json'], '{}'), 90],
    'only the endpoint' => [embedErrorStatusPage(200, 'Fixture video', true), new Response(503, [], ''), 7200],
]);

it('only reuses the response to an identical GET request', function() {
    $sent = [];
    $transport = function(RequestInterface $request) use (&$sent): Response {
        $sent[] = $request->getMethod() . ' ' . $request->getUri()->getPath();

        return $request->getUri()->getPath() === '/moved' ? new Response(302, ['Location' => '/a']) : new Response(200, [], 'Response ' . count($sent));
    };
    $client = fn(array $settings) => new PinnedHttpClient([], $settings, null, $transport);
    $request = fn(string $method = 'GET', string $path = '/a', array $headers = ['Accept' => 'text/html'], ?string $body = null) => new Request($method, 'https://93.184.215.14' . $path, $headers, $body);

    $reusing = $client(['reuse_responses' => true]);
    // Read as a stream, so the second caller only gets the body if it starts from the beginning again.
    expect($reusing->sendRequest($request())->getBody()->getContents())->toBe('Response 1')
        ->and($reusing->sendRequest($request())->getBody()->getContents())->toBe('Response 1');

    foreach ([
        $request('GET', '/b'),
        $request('GET', '/a?page=2'),
        $request('GET', '/a', ['Accept' => 'application/json']),
        $request('GET', '/a', ['Accept' => 'text/html', 'Authorization' => 'Bearer fixture']),
        $request('GET', '/a', ['Accept' => 'text/html'], 'body'),
        $request('HEAD'),
        $request('POST'),
        $request('POST'),
    ] as $i => $different) {
        expect((string)$reusing->sendRequest($different)->getBody())->toBe('Response ' . ($i + 2));
    }

    // A redirect is followed to the same response, and isn't requested again either.
    expect((string)$reusing->sendRequest($request('GET', '/moved'))->getBody())->toBe('Response 1')
        ->and((string)$reusing->sendRequest($request('GET', '/moved'))->getBody())->toBe('Response 1')
        ->and($sent)->toBe(['GET /a', 'GET /b', 'GET /a', 'GET /a', 'GET /a', 'GET /a', 'HEAD /a', 'POST /a', 'POST /a', 'GET /moved']);

    // Another client starts afresh, and one without the setting, such as the image lookup's, sends every request.
    $sent = [];
    $client(['reuse_responses' => true])->sendRequest($request());
    $plain = $client([]);
    $plain->sendRequest($request());
    $plain->sendRequest($request());

    expect($sent)->toBe(['GET /a', 'GET /a', 'GET /a']);
});
