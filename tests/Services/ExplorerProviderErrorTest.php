<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use craft\elements\GlobalSet;
use craft\fieldlayoutelements\CustomField;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\web\ErrorHandler as WebErrorHandler;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\Source;
use verbb\videopicker\controllers\VideosController;
use verbb\videopicker\errors\ProviderException;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\sources\CloudflareStream;
use verbb\videopicker\sources\Wistia;
use verbb\videopicker\sources\YouTube;

use verbb\auth\exceptions\OAuthTokenRefreshException;

// A connected Wistia source whose key the provider no longer accepts, such as after it was rotated at Wistia.
class ExplorerProviderErrorWistia extends Wistia
{
    public function isConnected(): bool
    {
        return true;
    }
}

class ExplorerProviderErrorCloudflare extends CloudflareStream
{
    public function isConnected(): bool
    {
        return true;
    }
}

// A connected YouTube source whose token Google refuses on the next request, which makes Auth delete the token.
class ExplorerProviderErrorYouTube extends YouTube
{
    public static bool $connected = true;

    public function isConfigured(): bool
    {
        return true;
    }
    public function isConnected(): bool
    {
        return self::$connected;
    }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        self::$connected = false;

        throw new OAuthTokenRefreshException('Refused.');
    }
}

// A connected YouTube source whose requests fail with whatever Auth's client throws.
class ExplorerFailingYouTube extends YouTube
{
    public static ?Throwable $error = null;

    public function isConfigured(): bool
    {
        return true;
    }
    public function isConnected(): bool
    {
        return true;
    }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        throw self::$error;
    }
}

/**
 * Call a Browse videos action while the provider answers every request with `$answer` (by default, Wistia with a 401),
 * with Craft's web error handler showing or hiding exception details. Returns the action's response, or the exception
 * it leaves for Craft's error handler.
 */
