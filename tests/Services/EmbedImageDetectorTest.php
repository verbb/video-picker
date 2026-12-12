<?php

declare(strict_types=1);

use Embed\Detectors\Image;
use Embed\Extractor;
use Embed\ExtractorFactory;
use Embed\Http\Crawler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\helpers\EmbedImagesExtractor;

class AdapterImageDetector extends Image
{
    public function detect(): ?UriInterface
    {
        return new Uri('https://images.example.com/full-size.jpg');
    }
}

// Stands in for site adapters with their own image detector, like Vimeo and YouTube since Embed 4.7.
class ImageDetectorAdapter extends Extractor
{
    public function createCustomDetectors(): array
    {
        return ['image' => new AdapterImageDetector($this)];
    }
}

it('keeps embed image metadata as an array when a site adapter has its own image detector', function() {
    $settings = VideoPicker::$plugin->getSettings();
    $resolveHiRes = $settings->resolveHiResEmbedImage;
    $settings->resolveHiResEmbedImage = false;
    $uri = new Uri('https://videos.example.com/watch/1');

    try {
        $factory = new ExtractorFactory();
        $factory->addAdapter('videos.example.com', ImageDetectorAdapter::class);
        $factory->addDetector(EmbedImagesExtractor::NAME, EmbedImagesExtractor::class);
        $extractor = $factory->createExtractor(
            $uri,
            new Request('GET', $uri),
            new Response(200, ['content-type' => 'text/html'], '<html><head><title>Video</title></head></html>'),
            new Crawler(),
        );
        $image = $extractor->{EmbedImagesExtractor::NAME};

        expect($image)->toBeArray()
            ->and((string)$image['image'])->toBe('https://images.example.com/full-size.jpg');
    } finally {
        $settings->resolveHiResEmbedImage = $resolveHiRes;
    }
});

it('keeps Embed\'s image when no high-resolution candidate can be fetched', function() {
    $settings = VideoPicker::$plugin->getSettings();
    [$resolveHiRes, $allowedDomains] = [$settings->resolveHiResEmbedImage, $settings->embedAllowedDomains];
    $uri = new Uri('https://videos.example.com/watch/1');

    // Embed's own crawler fails the test on any request. Image candidates go through the helper's
    // own client, which refuses the image host because it's outside the allowlist, and the host is a
    // reserved example domain, so nothing reaches the network.
    $client = new class () implements ClientInterface {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            throw new RuntimeException('Unexpected request to ' . $request->getUri());
        }
    };

    try {
        // The image is on a host outside the allowlist, so it can't be fetched to compare sizes.
        $settings->embedAllowedDomains = ['example.com'];
        $settings->resolveHiResEmbedImage = true;
        $extractor = (new ExtractorFactory())->createExtractor(
            $uri,
            new Request('GET', $uri),
            new Response(200, ['content-type' => 'text/html'], '<html><head><meta property="og:image" content="https://cdn.example.net/thumb.jpg"></head></html>'),
            new Crawler($client),
        );
        $image = (new EmbedImagesExtractor($extractor))->detect();

        expect($image)->toBeArray()
            ->and((string)$image['image'])->toBe('https://cdn.example.net/thumb.jpg');
    } finally {
        $settings->resolveHiResEmbedImage = $resolveHiRes;
        $settings->embedAllowedDomains = $allowedDomains;
    }
});
