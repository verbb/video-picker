<?php

declare(strict_types=1);

use craft\helpers\Json;
use Embed\Embed;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use verbb\videopicker\services\Videos;

class EmbedUriFactoryClient implements ClientInterface
{
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<!doctype html><html><head><title>Page</title>'
            . '<meta property="og:image" content="https://images.example.com/thumb.jpg">'
            . '<link rel="icon" href="https://images.example.com/favicon.ico">'
            . '</head><body></body></html>');
    }
}

it('keeps embed URLs as strings whichever PSR-17 factories are installed', function() {
    $method = new ReflectionMethod(Videos::class, '_createEmbedCrawler');
    $crawler = $method->invoke(new Videos(), new EmbedUriFactoryClient());
    $info = (new Embed($crawler))->get('https://www.example.com/page');

    // The same JSON round trip as `Videos::getEmbedData()`.
    $data = Json::decode(Json::encode([
        'url' => $info->url,
        'image' => $info->image,
        'favicon' => $info->favicon,
    ]));

    expect($crawler->createUri('https://www.example.com/'))->toBeInstanceOf(JsonSerializable::class)
        ->and($data)->toBe([
            'url' => 'https://www.example.com/page',
            'image' => 'https://images.example.com/thumb.jpg',
            'favicon' => 'https://images.example.com/favicon.ico',
        ]);
});
