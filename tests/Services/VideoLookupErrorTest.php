<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\sources\Dailymotion;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\Wistia;
use verbb\videopicker\sources\YouTube;

/**
 * A Wistia account whose access token was revoked. Requests go through the real `request()` and `apiError()` path,
 * answered in-process with a 401.
 */
class LookupErrorWistia extends Wistia
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function getCredentialsProviderConfig(): array
    {
        $handler = HandlerStack::create(static fn(RequestInterface $request) => Create::promiseFor(
            new Response(401, ['Content-Type' => 'application/json'], '{"error":"Invalid access token"}'),
        ));

        return array_merge(parent::getCredentialsProviderConfig(), ['handler' => $handler]);
    }
}

class LookupErrorDailymotion extends Dailymotion
{
    public function isConnected(): bool { return true; }
}

/**
 * OAuth requests go through Auth, which passes Guzzle's own exception on. `$failure` decides how the request fails.
 */
class LookupErrorYouTube extends YouTube
{
    public static ?Closure $failure = null;

    // OAuth sources take their name from the class.
    public static function displayName(): string { return 'YouTube'; }
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        throw (self::$failure)(new Request($method, 'https://www.googleapis.com/' . $uri . '?' . http_build_query($options['query'] ?? [])));
    }
}

class LookupErrorVimeo extends Vimeo
{
    public static function displayName(): string { return 'Vimeo'; }
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        throw (LookupErrorYouTube::$failure)(new Request($method, 'https://api.vimeo.com/' . $uri));
    }
}

function lookupErrorQuota(RequestInterface $request): RequestException
{
    $body = '{"error":{"code":403,"message":"The request cannot be completed because you have exceeded your quota.","errors":[{"reason":"quotaExceeded"}]}}';

    // The same exception Guzzle's `http_errors` middleware throws, with its message naming the request.
    return RequestException::create($request, new Response(403, ['Content-Type' => 'application/json'], $body));
}

/**
 * Save `$source` available to a new Video Picker field, and run the callback.
 */
function withLookupErrorSource(object $source, callable $callback): void
{
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Lookup error ' . $suffix, 'handle' => 'lookupError' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $sources = VideoPicker::$plugin->getSources();
    $source->name = 'Lookup error ' . $suffix;
    $source->handle = 'lookupError' . $suffix;
    $source->enabled = true;
    $source->fields = [$field->uid];

    try {
        expect($sources->saveSource($source))->toBeTrue();
        $source = $sources->getSourceById($source->id);
        $source->clearLocalCache();
        $callback($field, $source);
    } finally {
        if ($source->id) {
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['like', 'videoUrl', 'lkperr']);
        LookupErrorYouTube::$failure = null;
    }
}

it('shows the provider’s reason when a credentials source refuses a pasted URL', function() {
    withLookupErrorSource(new LookupErrorWistia(['accessToken' => 'revoked']), function(VideoPickerField $field) {
        $url = 'https://home.wistia.com/medias/lkperr0001';
        $expected = 'Wistia API error: {"error":"Invalid access token"}';

        // What the field's lookup returns, and what the entry's save error copies.
        $lookup = VideoPicker::$plugin->getVideos()->getVideoByUrl($url, true, $field);
        $value = $field->normalizeValue($url . '?save=1');

        expect($lookup->getFirstError('url'))->toBe($expected)
            ->and($value->getFirstError('url'))->toBe($expected);
    });
});

it('shows the provider’s reason when an OAuth source refuses a pasted URL', function(object $source, string $url, string $provider) {
    LookupErrorYouTube::$failure = fn(RequestInterface $request) => lookupErrorQuota($request);

    withLookupErrorSource($source, function(VideoPickerField $field) use ($url, $provider) {
        $error = VideoPicker::$plugin->getVideos()->getVideoByUrl($url, true, $field)->getFirstError('url');

        expect($error)->toStartWith($provider . ' API error: {"error":{"code":403,')
            ->and($error)->toContain('exceeded your quota')
            ->and($error)->not->toContain('https://')
            ->and($error)->not->toContain('Client error');
    });
})->with([
    'YouTube' => [new LookupErrorYouTube(['clientId' => 'fixture', 'clientSecret' => 'fixture']), 'https://youtu.be/lkperr00001', 'YouTube'],
    'Vimeo unlisted link' => [new LookupErrorVimeo(['clientId' => 'fixture', 'clientSecret' => 'fixture']), 'https://vimeo.com/123456789/913062c8ff?lkperr', 'Vimeo'],
]);

