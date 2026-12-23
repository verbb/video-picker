<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\helpers\EmbedUrl;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\YouTube;
use verbb\videopicker\variables\VideoPickerVariable;

class SchemelessUrlYouTube extends YouTube
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        $id = (string)($options['query']['id'] ?? '');

        return ['items' => [['id' => $id, 'snippet' => ['title' => 'Stub ' . $id, 'publishedAt' => '2026-09-16T00:00:00Z'], 'contentDetails' => ['duration' => 'PT1M'], 'status' => ['privacyStatus' => 'public']]]];
    }
}

/** An account that doesn't own the unlisted video, so only its ID with the privacy hash finds it. */
class SchemelessUrlVimeo extends Vimeo
{
    public static array $uris = [];

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        self::$uris[] = $uri;

        return match ($uri) {
            'videos/556600001' => ['uri' => '/videos/556600001', 'link' => 'https://vimeo.com/acme/promo', 'name' => 'Custom URL video'],
            'videos/556600002:913062c8ff' => ['uri' => '/videos/556600002:913062c8ff', 'link' => 'https://vimeo.com/556600002/913062c8ff', 'name' => 'Unlisted video', 'privacy' => ['view' => 'unlisted']],
            default => throw new RuntimeException('The requested video couldn’t be found.'),
        };
    }
}

/** Stands in for the page lookup of a full URL. An address without a scheme goes to the real method, which refuses it before any request. */
class SchemelessUrlVideos extends Videos
{
    public static array $urls = [];

    public function getEmbedData(string $url): array
    {
        self::$urls[] = $url;

        if (!str_starts_with($url, 'https://')) {
            return parent::getEmbedData($url);
        }

        $player = str_contains($url, 'vimeo.com/') ? 'https://player.vimeo.com/video/556600001' : 'https://player.example.com/embed/1';

        return ['title' => 'Discovered', 'url' => $url, 'code' => '<iframe src="' . $player . '" allowfullscreen></iframe>', 'hasProviderCode' => true];
    }
}

function withSchemelessVimeo(callable $callback): void
{
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $plugin = VideoPicker::$plugin;
    $sources = $plugin->getSources();
    $original = $plugin->get('videos');
    $field = new VideoPickerField(['name' => 'Schemeless ' . $suffix, 'handle' => 'schemeless' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $source = new SchemelessUrlVimeo(['name' => 'Schemeless ' . $suffix, 'handle' => 'schemeless' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);

    try {
        expect($sources->saveSource($source))->toBeTrue();
        $plugin->set('videos', new SchemelessUrlVideos());
        SchemelessUrlVideos::$urls = SchemelessUrlVimeo::$uris = [];
        $callback($field, $source);
    } finally {
        $plugin->set('videos', $original);

        if ($source->id) {
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['or', ['like', 'videoUrl', '5566000'], ['like', 'videoUrl', 'videos.example.com/schemeless']]);
    }
}

it('saves URLs the field preview resolves without a scheme or with non-ASCII characters', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Schemeless ' . $suffix, 'handle' => 'schemeless' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $source = new SchemelessUrlYouTube(['name' => 'Schemeless ' . $suffix, 'handle' => 'schemeless' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();

    try {
        foreach ([
            'www.youtube.com/watch?v=schemeUrl01' => 'https://youtu.be/schemeUrl01',
            'youtu.be/schemeUrl02' => 'https://youtu.be/schemeUrl02',
            'youtube.com/watch?v=schemeUrl03' => 'https://youtu.be/schemeUrl03',
            'https://www.youtube.com/watch?v=schemeUrl04&ab_channel=Café' => 'https://youtu.be/schemeUrl04',
            'https://www.youtube.com/watch?v=schemeUrl05' => 'https://youtu.be/schemeUrl05',
        ] as $url => $saved) {
            $video = $field->normalizeValue($url, null);

            expect($video->getErrors())->toBe([])
                ->and($video->title)->toBe('Stub ' . substr($saved, -11))
                ->and($field->serializeValue($video, null))->toBe($saved);
        }

        // Text that isn't a URL is still refused.
        expect($field->normalizeValue('not a video', null)->getFirstError('url'))->toBe('Unable to find the video.');
    } finally {
        VideoPicker::$plugin->getSources()->deleteSource($source);
        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['like', 'videoUrl', 'schemeUrl']);
    }
});

it('looks up a URL without a scheme that no source recognises', function(string $typed, string $saved, bool $generic) {
    withSchemelessVimeo(function(VideoPickerField $field) use ($typed, $saved, $generic) {
        $video = $field->normalizeValue($typed);

        expect($video->getErrors())->toBe([])
            ->and($video->generic)->toBe($generic)
            ->and($field->serializeValue($video))->toBe($saved)
            ->and(SchemelessUrlVideos::$urls)->toBe(['https://' . $typed]);

        // The utility finds the same video by the address as it was typed.
        expect(VideoPicker::$plugin->getVideos()->clearVideoCache($generic ? $typed : substr($saved, 8)))->toBeTrue()
            ->and(VideoRecord::findOne(['videoUrl' => $saved]))->toBeNull();
    });
})->with([
    'Vimeo custom URL' => ['vimeo.com/acme/promo', 'https://vimeo.com/556600001', false],
    'provider without a source' => ['videos.example.com/schemeless/1', 'https://videos.example.com/schemeless/1', true],
]);

it('keeps the privacy hash of an unlisted Vimeo link without a scheme', function(string $url) {
    withSchemelessVimeo(function(VideoPickerField $field, SchemelessUrlVimeo $source) use ($url) {
        $video = $field->normalizeValue($url);

        expect($video->getErrors())->toBe([])
            ->and($field->serializeValue($video))->toBe('https://vimeo.com/556600002/913062c8ff')
            ->and(SchemelessUrlVimeo::$uris)->toBe(['videos/556600002:913062c8ff']);

        // Templates look a stored address up without the field.
        $source->clearLocalCache();
        VideoRecord::deleteAll(['like', 'videoUrl', '556600002']);
        VideoPicker::$plugin->set('videos', new SchemelessUrlVideos());

        expect((new VideoPickerVariable())->getVideoByUrl($url)?->title)->toBe('Unlisted video');
    });
})->with([
    'vimeo.com' => ['vimeo.com/556600002/913062c8ff'],
    'www.vimeo.com' => ['www.vimeo.com/556600002/913062c8ff'],
]);

it('only adds a scheme to an address that starts with a domain name', function(string $value, string $expected) {
    expect(EmbedUrl::addMissingScheme($value))->toBe($expected);
})->with([
    ['vimeo.com/acme/promo', 'https://vimeo.com/acme/promo'],
    ['videos.example.com:8443/watch', 'https://videos.example.com:8443/watch'],
    ['https://vimeo.com/123', 'https://vimeo.com/123'],
    ['http://vimeo.com/123', 'http://vimeo.com/123'],
    ['//www.youtube.com/embed/abcdefghijk', '//www.youtube.com/embed/abcdefghijk'],
    ['<iframe src="https://www.youtube.com/embed/abcdefghijk"></iframe>', '<iframe src="https://www.youtube.com/embed/abcdefghijk"></iframe>'],
    ['not a video', 'not a video'],
    ['', ''],
]);
