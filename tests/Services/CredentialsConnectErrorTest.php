<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\Support\CpRequestContext;
use Tests\Support\NonAdminUser;
use craft\web\ErrorHandler as WebErrorHandler;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\CredentialsSource;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\sources\Dailymotion;
use verbb\videopicker\sources\Mux;

/**
 * Click Connect on a saved Mux source while Mux answers through `$handler`. Returns the action's response, or the
 * exception it leaves for Craft's error handler, which hides the message outside devMode.
 */
function videoPickerConnectMux(callable $handler, ?bool $showExceptionDetails = null): mixed
{
    return videoPickerConnectSource(new Mux([
        'name' => 'Connect error fixture',
        'handle' => 'connectError' . bin2hex(random_bytes(4)),
        'enabled' => true,
        'tokenId' => 'abc',
        'tokenSecret' => 'wrong',
    ]), $handler, $showExceptionDetails);
}

/**
 * Click Connect on a saved Dailymotion source. Its key and secret are new each time, so no access token is cached for
 * them and Connect starts with the token request.
 */
function videoPickerConnectDailymotion(callable $handler, ?bool $showExceptionDetails = null): mixed
{
    return videoPickerConnectSource(new Dailymotion([
        'name' => 'Connect error fixture',
        'handle' => 'connectError' . bin2hex(random_bytes(4)),
        'enabled' => true,
        'apiKey' => 'abc' . bin2hex(random_bytes(4)),
        'apiSecret' => 'wrong' . bin2hex(random_bytes(4)),
    ]), $handler, $showExceptionDetails);
}

function videoPickerConnectSource(CredentialsSource $source, callable $handler, ?bool $showExceptionDetails = null): mixed
{
    $sources = VideoPicker::$plugin->getSources();
    expect($sources->saveSource($source, false))->toBeTrue();

    $originalClient = Craft::$container->getDefinitions()[Client::class] ?? null;
    $originalErrorHandler = Craft::$app->getErrorHandler();
    Craft::$container->set(Client::class, fn($container, $params) => new Client(array_merge($params[0] ?? [], [
        'handler' => HandlerStack::create($handler),
    ])));

    if ($showExceptionDetails !== null) {
        // Web requests decide in Craft's web error handler whether exception details are shown.
        $errorHandler = new class extends WebErrorHandler {
            public bool $details = false;

            public function showExceptionDetails(): bool
            {
                return $this->details;
            }
        };
        $errorHandler->details = $showExceptionDetails;
        Craft::$app->set('errorHandler', $errorHandler);
    }

    NonAdminUser::loginWithPermissions(['videoPicker-sources', VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION]);

    try {
        CpRequestContext::activate('actions/video-picker/sources/check-connection');
        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setBodyParams(['sourceId' => $source->id]);

        try {
            return (new SourcesController('sources', VideoPicker::$plugin))->actionCheckConnection();
        } catch (Throwable $e) {
            return $e;
        }
    } finally {
        Craft::$app->set('errorHandler', $originalErrorHandler);
        Craft::$container->clear(Client::class);

        if ($originalClient !== null) {
            Craft::$container->set(Client::class, $originalClient);
        }

        $sources->deleteSourceById($source->id);
    }
}

function videoPickerConnectMessage(mixed $response): string
{
    expect($response)->toBeInstanceOf(craft\web\Response::class);

    return (string)($response->data['message'] ?? '');
}

