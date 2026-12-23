<?php

declare(strict_types=1);

use Embed\Embed;
use Embed\Http\UrlPolicy;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use verbb\videopicker\helpers\PinnedHttpClient;
use verbb\videopicker\services\Videos;

/**
 * A pinned client whose transport answers from `$responses` by URL, recording each request. DNS and the peer-IP
 * check are answered offline, as in `VideoSecurityTest`.
 */
function redirectEmbedClient(array $responses, array &$requests): PinnedHttpClient
{
    return new PinnedHttpClient(
        [],
        [],
        fn(): array => ['93.184.216.34'],
        function(Request $request, array $options) use ($responses, &$requests): Response {
            $options['on_stats'](new TransferStats($request, new Response(200), 0.01, null, ['primary_ip' => '93.184.216.34']));
            $url = (string)$request->getUri();
            $requests[] = $url;

            return $responses[$url] ?? new Response(404);
        },
    );
}

/** Discover a URL with Embed through the same crawler and client `Videos::getEmbedData()` uses. */
function redirectEmbedInfo(string $url, array $responses): array
{
    $requests = [];
    $crawler = (new ReflectionMethod(Videos::class, '_createEmbedCrawler'))->invoke(new Videos(), redirectEmbedClient($responses, $requests));

    // Embed 4.8 checks each host itself before a custom client sends, so answer its DNS lookups offline too.
    if (class_exists(UrlPolicy::class)) {
        $crawler->setUrlPolicy(UrlPolicy::default()->withResolver(fn(): array => ['93.184.216.34']));
    }

    $info = (new Embed($crawler))->get($url);

    return [
        'url' => (string)$info->url,
        'image' => (string)$info->image,
        'code' => (string)$info->code,
        'requests' => $requests,
    ];
}

/** A video page with a relative thumbnail and an oEmbed player whose `src` is protocol-relative. */
function redirectEmbedPages(): array
{
    return [
        'https://videos.example.org/watch/1' => new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<!doctype html><html><head><title>Redirected video</title>'
            . '<meta property="og:image" content="/thumbs/1.jpg">'
            . '<link rel="alternate" type="application/json+oembed" href="https://videos.example.org/oembed?url=1">'
            . '</head><body></body></html>'),
        'https://videos.example.org/oembed?url=1' => new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'type' => 'video',
            'version' => '1.0',
            'title' => 'Redirected video',
            'html' => '<iframe src="//player.example.org/embed/1"></iframe>',
        ])),
    ];
}

describe('Generic embeds of redirected URLs', function() {
    it('tells Embed which URL the pinned client landed on', function() {
        $requests = [];
        $client = redirectEmbedClient([
            'http://example.com/start' => new Response(301, ['Location' => 'https://example.com/start']),
            // A server's own Content-Location can be relative, so it never stands in for the URL that was fetched.
            'https://example.com/start' => new Response(302, ['Location' => '/watch/1']),
            'https://example.com/watch/1' => new Response(200, ['Content-Location' => 'index.html']),
        ], $requests);

        expect($client->sendRequest(new Request('GET', 'http://example.com/start'))->getHeaderLine('Content-Location'))->toBe('https://example.com/watch/1')
            ->and($client->sendRequest(new Request('GET', 'https://example.com/watch/1'))->getHeaderLine('Content-Location'))->toBe('https://example.com/watch/1');
    });

    it('resolves the page after an http to https redirect against https', function() {
        $info = redirectEmbedInfo('http://videos.example.org/watch/1', [
            'http://videos.example.org/watch/1' => new Response(301, ['Location' => 'https://videos.example.org/watch/1']),
        ] + redirectEmbedPages());

        // `getEmbedData()` resolves the player's `src` against `url`, so a protocol-relative player stays on https. The
        // player host check looks up DNS, and which hosts it allows isn't what's tested here.
        $videos = new class extends Videos {
            protected function assertPlayerUrlAllowed(string $url): void
            {
            }
        };
        $code = (new ReflectionMethod(Videos::class, '_canonicalizeEmbedCode'))->invoke($videos, $info['code'], $info['url']);

        expect($info['url'])->toBe('https://videos.example.org/watch/1')
            ->and($info['image'])->toBe('https://videos.example.org/thumbs/1.jpg')
            ->and($code)->toContain('src="https://player.example.org/embed/1"');
    });

    it('resolves the page behind a short link against the host it landed on', function() {
        $info = redirectEmbedInfo('https://short.example.com/v1', [
            'https://short.example.com/v1' => new Response(301, ['Location' => 'https://videos.example.org/watch/1']),
        ] + redirectEmbedPages());

        expect($info['url'])->toBe('https://videos.example.org/watch/1')
            ->and($info['image'])->toBe('https://videos.example.org/thumbs/1.jpg')
            ->and($info['requests'])->toBe([
                'https://short.example.com/v1',
                'https://videos.example.org/watch/1',
                'https://videos.example.org/oembed?url=1',
            ]);
    });
});