it('shows Dailymotion’s reason when it refuses the access token for a pasted URL', function(int $status, string $body, string $expected) {
    $requests = [];
    $originalClient = Craft::$container->getDefinitions()[Client::class] ?? null;
    Craft::$container->set(Client::class, function($container, array $params) use ($status, $body, &$requests) {
        $config = $params[0] ?? [];
        $config['handler'] = HandlerStack::create(function(RequestInterface $request) use ($status, $body, &$requests) {
            $requests[] = $request->getMethod() . ' ' . $request->getUri();

            return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], $body));
        });

        return new Client($config);
    });

    try {
        // A new key and secret, so no access token is cached for them.
        $source = new LookupErrorDailymotion(['apiKey' => 'lkperr' . bin2hex(random_bytes(4)), 'apiSecret' => 'revoked']);

        withLookupErrorSource($source, function(VideoPickerField $field) use ($expected) {
            $video = VideoPicker::$plugin->getVideos()->getVideoByUrl('https://www.dailymotion.com/video/x8lkperr', true, $field);

            expect($video->getFirstError('url'))->toBe($expected);
        });

        expect(array_unique($requests))->toBe(['POST https://oauth2.dailymotion.com/v2/token']);
    } finally {
        $originalClient ? Craft::$container->set(Client::class, $originalClient) : Craft::$container->clear(Client::class);
    }
})->with([
    'refused' => [400, '{"error":"invalid_client","error_description":"Invalid client credentials."}', 'Dailymotion API error: {"error":"invalid_client","error_description":"Invalid client credentials."}'],
    'an error in a successful response' => [200, '{"error":"invalid_client","error_description":"Invalid client credentials."}', 'Dailymotion API error: Invalid client credentials.'],
    'no token in the response' => [200, '{}', 'Unable to connect to Dailymotion. Check your credentials.'],
]);

it('shows the status when the provider’s response is empty', function() {
    LookupErrorYouTube::$failure = fn(RequestInterface $request) => RequestException::create($request, new Response(502));

    withLookupErrorSource(new LookupErrorYouTube(['clientId' => 'fixture', 'clientSecret' => 'fixture']), function(VideoPickerField $field) {
        $video = VideoPicker::$plugin->getVideos()->getVideoByUrl('https://youtu.be/lkperr00004', true, $field);

        expect($video->getFirstError('url'))->toBe('YouTube API error: 502 Bad Gateway');
    });
});

it('says the provider couldn’t be reached when a request gets no response', function() {
    LookupErrorYouTube::$failure = fn(RequestInterface $request) => new ConnectException('cURL error 28: Operation timed out for ' . $request->getUri(), $request);

    withLookupErrorSource(new LookupErrorYouTube(['clientId' => 'fixture', 'clientSecret' => 'fixture']), function(VideoPickerField $field) {
        $video = VideoPicker::$plugin->getVideos()->getVideoByUrl('https://youtu.be/lkperr00002', true, $field);

        expect($video->getFirstError('url'))->toBe('Unable to connect to the provider.');
    });
});

it('keeps the message of a failure that isn’t a provider request', function() {
    LookupErrorYouTube::$failure = fn() => new RuntimeException('Unable to make an OAuth request without a stored token. Reconnect the integration and try again.');

    withLookupErrorSource(new LookupErrorYouTube(['clientId' => 'fixture', 'clientSecret' => 'fixture']), function(VideoPickerField $field) {
        $video = VideoPicker::$plugin->getVideos()->getVideoByUrl('https://youtu.be/lkperr00003', true, $field);

        expect($video->getFirstError('url'))->toBe('Unable to make an OAuth request without a stored token. Reconnect the integration and try again.');
    });
});
