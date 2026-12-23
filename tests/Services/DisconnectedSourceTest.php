<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\auth\Auth;
use verbb\auth\exceptions\OAuthTokenRefreshException;
use verbb\auth\models\Token;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\OAuthSource;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\YouTube;

use craft\web\View;

/** Answers in-process: Google refuses the refresh token, and the API returns no videos. */
trait DisconnectedSourceClient
{
    public static array $hosts = [];

    public function getClient(): Client
    {
        $config = parent::getClient()->getConfig();
        $config['handler'] = HandlerStack::create(function(RequestInterface $request) {
            self::$hosts[] = $request->getUri()->getHost();
            $refresh = $request->getMethod() === 'POST';

            return Create::promiseFor(new Response($refresh ? 400 : 200, ['Content-Type' => 'application/json'], $refresh
                ? '{"error":"invalid_grant","error_description":"Token has been expired or revoked."}'
                : '{"items":[]}'));
        });

        return new Client($config);
    }
}

class DisconnectedYouTube extends YouTube
{
    use DisconnectedSourceClient;

    public static function displayName(): string
    {
        return 'YouTube';
    }
}

// Vimeo's tokens don't expire, so this stands in for any OAuth source whose lookup goes through `cachedVideoRequest()`.
class DisconnectedVimeo extends Vimeo
{
    public static function displayName(): string
    {
        return 'Vimeo';
    }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        Auth::getInstance()->getTokens()->deleteTokenByOwnerReference('video-picker', (string)$this->id);

        throw new OAuthTokenRefreshException('Refused.');
    }
}

