<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Vimeo;

/**
 * Stands in for the page lookup of a Vimeo custom URL. Each call is a fresh lookup, as after
 * the discovery cache has expired.
 */
class AliasDiscoveryVideos extends Videos
{
    public static ?string $outage = null;

    public function getEmbedData(string $url): array
    {
        if (self::$outage === 'no response') {
            return ['error' => 'Unable to fetch embed data for “' . $url . '”: “Connection timed out”'];
        }

        // A 503 page is returned rather than thrown, so discovery succeeds with no provider player.
        if (self::$outage === 'error status') {
            return [
                'title' => 'Service Unavailable',
                'url' => $url,
                'code' => '<iframe src="' . $url . '"></iframe>',
                'hasProviderCode' => false,
            ];
        }

        return [
            'title' => 'Launch film',
            'url' => $url,
            'code' => '<iframe src="https://player.vimeo.com/video/864209753?app_id=122963" allowfullscreen></iframe>',
            'hasProviderCode' => true,
        ];
    }
}

class AliasDiscoveryVimeo extends Vimeo
{
    public static int $requests = 0;

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        self::$requests++;

        return ['uri' => '/videos/864209753', 'link' => 'https://vimeo.com/864209753', 'name' => 'Launch film', 'privacy' => ['view' => 'anybody'], 'duration' => 30];
    }
}

function withAliasDiscoveryFixture(callable $callback): void
{
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $alias = 'https://vimeo.com/studio' . $suffix . '/launch-film';
    $field = new VideoPickerField(['name' => 'Alias discovery ' . $suffix, 'handle' => 'aliasDiscovery' . $suffix]);
    $other = new VideoPickerField(['name' => 'Alias discovery other ' . $suffix, 'handle' => 'aliasDiscoveryOther' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue()
        ->and(Craft::$app->getFields()->saveField($other))->toBeTrue();
    $sources = VideoPicker::$plugin->getSources();
    $source = new AliasDiscoveryVimeo(['name' => 'Alias discovery ' . $suffix, 'handle' => 'aliasDiscovery' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);
    AliasDiscoveryVideos::$outage = null;
    AliasDiscoveryVimeo::$requests = 0;

    try {
        expect($sources->saveSource($source))->toBeTrue();
        Craft::$app->getCache()->flush();
        $callback($alias, $field, $other, $source);
    } finally {
        AliasDiscoveryVideos::$outage = null;

        if ($source->id) {
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
        Craft::$app->getFields()->deleteField($other);
        VideoRecord::deleteAll(['videoUrl' => [$alias, 'https://vimeo.com/864209753']]);
        Craft::$app->getCache()->flush();
    }
}

it('keeps a field value stored as a custom URL working when its page can’t be fetched', function(string $outage) {
    withAliasDiscoveryFixture(function(string $alias, VideoPickerField $field, VideoPickerField $other, AliasDiscoveryVimeo $source) use ($outage) {
        expect((new AliasDiscoveryVideos())->getVideoByUrl($alias, false, $field)->url)->toBe('https://vimeo.com/864209753');

        // The page lookup fails later, while the video's saved copy is still current. Each read is a new lookup.
        AliasDiscoveryVideos::$outage = $outage;

        for ($i = 0; $i < 2; $i++) {
            $video = (new AliasDiscoveryVideos())->getVideoByUrl($alias, false, $field);

            expect($video->hasErrors())->toBeFalse()
                ->and($video->title)->toBe('Launch film')
                ->and($video->url)->toBe('https://vimeo.com/864209753')
                ->and($video->sourceHandle)->toBe($source->handle);
        }

        expect(AliasDiscoveryVimeo::$requests)->toBe(1)
            ->and(VideoRecord::findOne(['videoUrl' => $alias]))->toBeNull();

        // A field that can't use the source still can't resolve the URL.
        expect((new AliasDiscoveryVideos())->getVideoByUrl($alias, false, $other)->hasErrors('url'))->toBeTrue();
    });
})->with(['no response', 'error status']);

it('forgets where a custom URL landed when it’s cleared from the utility', function() {
    withAliasDiscoveryFixture(function(string $alias, VideoPickerField $field) {
        expect((new AliasDiscoveryVideos())->getVideoByUrl($alias, false, $field)->hasErrors())->toBeFalse()
            ->and((new AliasDiscoveryVideos())->clearVideoCache($alias))->toBeTrue();

        AliasDiscoveryVideos::$outage = 'no response';

        expect((new AliasDiscoveryVideos())->getVideoByUrl($alias, false, $field)->hasErrors('url'))->toBeTrue();
    });
});
