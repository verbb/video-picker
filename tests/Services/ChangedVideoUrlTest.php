<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Vimeo;
use yii\caching\TagDependency;

/**
 * Models the owner's Vimeo account, where `link` carries the privacy hash only while the video is unlisted.
 */
class ChangedUrlVimeo extends Vimeo
{
    public const HASH = '5d2e8a1c4b';
    public static int $requests = 0;
    public static bool $unlisted = false;
    public static string $title = 'Original title';

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        self::$requests++;

        return [
            'uri' => '/videos/' . preg_replace('/\D.*$/', '', basename($uri)),
            'link' => 'https://vimeo.com/' . preg_replace('/\D.*$/', '', basename($uri)) . (self::$unlisted ? '/' . self::HASH : ''),
            'name' => self::$title,
            'privacy' => ['view' => self::$unlisted ? 'unlisted' : 'anybody'],
            'duration' => 30,
        ];
    }
}

const CHANGED_URL_PUBLIC = 'https://vimeo.com/246813579';
const CHANGED_URL_UNLISTED = 'https://vimeo.com/246813579/' . ChangedUrlVimeo::HASH;

function withChangedUrlVimeo(bool $unlisted, bool $inField, callable $callback): void
{
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $sources = VideoPicker::$plugin->getSources();
    $field = null;

    if ($inField) {
        $field = new VideoPickerField(['name' => 'Changed URL ' . $suffix, 'handle' => 'changedUrlField' . $suffix]);
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    }

    $source = new ChangedUrlVimeo([
        'name' => 'Changed URL ' . $suffix,
        'handle' => 'changedUrl' . $suffix,
        'enabled' => true,
        'clientId' => 'fixture',
        'clientSecret' => 'fixture',
        'fields' => $field ? [$field->uid] : null,
    ]);
    ChangedUrlVimeo::$requests = 0;
    ChangedUrlVimeo::$unlisted = $unlisted;
    ChangedUrlVimeo::$title = 'Original title';

    try {
        expect($sources->saveSource($source))->toBeTrue();
        Craft::$app->getCache()->flush();
        $callback($sources->getSourceById($source->id), $field);
    } finally {
        if ($source->id) {
            $sources->deleteSource($source);
        }

        if ($field) {
            Craft::$app->getFields()->deleteField($field);
        }

        VideoRecord::deleteAll(['videoUrl' => [CHANGED_URL_PUBLIC, CHANGED_URL_UNLISTED]]);
        Craft::$app->getCache()->flush();
    }
}

it('stops refreshing a snapshot once the provider moves the video to a new URL', function(bool $unlistedBefore, string $savedUrl, string $newUrl, bool $inField) {
    withChangedUrlVimeo($unlistedBefore, $inField, function(ChangedUrlVimeo $source, ?VideoPickerField $field) use ($unlistedBefore, $savedUrl, $newUrl) {
        expect((new Videos())->getVideoByUrl($savedUrl, false, $field)->url)->toBe($savedUrl);

        // The owner changes the video's privacy, then the snapshot's Video Cache Duration ends.
        ChangedUrlVimeo::$unlisted = !$unlistedBefore;
        ChangedUrlVimeo::$title = 'New title';
        ChangedUrlVimeo::$requests = 0;
        VideoRecord::updateAll(['expiresAt' => '2020-01-01 00:00:00'], ['videoUrl' => $savedUrl]);

        // Each read is a new request. Only the first one after expiry asks the provider and empties the source's cache.
        // Later reads may keep the saved URL's hash on the new public snapshot, so they check the video rather than the URL.
        for ($i = 0; $i < 3; $i++) {
            $sentinel = 'changed-url-sentinel-' . $source->uid;
            Craft::$app->getCache()->set($sentinel, 'cached explorer page', 3600, new TagDependency(['tags' => 'video-picker__' . $source->uid]));
            $video = (new Videos())->getVideoByUrl($savedUrl, false, $field);

            expect($video->hasErrors())->toBeFalse()
                ->and($source->getVideoIdFromUrl($video->url))->toBe('246813579')
                ->and($video->title)->toBe('New title')
                ->and($video->sourceHandle)->toBe($source->handle);

            if ($i === 0) {
                expect($video->url)->toBe($newUrl);
            } else {
                expect(Craft::$app->getCache()->get($sentinel))->toBe('cached explorer page');
            }
        }

        expect(ChangedUrlVimeo::$requests)->toBe(1)
            ->and(VideoRecord::findOne(['videoUrl' => $savedUrl]))->toBeNull()
            ->and(VideoRecord::findOne(['videoUrl' => $newUrl]))->not->toBeNull();
    });
})->with([
    'public to unlisted' => [false, CHANGED_URL_PUBLIC, CHANGED_URL_UNLISTED],
    'unlisted to public' => [true, CHANGED_URL_UNLISTED, CHANGED_URL_PUBLIC],
])->with([
    'template' => [false],
    'field' => [true],
]);

it('replaces the old snapshot when a refresh finds the video under a new URL', function() {
    withChangedUrlVimeo(true, false, function(ChangedUrlVimeo $source) {
        expect((new Videos())->getVideoByUrl(CHANGED_URL_UNLISTED)->title)->toBe('Original title');

        ChangedUrlVimeo::$unlisted = false;
        ChangedUrlVimeo::$title = 'New title';
        expect((new Videos())->getVideoByUrl(CHANGED_URL_UNLISTED, true)->url)->toBe(CHANGED_URL_PUBLIC);

        // Later reads of the saved URL no longer get the copy from before the refresh.
        $video = (new Videos())->getVideoByUrl(CHANGED_URL_UNLISTED);

        expect($video->title)->toBe('New title')
            ->and($source->getVideoIdFromUrl($video->url))->toBe('246813579')
            ->and(VideoRecord::findOne(['videoUrl' => CHANGED_URL_UNLISTED]))->toBeNull();
    });
});
