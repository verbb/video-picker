<?php

declare(strict_types=1);

use craft\web\View;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use verbb\auth\models\Token;
use verbb\videopicker\base\Source;
use verbb\videopicker\sources\BunnyStream;
use verbb\videopicker\sources\CloudflareStream;
use verbb\videopicker\sources\Dailymotion;
use verbb\videopicker\sources\Mux;
use verbb\videopicker\sources\SproutVideo;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\Wistia;

/**
 * Answer every provider API request with `$status`, except Dailymotion's token endpoint.
 */
function videoByIdNotFoundHandler(int $status, array &$requests): HandlerStack
{
    return HandlerStack::create(function(RequestInterface $request) use ($status, &$requests) {
        $requests[] = $request->getMethod() . ' ' . $request->getUri()->getPath();

        if ($request->getUri()->getHost() === 'oauth2.dailymotion.com') {
            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"fixture-token","expires_in":3600}'));
        }

        return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], '{"error":"Not found"}'));
    });
}

/**
 * Run `$callback` with every Craft-created Guzzle client using `$handler`.
 */
function videoByIdNotFoundWithHandler(HandlerStack $handler, callable $callback): mixed
{
    $originalDefinition = Craft::$container->getDefinitions()[Client::class] ?? null;
    Craft::$container->set(Client::class, fn($container, $params) => new Client(array_merge($params[0], ['handler' => $handler])));

    try {
        return $callback();
    } finally {
        Craft::$container->clear(Client::class);

        if ($originalDefinition !== null) {
            Craft::$container->set(Client::class, $originalDefinition);
        }
    }
}

function videoByIdNotFoundSource(string $type): Source
{
    $handle = 'notFound' . bin2hex(random_bytes(4));

    return match ($type) {
        'wistia' => new Wistia(['handle' => $handle, 'accessToken' => 'fixture']),
        'bunny' => new BunnyStream(['handle' => $handle, 'libraryId' => '123', 'streamApiKey' => 'fixture']),
        'sprout' => new SproutVideo(['handle' => $handle, 'apiKey' => 'fixture']),
        'dailymotion' => new Dailymotion(['handle' => $handle, 'apiKey' => 'fixture', 'apiSecret' => 'fixture']),
        'cloudflare' => new CloudflareStream(['handle' => $handle, 'accountId' => 'acc', 'apiToken' => 'fixture']),
        'mux' => new Mux(['handle' => $handle, 'tokenId' => 'fixture', 'tokenSecret' => 'fixture']),
    };
}

$missingIds = [
    'Wistia' => ['wistia', 'doesnotexist'],
    'Bunny Stream' => ['bunny', '00000000-0000-4000-8000-000000000000'],
    'Sprout Video' => ['sprout', 'a1b2c3d4e5f6a7b8'],
    'Dailymotion' => ['dailymotion', 'x0000000'],
    'Cloudflare Stream' => ['cloudflare', '0000000000000000000000000000000a'],
    'Mux asset ID' => ['mux', '00000000-0000-4000-8000-000000000000'],
    'Mux playback ID' => ['mux', 'doesnotexistplayback'],
];

it('returns null from getVideoById when a credentials provider cannot find the video', function(string $type, string $id) {
    $requests = [];
    $source = videoByIdNotFoundSource($type);

    $video = videoByIdNotFoundWithHandler(
        videoByIdNotFoundHandler(404, $requests),
        fn() => $source->getVideoById($id),
    );

    expect($video)->toBeNull()
        ->and($requests)->not->toBeEmpty();
})->with($missingIds);

it('still throws from getVideoById when the provider request fails for another reason', function(string $type, string $id) {
    $requests = [];
    $source = videoByIdNotFoundSource($type);

    expect(fn() => videoByIdNotFoundWithHandler(
        videoByIdNotFoundHandler(500, $requests),
        fn() => $source->getVideoById($id),
    ))->toThrow(Exception::class);
})->with($missingIds);

it('returns null from getVideoById when Vimeo cannot find the video', function() {
    $requests = [];
    $handler = videoByIdNotFoundHandler(404, $requests);
    $source = new class(['handle' => 'notFoundVimeo' . bin2hex(random_bytes(4)), 'clientId' => 'fixture', 'clientSecret' => 'fixture']) extends Vimeo {
        private ?HandlerStack $_handler = null;

        public function useHandler(HandlerStack $handler): void
        {
            $this->_handler = $handler;
        }

        public function getToken(): ?Token
        {
            return new Token([
                'providerType' => static::class,
                'tokenType' => Token::TOKEN_TYPE_OAUTH2,
                'accessToken' => 'fixture-token',
            ]);
        }

        public function getClient(): Client
        {
            return new Client(['base_uri' => 'https://api.vimeo.com/', 'handler' => $this->_handler]);
        }
    };
    $source->useHandler($handler);

    expect($source->getVideoById('1'))->toBeNull()
        ->and($requests)->toBe(['GET /videos/1']);
});

it('renders the documented source template for a video the provider cannot find', function() {
    $requests = [];
    $source = videoByIdNotFoundSource('wistia');
    $template = <<<'TWIG'
{% set video = source.getVideoById('doesnotexist') %}
{% if video and not video.hasErrors() %}{{ video.title }}{% endif %}
rendered
TWIG;

    $view = Craft::$app->getView();
    $oldMode = $view->getTemplateMode();
    $view->setTemplateMode(View::TEMPLATE_MODE_SITE);

    try {
        $html = videoByIdNotFoundWithHandler(
            videoByIdNotFoundHandler(404, $requests),
            fn() => $view->renderString($template, ['source' => $source]),
        );
    } finally {
        $view->setTemplateMode($oldMode);
    }

    expect(trim($html))->toBe('rendered');
});
