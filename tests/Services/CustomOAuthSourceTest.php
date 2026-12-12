<?php

declare(strict_types=1);

use craft\events\RegisterComponentTypesEvent;
use craft\web\Request;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use verbb\auth\base\ProviderTrait;
use verbb\auth\clients\vimeo\provider\Vimeo as SomeProvider;
use verbb\auth\models\Token;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\OAuthSource;
use verbb\videopicker\models\Video;
use verbb\videopicker\services\Sources;
use yii\base\Event;

// The provider wrapper from docs/developers/custom-sources.md. `SomeProvider` is a plain
// league/oauth2-client provider without Auth's trait, as a third-party package would ship.
class CustomOAuthSourceTestProvider extends SomeProvider
{
    use ProviderTrait;

    public function getBaseApiUrl(?Token $token): ?string
    {
        return 'https://api.provider.test/';
    }
}

// The documented source, trimmed to what the connect and request paths use. Only the
// stored token and HTTP transport are stubbed.
class CustomOAuthSourceTestSource extends OAuthSource
{
    public static array $requests = [];

    public static string $providerHandle = 'mySourceProvider';

    public static function displayName(): string
    {
        return 'My Source Provider';
    }

    public static function getOAuthProviderClass(): string
    {
        return CustomOAuthSourceTestProvider::class;
    }

    public function getVideoById(string $id): ?Video
    {
        $data = $this->request('GET', 'videos/' . $id);

        if ($data) {
            return new Video([
                'id' => $data['id'],
                'title' => $data['title'],
                'sourceHandle' => $this->handle,
            ]);
        }

        return null;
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
        return new Client([
            'handler' => HandlerStack::create(function(RequestInterface $request) {
                self::$requests[] = $request->getMethod() . ' ' . $request->getUri()->getHost() . $request->getUri()->getPath();

                return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{"id":"123","title":"Launch"}'));
            }),
        ]);
    }
}

it('connects and requests through a custom OAuth source built as documented', function() {
    $listener = function(RegisterComponentTypesEvent $event) {
        $event->types[] = CustomOAuthSourceTestSource::class;
    };
    Event::on(Sources::class, Sources::EVENT_REGISTER_SOURCE_TYPES, $listener);

    $sources = VideoPicker::$plugin->getSources();
    $handle = 'customOAuth' . bin2hex(random_bytes(4));
    $source = new CustomOAuthSourceTestSource([
        'name' => 'Custom OAuth ' . $handle,
        'handle' => $handle,
        'enabled' => true,
        'clientId' => 'fixture-id',
        'clientSecret' => 'fixture-secret',
    ]);
    $originalRequest = Craft::$app->getRequest();
    CustomOAuthSourceTestSource::$requests = [];

    try {
        expect($sources->getAllSourceTypes())->toContain(CustomOAuthSourceTestSource::class)
            ->and($sources->saveSource($source))->toBeTrue();

        $saved = $sources->getSourceByHandle($handle);

        // Connect builds the authorization URL from a web request.
        Craft::$app->set('request', new Request(['cookieValidationKey' => 'test', 'enableCsrfValidation' => false]));

        expect($saved->getAuthorizationUrlOptions())->toHaveKey('scope')
            ->and($saved->getAuthorizationUrl())->toStartWith('https://api.vimeo.com/oauth/authorize')
            ->and($saved->getGrant())->toBe('authorization_code')
            ->and($saved->getVideoById('123')?->title)->toBe('Launch')
            ->and(CustomOAuthSourceTestSource::$requests)->toBe(['GET api.provider.test/videos/123']);
    } finally {
        Craft::$app->set('request', $originalRequest);

        if ($source->id) {
            $sources->deleteSource($source);
        }

        Event::off(Sources::class, Sources::EVENT_REGISTER_SOURCE_TYPES, $listener);
    }
});
