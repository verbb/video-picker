<?php

declare(strict_types=1);

use Tests\Support\CpRequestContext;
use Tests\Support\NonAdminUser;
use verbb\auth\models\Token;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\AuthController;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\YouTube;

class OAuthCredentialsConfiguredTestConnected extends Vimeo
{
    public function getToken(): ?Token
    {
        return new Token(['providerType' => static::class, 'tokenType' => 'oauth2', 'accessToken' => 'fixture']);
    }
}

// A custom source whose provider takes a client ID on its own.
class OAuthCredentialsConfiguredTestPublicClient extends OAuthCredentialsConfiguredTestConnected
{
    public function isConfigured(): bool
    {
        return (bool)$this->getClientId();
    }
}

// A custom source that needs a setting of its own as well.
class OAuthCredentialsConfiguredTestStricter extends OAuthCredentialsConfiguredTestConnected
{
    public function isConfigured(): bool
    {
        return false;
    }
}

// A custom source that asks for a token with each request, such as with a client credentials grant, so there's nothing to connect.
class OAuthCredentialsConfiguredTestWithoutConnection extends Vimeo
{
    public static function supportsConnection(): bool
    {
        return false;
    }
}

const OAUTH_CONFIGURED_ID = 'VIDEO_PICKER_CONFIGURED_TEST_ID';
const OAUTH_CONFIGURED_SECRET = 'VIDEO_PICKER_CONFIGURED_TEST_SECRET';

function oauthConfiguredEnv(?string $id, ?string $secret): void
{
    foreach ([OAUTH_CONFIGURED_ID => $id, OAUTH_CONFIGURED_SECRET => $secret] as $name => $value) {
        if ($value === null) {
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        } else {
            putenv("$name=$value");
            $_SERVER[$name] = $value;
        }
    }
}

afterEach(fn() => oauthConfiguredEnv(null, null));

it('only counts an OAuth source as configured when its environment variables are set', function(string $type, ?string $id, ?string $secret, bool $configured) {
    oauthConfiguredEnv($id, $secret);
    $source = new $type(['clientId' => '$' . OAUTH_CONFIGURED_ID, 'clientSecret' => '$' . OAUTH_CONFIGURED_SECRET]);

    expect($source->isConfigured())->toBe($configured);
})->with(['YouTube' => YouTube::class, 'Vimeo' => Vimeo::class])->with([
    'both set' => ['id', 'secret', true],
    'neither set' => [null, null, false],
    'only the ID set' => ['id', null, false],
    'only the secret set' => [null, 'secret', false],
]);

it('counts literal OAuth credentials as configured', function() {
    expect((new Vimeo(['clientId' => 'id', 'clientSecret' => 'secret']))->isConfigured())->toBeTrue()
        ->and((new Vimeo(['clientId' => 'id']))->isConfigured())->toBeFalse()
        ->and((new Vimeo())->isConfigured())->toBeFalse();
});

it('keeps a connected OAuth source usable where its environment variables aren’t set', function() {
    $references = ['clientId' => '$' . OAUTH_CONFIGURED_ID, 'clientSecret' => '$' . OAUTH_CONFIGURED_SECRET];

    // Fields only show a source's saved videos while it's usable, and the saved token doesn't need the credentials.
    expect((new OAuthCredentialsConfiguredTestConnected($references))->isUsable())->toBeTrue()
        ->and((new OAuthCredentialsConfiguredTestConnected())->isUsable())->toBeFalse()
        ->and((new Vimeo($references))->isUsable())->toBeFalse()
        // While its credentials resolve, a custom source's own `isConfigured()` still decides.
        ->and((new OAuthCredentialsConfiguredTestPublicClient(['clientId' => 'id']))->isUsable())->toBeTrue()
        ->and((new OAuthCredentialsConfiguredTestStricter(['clientId' => 'id', 'clientSecret' => 'secret']))->isUsable())->toBeFalse();
});

it('keeps an OAuth source without a connection step usable', function() {
    $source = new OAuthCredentialsConfiguredTestWithoutConnection(['clientId' => 'id', 'clientSecret' => 'secret']);

    expect($source->isConnected())->toBeFalse()
        ->and($source->isUsable())->toBeTrue()
        ->and((new OAuthCredentialsConfiguredTestWithoutConnection())->isUsable())->toBeFalse();
});

it('keeps an OAuth source without a connection step usable where its environment variables aren’t set', function() {
    $source = new OAuthCredentialsConfiguredTestWithoutConnection(['clientId' => '$' . OAUTH_CONFIGURED_ID, 'clientSecret' => '$' . OAUTH_CONFIGURED_SECRET]);

    expect($source->isConfigured())->toBeFalse()
        ->and($source->isUsable())->toBeTrue();
});

it('refuses to connect an OAuth source without its credentials', function(string $type, array $settings) {
    $sources = VideoPicker::$plugin->getSources();
    $handle = 'unconfigured' . bin2hex(random_bytes(4));
    $source = new $type($settings + ['name' => $handle, 'handle' => $handle, 'enabled' => false]);
    expect($sources->saveSource($source))->toBeTrue();
    NonAdminUser::loginWithPermissions(['videoPicker-sources', VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION]);
    CpRequestContext::activate('actions/video-picker/auth/connect');
    $request = Craft::$app->getRequest();
    $request->getHeaders()->set('Accept', 'application/json');
    $request->setBodyParams(['source' => $handle]);

    try {
        $response = (new AuthController('auth', VideoPicker::$plugin))->actionConnect();

        expect($response->getStatusCode())->toBe(400)
            ->and($response->data['message'])->toBe('Provider credentials are not configured.');
    } finally {
        $sources->deleteSource($source);
    }
})->with([
    'YouTube, variables not set' => [YouTube::class, ['clientId' => '$' . OAUTH_CONFIGURED_ID, 'clientSecret' => '$' . OAUTH_CONFIGURED_SECRET]],
    'Vimeo, variables not set' => [Vimeo::class, ['clientId' => '$' . OAUTH_CONFIGURED_ID, 'clientSecret' => '$' . OAUTH_CONFIGURED_SECRET]],
    'YouTube, secret variable not set' => [YouTube::class, ['clientId' => 'id', 'clientSecret' => '$' . OAUTH_CONFIGURED_SECRET]],
    'YouTube, empty' => [YouTube::class, []],
]);