function videoPickerExplorerProviderError(string $action, array $params, bool $showExceptionDetails, ?Source $source = null, ?Response $answer = null): mixed
{
    $source ??= new ExplorerProviderErrorWistia(['accessToken' => 'rotated']);
    $answer ??= new Response(401, ['Content-Type' => 'application/json'], '{"error":"Invalid credentials"}');
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Explorer provider error', 'handle' => 'explorerError' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $layout = new FieldLayout(['type' => GlobalSet::class]);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)]])]);
    expect(Craft::$app->getFields()->saveLayout($layout))->toBeTrue();
    $set = new GlobalSet(['name' => 'Explorer provider error', 'handle' => 'explorerError' . $suffix, 'fieldLayoutId' => $layout->id]);
    $set->setFieldLayout($layout);
    $sources = VideoPicker::$plugin->getSources();
    [$source->name, $source->handle, $source->enabled, $source->fields] = ['Refused ' . $suffix, 'refused' . $suffix, true, [$field->uid]];

    $originalClient = Craft::$container->getDefinitions()[Client::class] ?? null;
    $originalErrorHandler = Craft::$app->getErrorHandler();
    Craft::$container->set(Client::class, fn($container, $params) => new Client(array_merge($params[0] ?? [], [
        'handler' => HandlerStack::create(fn() => Create::promiseFor($answer)),
    ])));

    $errorHandler = new class () extends WebErrorHandler {
        public bool $details = false;

        public function showExceptionDetails(): bool
        {
            return $this->details;
        }
    };
    $errorHandler->details = $showExceptionDetails;
    Craft::$app->set('errorHandler', $errorHandler);

    try {
        expect($sources->saveSource($source))->toBeTrue()
            ->and(Craft::$app->getGlobals()->saveSet($set))->toBeTrue();
        CpRequestContext::activate('actions/video-picker/videos/' . $action);
        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setBodyParams(['fieldId' => $field->id, 'elementId' => $set->id, 'siteId' => $set->siteId] + array_map(fn($value) => $value === '{source}' ? $source->handle : $value, $params));
        $controller = new VideosController('videos', VideoPicker::$plugin);

        try {
            return $action === 'get-sources' ? $controller->actionGetSources() : $controller->actionGetVideos();
        } catch (Throwable $e) {
            return $e;
        }
    } finally {
        Craft::$app->set('errorHandler', $originalErrorHandler);
        Craft::$container->clear(Client::class);

        if ($originalClient !== null) {
            Craft::$container->set(Client::class, $originalClient);
        }

        Craft::$app->getRequest()->setIsCpRequest(false);

        if ($set->id) {
            Craft::$app->getGlobals()->deleteSet($set);
        }

        if ($source->id) {
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
    }
}

describe('Browse videos provider errors', function() {
    it('shows the provider’s reason when Craft would hide exception details', function(string $action, array $params) {
        $response = videoPickerExplorerProviderError($action, $params, false);

        expect($response)->toBeInstanceOf(craft\web\Response::class);
        $message = (string)($response->data['message'] ?? '');

        expect($response->getStatusCode())->toBe(400)
            ->and($message)->toContain('Wistia API error')
            ->and($message)->toContain('Invalid credentials')
            ->and($message)->not->toContain('.php');
    })->with([
        'a collection' => ['get-videos', ['source' => '{source}', 'method' => 'medias', 'options' => []]],
        'a search' => ['get-videos', ['source' => '{source}', 'method' => 'search', 'options' => ['q' => 'cats']]],
        'the source’s collections' => ['get-sources', ['hydrate' => '{source}', 'refresh' => true]],
    ]);

    it('shows Cloudflare’s reason when it refuses a request in a 200 response', function(string $method, array $options) {
        $source = new ExplorerProviderErrorCloudflare(['accountId' => 'fixture', 'apiToken' => 'fixture']);
        $answer = new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"errors":[{"code":10000,"message":"Stream is not enabled for this account"}],"result":null}');
        $response = videoPickerExplorerProviderError('get-videos', ['source' => '{source}', 'method' => $method, 'options' => $options], false, $source, $answer);

        expect($response)->toBeInstanceOf(craft\web\Response::class)
            ->and($response->getStatusCode())->toBe(400)
            ->and($response->data['message'] ?? null)->toBe('Stream is not enabled for this account');
    })->with([
        'a collection' => ['videos', []],
        'a search' => ['search', ['q' => 'cats']],
    ]);

    it('asks for the source to be connected when the provider refuses its token', function(string $action, array $params) {
        ExplorerProviderErrorYouTube::$connected = true;
        $source = new ExplorerProviderErrorYouTube(['clientId' => 'fixture', 'clientSecret' => 'fixture']);
        $response = videoPickerExplorerProviderError($action, $params, true, $source);

        expect($response)->toBeInstanceOf(craft\web\Response::class)
            ->and($response->getStatusCode())->toBe(400)
            ->and($response->data['message'] ?? null)->toBe("“{$source->name}” isn’t connected, so its videos can’t be loaded. Someone who manages sources needs to connect it.");
    })->with([
        'a collection' => ['get-videos', ['source' => '{source}', 'method' => 'uploads', 'options' => []]],
        'a search' => ['get-videos', ['source' => '{source}', 'method' => 'search', 'options' => ['q' => 'cats']]],
        'the source’s collections' => ['get-sources', ['hydrate' => '{source}', 'refresh' => true]],
    ]);

    it('names an OAuth source when its request fails', function(string $action, array $params, Throwable $error) {
        ExplorerFailingYouTube::$error = $error;
        $source = new ExplorerFailingYouTube(['clientId' => 'fixture', 'clientSecret' => 'fixture']);
        $response = videoPickerExplorerProviderError($action, $params, false, $source);

        expect($response)->toBeInstanceOf(craft\web\Response::class)
            ->and($response->getStatusCode())->toBe(400)
            ->and($response->data['message'] ?? null)->toBe("Unable to load videos from “{$source->name}”.");

        expect(videoPickerExplorerProviderError($action, $params, true, new ExplorerFailingYouTube(['clientId' => 'fixture', 'clientSecret' => 'fixture'])))->toBe($error);
    })->with([
        'a collection' => ['get-videos', ['source' => '{source}', 'method' => 'uploads', 'options' => []]],
        'the source’s collections' => ['get-sources', ['hydrate' => '{source}', 'refresh' => true]],
    ])->with([
        'a used-up quota' => fn() => new ClientException('quotaExceeded', new Request('GET', 'youtube/v3/channels'), new Response(403, [], '{"error":{"message":"quotaExceeded"}}')),
        'a missing token' => fn() => new Exception('Unable to make an OAuth request without a stored token.'),
    ]);

    it('leaves the full exception for Craft to show when exception details are on', function() {
        $response = videoPickerExplorerProviderError('get-videos', ['source' => '{source}', 'method' => 'medias', 'options' => []], true);

        expect($response)->toBeInstanceOf(ProviderException::class)
            ->and($response->getMessage())->toContain('Invalid credentials')
            ->and($response->getMessage())->toContain('.php:');
    });
});