function withDisconnectedSource(OAuthSource $source, ?int $expires, callable $callback): void
{
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Disconnected ' . $suffix, 'handle' => 'disconnected' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $sources = VideoPicker::$plugin->getSources();
    [$source->name, $source->handle, $source->enabled, $source->fields] = ['Channel ' . $suffix, 'channel' . $suffix, true, [$field->uid]];
    [$source->clientId, $source->clientSecret] = ['fixture', 'fixture'];

    try {
        expect($sources->saveSource($source))->toBeTrue();

        if ($expires) {
            expect(Auth::getInstance()->getTokens()->saveToken(new Token([
                'ownerHandle' => 'video-picker', 'reference' => (string)$source->id, 'providerType' => get_class($source),
                'tokenType' => Token::TOKEN_TYPE_OAUTH2, 'accessToken' => 'old', 'refreshToken' => 'rt', 'expires' => (string)$expires,
            ])))->toBeTrue();
        }

        $callback($sources->getSourceById($source->id), $field, "“{$source->name}” isn’t connected, so its videos can’t be loaded. Someone who manages sources needs to connect it.");
    } finally {
        if ($source->id) {
            Auth::getInstance()->getTokens()->deleteTokenByOwnerReference('video-picker', (string)$source->id);
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
    }
}

it('keeps a page rendering when the provider refuses the token after isUsable()', function(string $lookup) {
    withDisconnectedSource(new DisconnectedYouTube(), time() - 60, function(OAuthSource $source) use ($lookup) {
        DisconnectedYouTube::$hosts = [];
        expect($source->isUsable())->toBeTrue();

        $template = '{% set result = source.isUsable() ? source.' . $lookup . ' : null %}{{ result ? "found" : "rendered" }}';

        for ($i = 0; $i < 2; $i++) {
            expect(Craft::$app->getView()->renderString($template, ['source' => $source], View::TEMPLATE_MODE_SITE))->toBe('rendered');
        }

        expect(DisconnectedYouTube::$hosts)->toHaveCount(1)
            ->and($source->isUsable())->toBeFalse();
    });
})->with([
    'video' => ["getVideoById('jfKfPfyJRdk')"],
    'collection' => ["getVideos('uploads', {}, 12)"],
]);

it('keeps a page rendering when it makes several lookups after one `isUsable()` check', function() {
    withDisconnectedSource(new DisconnectedYouTube(), time() - 60, function(OAuthSource $source) {
        $template = "{% if source.isUsable() %}{% for id in ['jfKfPfyJRdk', 'jfKfPfyJRdj'] %}[{{ source.getVideoById(id) ? 'found' }}]{% endfor %}{{ source.getVideos('uploads') | length }}{{ source.getVideos('likes') | length }}{% endif %}";

        expect(Craft::$app->getView()->renderString($template, ['source' => $source], View::TEMPLATE_MODE_SITE))->toBe('[][]00')
            ->and($source->getVideoByUrl('https://vimeo.com/7788990013'))->toBeNull();
    });
});

it('still throws every other provider failure', function() {
    withDisconnectedSource(new DisconnectedVimeo(), null, function(OAuthSource $source) {
        $failing = new class (['id' => $source->id, 'uid' => $source->uid]) extends Vimeo {
            public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
            {
                throw new RuntimeException('Quota exceeded.');
            }
        };

        expect(fn() => $failing->getVideoById('7788990014'))->toThrow(RuntimeException::class, 'Quota exceeded.')
            ->and(fn() => $failing->getVideos('uploads'))->toThrow(RuntimeException::class, 'Quota exceeded.');
    });
});

it('keeps the provider’s own error for an OAuth source with no connection step', function() {
    $source = new class (['id' => 0, 'name' => 'No step', 'handle' => 'noStep']) extends Vimeo {
        public static function supportsConnection(): bool
        {
            return false;
        }

        public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
        {
            throw new RuntimeException('Quota exceeded.');
        }
    };

    expect($source->getVideoByUrl('https://vimeo.com/7788990015')->getFirstError('url'))->toBe('Quota exceeded.');
});

it('names the source that saved the video when several are disconnected', function() {
    withDisconnectedSource(new DisconnectedYouTube(), null, function(OAuthSource $first, VideoPickerField $field, string $expectedFirst) {
        withDisconnectedSource(new DisconnectedYouTube(), null, function(OAuthSource $second, VideoPickerField $otherField, string $expected) use ($field, $expectedFirst) {
            $url = 'https://youtu.be/dscnnct0005';
            $second->fields = [$field->uid];
            expect(VideoPicker::$plugin->getSources()->saveSource($second))->toBeTrue()
                ->and($field->normalizeValue($url)->getFirstError('url'))->toBe($expectedFirst);

            try {
                VideoPicker::$plugin->getVideos()->saveVideo(new Video(['id' => 'dscnnct0005', 'url' => $url, 'title' => 'Saved', 'sourceHandle' => $second->handle]));

                foreach ([$url, 'https://www.youtube.com/watch?v=dscnnct0005'] as $value) {
                    expect($field->normalizeValue($value)->getFirstError('url'))->toBe($expected);
                }
            } finally {
                VideoRecord::deleteAll(['videoUrl' => $url]);
            }
        });
    });
});

it('doesn’t blame the connection for text that isn’t a URL', function() {
    withDisconnectedSource(new DisconnectedYouTube(), null, function(OAuthSource $source, VideoPickerField $field) {
        expect($field->normalizeValue('<iframe src="https://www.youtube.com/embed/dscnnct0004"></iframe>')->getFirstError('url'))->toBe('Unable to find the video.');
    });
});

it('names the source when the provider refuses its token during a URL lookup', function(OAuthSource $source, string $url) {
    withDisconnectedSource($source, time() - 60, function(OAuthSource $source, VideoPickerField $field, string $expected) use ($url) {
        expect($source->getVideoByUrl($url)?->getFirstError('url'))->toBe($expected)
            ->and($field->normalizeValue($url)->getFirstError('url'))->toBe($expected);
    });
})->with([
    'YouTube' => [new DisconnectedYouTube(), 'https://youtu.be/dscnnct0001'],
    'Vimeo' => [new DisconnectedVimeo(), 'https://vimeo.com/7788990011'],
    'unlisted Vimeo' => [new DisconnectedVimeo(), 'https://vimeo.com/7788990012/913062c8ff'],
]);

it('names the disconnected source on a field’s video, with or without a scheme', function(string $url) {
    withDisconnectedSource(new DisconnectedYouTube(), null, function(OAuthSource $source, VideoPickerField $field, string $expected) use ($url) {
        expect($field->normalizeValue($url)->getFirstError('url'))->toBe($expected);
    });
})->with(['https://youtu.be/dscnnct0002', 'youtu.be/dscnnct0002']);

it('still says a video can’t be found when a connected source has looked for it', function() {
    withDisconnectedSource(new DisconnectedYouTube(), time() + 3600, function(OAuthSource $source, VideoPickerField $field) {
        expect($source->getVideoByUrl('https://youtu.be/dscnnct0003'))->toBeNull()
            ->and($field->normalizeValue('https://youtu.be/dscnnct0003')->getFirstError('url'))->toBe('Unable to find the video.')
            ->and($field->normalizeValue('not a video')->getFirstError('url'))->toBe('Unable to find the video.');
    });
});

it('asks for a reconnect only when a connected source’s client ID changes', function(array $settings, bool $connected, string $expected) {
    withDisconnectedSource(new DisconnectedYouTube(), $connected ? time() + 3600 : null, function(OAuthSource $source) use ($settings, $connected, $expected) {
        CpRequestContext::activate('actions/video-picker/sources/save');
        Craft::$app->getRequest()->setBodyParams([
            'sourceId' => $source->id, 'type' => get_class($source), 'name' => $source->name, 'handle' => $source->handle,
            'enabled' => true, 'fields' => $source->fields,
            'types' => [get_class($source) => array_merge(['clientId' => 'fixture', 'clientSecret' => 'fixture'], $settings)],
        ]);
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);

        $controller = new class ('sources', VideoPicker::$plugin) extends SourcesController {
            public ?string $notice = null;

            public function asModelSuccess($model, ?string $message = null, ?string $modelName = null, array $data = [], ?string $redirect = null): \yii\web\Response
            {
                $this->notice = $message;

                return new \craft\web\Response();
            }
        };
        $controller->actionSave();

        expect($controller->notice)->toBe($expected)
            ->and(VideoPicker::$plugin->getSources()->getSourceById($source->id)->isConnected())->toBe($connected);
    });
})->with([
    'client ID' => [['clientId' => 'other'], true, 'Source saved. Its client ID changed, so disconnect the source and connect it again.'],
    'client secret' => [['clientSecret' => 'other'], true, 'Source saved.'],
    'client ID while disconnected' => [['clientId' => 'other'], false, 'Source saved.'],
]);
