<?php

declare(strict_types=1);

use craft\helpers\Json;
use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Vimeo;

/**
 * Stands in for the remote page lookup and keeps its result in the real embed cache, so a
 * lookup that bypasses that cache counts as another remote fetch.
 */
class GenericRowSourceAddedVideos extends Videos
{
    public static int $remote = 0;

    public function getEmbedData(string $url): array
    {
        $key = (new ReflectionMethod(Videos::class, '_embedCacheKey'))->invoke($this, $url, VideoPicker::$plugin->getSettings());

        if (is_array($cached = Craft::$app->getCache()->get($key))) {
            return $cached;
        }

        self::$remote++;
        $data = [
            'title' => 'Launch film',
            'url' => $url,
            'code' => '<iframe src="https://player.vimeo.com/video/135792468" allowfullscreen></iframe>',
            'hasProviderCode' => true,
        ];
        Craft::$app->getCache()->set($key, $data, 3600);

        return $data;
    }
}

class GenericRowSourceAddedVimeo extends Vimeo
{
    public static int $requests = 0;
    public static bool $fail = false;

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        self::$requests++;

        if (self::$fail) {
            throw new RuntimeException('API error: rate limited');
        }

        return ['uri' => '/videos/135792468', 'link' => 'https://vimeo.com/135792468', 'name' => 'Launch film', 'privacy' => ['view' => 'anybody'], 'duration' => 30];
    }
}

it('stops looking up an expired generic video again once its URL lands on a new source', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $alias = 'https://vimeo.com/studio' . $suffix . '/launch-film';
    $field = new VideoPickerField(['name' => 'Generic row ' . $suffix, 'handle' => 'genericRow' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $sources = VideoPicker::$plugin->getSources();
    $source = new GenericRowSourceAddedVimeo(['name' => 'Generic row ' . $suffix, 'handle' => 'genericRow' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);
    GenericRowSourceAddedVideos::$remote = 0;
    GenericRowSourceAddedVimeo::$requests = 0;
    GenericRowSourceAddedVimeo::$fail = false;

    try {
        // Saved while no source handled Vimeo, so it was kept as a generic video.
        Craft::$app->getCache()->flush();
        expect((new GenericRowSourceAddedVideos())->getVideoByUrl($alias, false, $field)->generic)->toBeTrue()
            ->and(Json::decode(VideoRecord::findOne(['videoUrl' => $alias])->data)['generic'] ?? false)->toBeTrue();

        // A Vimeo source is added later, then the generic copy's Video Cache Duration ends.
        expect($sources->saveSource($source))->toBeTrue();
        VideoRecord::updateAll(['expiresAt' => '2020-01-01 00:00:00'], ['videoUrl' => $alias]);
        GenericRowSourceAddedVideos::$remote = 0;

        // Each read is a new request. Only the first one after expiry fetches the page again.
        for ($i = 0; $i < 3; $i++) {
            $video = (new GenericRowSourceAddedVideos())->getVideoByUrl($alias, false, $field);

            expect($video->hasErrors())->toBeFalse()
                ->and($video->generic)->toBeFalse()
                ->and($video->url)->toBe('https://vimeo.com/135792468')
                ->and($video->sourceHandle)->toBe($source->handle);
        }

        expect(GenericRowSourceAddedVideos::$remote)->toBe(1)
            ->and(GenericRowSourceAddedVimeo::$requests)->toBe(1)
            ->and(VideoRecord::findOne(['videoUrl' => $alias]))->toBeNull();
    } finally {
        if ($source->id) {
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['videoUrl' => [$alias, 'https://vimeo.com/135792468']]);
        Craft::$app->getCache()->flush();
    }
});

it('keeps the generic video when the new source can\'t supply it', function(bool $refresh) {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $alias = 'https://vimeo.com/studio' . $suffix . '/launch-film';
    $field = new VideoPickerField(['name' => 'Generic row ' . $suffix, 'handle' => 'genericRow' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $sources = VideoPicker::$plugin->getSources();
    $source = new GenericRowSourceAddedVimeo(['name' => 'Generic row ' . $suffix, 'handle' => 'genericRow' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);
    GenericRowSourceAddedVideos::$remote = 0;
    GenericRowSourceAddedVimeo::$requests = 0;
    GenericRowSourceAddedVimeo::$fail = false;

    try {
        Craft::$app->getCache()->flush();
        expect((new GenericRowSourceAddedVideos())->getVideoByUrl($alias, false, $field)->generic)->toBeTrue();

        // The Vimeo source added later can't supply the video, such as while its API fails.
        expect($sources->saveSource($source))->toBeTrue();
        GenericRowSourceAddedVimeo::$fail = true;

        if (!$refresh) {
            VideoRecord::updateAll(['expiresAt' => '2020-01-01 00:00:00'], ['videoUrl' => $alias]);
        }

        $video = (new GenericRowSourceAddedVideos())->getVideoByUrl($alias, $refresh, $field);
        $record = VideoRecord::findOne(['videoUrl' => $alias]);

        // The generic copy stays as the last good copy for this and other values with the URL.
        expect($video->hasErrors())->toBeTrue()
            ->and(GenericRowSourceAddedVimeo::$requests)->toBe(1)
            ->and($record)->not->toBeNull()
            ->and(Json::decode($record->data)['generic'] ?? false)->toBeTrue();
    } finally {
        if ($source->id) {
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['videoUrl' => [$alias, 'https://vimeo.com/135792468']]);
        Craft::$app->getCache()->flush();
    }
})->with([
    'expired row' => [false],
    'Refresh on a fresh row' => [true],
]);