describe('Connect errors on credentials sources', function() {
    it('shows the provider’s reason when the provider rejects the credentials', function() {
        $response = videoPickerConnectMux(fn(RequestInterface $request) => Create::promiseFor(new Response(401, ['Content-Type' => 'application/json'], '{"error":{"type":"unauthorized","messages":["Unauthorized request"]}}')));
        $message = videoPickerConnectMessage($response);

        expect($response->getStatusCode())->toBe(400)
            ->and($message)->toContain('Mux API error')
            ->and($message)->toContain('Unauthorized request')
            ->and($message)->not->toContain('.php');
    });

    it('shows the plugin’s reason when the response is not a valid answer', function() {
        $response = videoPickerConnectMux(fn(RequestInterface $request) => Create::promiseFor(new Response(200, [], '{}')));

        expect(videoPickerConnectMessage($response))->toBe('Unable to connect to Mux. Check your credentials.');
    });

    it('shows a generic reason when the provider sent no response', function() {
        $response = videoPickerConnectMux(fn(RequestInterface $request) => Create::rejectionFor(new ConnectException('cURL error 6: Could not resolve host: api.mux.com for https://api.mux.com/video/v1/assets?limit=1', $request)));
        $message = videoPickerConnectMessage($response);

        expect($message)->toBe('Unable to connect to the provider.')
            ->and($message)->not->toContain('api.mux.com');
    });

    it('shows the provider’s reason when Craft would hide exception details', function() {
        $response = videoPickerConnectMux(fn(RequestInterface $request) => Create::promiseFor(new Response(401, [], '{"error":{"messages":["Unauthorized request"]}}')), false);

        expect(videoPickerConnectMessage($response))->toContain('Unauthorized request');
    });

    it('leaves the full exception for Craft to show when exception details are on', function() {
        $response = videoPickerConnectMux(fn(RequestInterface $request) => Create::promiseFor(new Response(401, [], '{"error":{"messages":["Unauthorized request"]}}')), true);

        expect($response)->toBeInstanceOf(Exception::class)
            ->and($response->getMessage())->toContain('Unauthorized request')
            ->and($response->getMessage())->toContain('.php:');
    });
});

/**
 * Answer Dailymotion's access token request, which comes before its API request, so a wrong key or secret fails there.
 */
function videoPickerDailymotionToken(int $status, string $body, array &$requests): callable
{
    return function(RequestInterface $request) use ($status, $body, &$requests) {
        $requests[] = $request->getMethod() . ' ' . $request->getUri();

        return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], $body));
    };
}

describe('Connect errors on Dailymotion sources', function() {
    it('shows Dailymotion’s reason when it rejects the key or secret', function() {
        $requests = [];
        $response = videoPickerConnectDailymotion(videoPickerDailymotionToken(400, '{"error":"invalid_client","error_description":"Invalid client credentials."}', $requests), false);
        $message = videoPickerConnectMessage($response);

        expect($requests)->toBe(['POST https://oauth2.dailymotion.com/v2/token'])
            ->and($response->getStatusCode())->toBe(400)
            ->and($message)->toContain('Dailymotion API error')
            ->and($message)->toContain('invalid_client')
            ->and($message)->not->toContain('.php');
    });

    it('shows Dailymotion’s reason when the token response holds an error', function() {
        $requests = [];
        $response = videoPickerConnectDailymotion(videoPickerDailymotionToken(200, '{"error":"invalid_client","error_description":"Invalid client credentials."}', $requests), false);

        expect(videoPickerConnectMessage($response))->toBe('Dailymotion API error: Invalid client credentials.');
    });

    it('shows the plugin’s reason when the token response has no token', function() {
        $requests = [];
        $response = videoPickerConnectDailymotion(videoPickerDailymotionToken(200, '{}', $requests), false);

        expect(videoPickerConnectMessage($response))->toBe('Unable to connect to Dailymotion. Check your credentials.');
    });

    it('shows a generic reason when the token request got no response', function() {
        $response = videoPickerConnectDailymotion(fn(RequestInterface $request) => Create::rejectionFor(new ConnectException('cURL error 6: Could not resolve host: oauth2.dailymotion.com for https://oauth2.dailymotion.com/v2/token', $request)), false);
        $message = videoPickerConnectMessage($response);

        expect($message)->toBe('Unable to connect to the provider.')
            ->and($message)->not->toContain('dailymotion.com');
    });
});
