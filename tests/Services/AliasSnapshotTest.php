<?php

declare(strict_types=1);

use craft\elements\GlobalSet;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\YouTube;

class AliasSnapshotYouTube extends YouTube
{
    public static int $requests = 0;
    public static bool $fail = false;
    public static bool $private = false;

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        self::$requests++;

        if (self::$fail) {
            throw new RuntimeException('API error: quotaExceeded');
        }

        return ['items' => [[
            'id' => $options['query']['id'] ?? '',
            'snippet' => ['title' => 'Launch video', 'publishedAt' => '2026-09-16T00:00:00Z'],
            'status' => ['privacyStatus' => self::$private ? 'private' : 'public'],
        ]]];
    }
}

class AliasSnapshotVimeo extends Vimeo
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        throw new RuntimeException('API error: unavailable');
    }
}

const ALIAS_SNAPSHOT_WATCH = 'https://www.youtube.com/watch?v=abcdefghijk';
const ALIAS_SNAPSHOT_CANONICAL = 'https://youtu.be/abcdefghijk';

function aliasSnapshotSource(string $suffix, array $config = []): AliasSnapshotYouTube
{
    $source = new AliasSnapshotYouTube(array_merge([
        'name' => 'Alias snapshot ' . $suffix, 'handle' => 'aliasSnapshot' . $suffix, 'enabled' => true,
        'clientId' => 'fixture', 'clientSecret' => 'fixture',
    ], $config));
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();

    return $source;
}

function aliasSnapshotInsert(string $videoId, string $videoUrl, array $data): void
{
    $record = new VideoRecord();
    $record->setAttributes([
        'videoId' => $videoId,
        'videoUrl' => $videoUrl,
        'data' => Json::encode($data),
        'dataVersion' => 1,
        'fetchedAt' => Db::prepareDateForDb(new DateTime()),
        'expiresAt' => Db::prepareDateForDb(new DateTime('+7 days')),
        'status' => Videos::CACHE_OK,
    ], false);
    $record->save(false);
}

function aliasSnapshotCleanup(YouTube|Vimeo|null $source, ?VideoPickerField $field = null): void
{
    AliasSnapshotYouTube::$requests = 0;
    AliasSnapshotYouTube::$fail = false;
    AliasSnapshotYouTube::$private = false;

    if ($source?->id) {
        VideoPicker::$plugin->getSources()->deleteSource($source);
    }

    if ($field?->id) {
        Craft::$app->getFields()->deleteField($field);
    }

    VideoRecord::deleteAll(['videoUrl' => [
        ALIAS_SNAPSHOT_WATCH, ALIAS_SNAPSHOT_CANONICAL, 'https://vimeo.com/12345678901', 'https://youtu.be/ABCDEFGHIJK',
        'https://vimeo.com/123456789/913062c8ff', 'https://vimeo.com/987654321', 'https://vimeo.com/192837465',
    ]]);
    Craft::$app->getCache()->flush();
}

it('serves the saved snapshot for another URL of the same video', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $source = null;

    try {
        $source = aliasSnapshotSource($suffix);
        Craft::$app->getCache()->flush();

        $first = (new Videos())->getVideoByUrl(ALIAS_SNAPSHOT_WATCH);
        $fetchedAt = VideoRecord::findOne(['videoUrl' => ALIAS_SNAPSHOT_CANONICAL])->fetchedAt;
        expect($first->title)->toBe('Launch video')
            ->and($first->url)->toBe(ALIAS_SNAPSHOT_CANONICAL)
            ->and(AliasSnapshotYouTube::$requests)->toBe(1);

        // A later request reads the youtu.be row instead of asking the provider and rewriting it.
        sleep(1);
        Craft::$app->getCache()->flush();
        $second = (new Videos())->getVideoByUrl(ALIAS_SNAPSHOT_WATCH);
        expect($second->title)->toBe('Launch video')
            ->and(AliasSnapshotYouTube::$requests)->toBe(1)
            ->and(VideoRecord::findOne(['videoUrl' => ALIAS_SNAPSHOT_CANONICAL])->fetchedAt)->toBe($fetchedAt)
            ->and(VideoRecord::findOne(['videoUrl' => ALIAS_SNAPSHOT_WATCH]))->toBeNull();

        // A provider failure keeps the last good copy, as it does for the youtu.be URL.
        AliasSnapshotYouTube::$fail = true;
        Craft::$app->getCache()->flush();
        $failing = (new Videos())->getVideoByUrl(ALIAS_SNAPSHOT_WATCH);
        expect($failing->hasErrors())->toBeFalse()
            ->and($failing->title)->toBe('Launch video')
            ->and(AliasSnapshotYouTube::$requests)->toBe(1);
    } finally {
        aliasSnapshotCleanup($source);
    }
});

it('serves the saved snapshot for another URL in a field', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Alias snapshot', 'handle' => 'aliasSnapshot' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $source = null;

    try {
        $source = aliasSnapshotSource($suffix, ['fields' => [$field->uid]]);
        Craft::$app->getCache()->flush();
        expect((new Videos())->getVideoByUrl(ALIAS_SNAPSHOT_CANONICAL, false, $field)->title)->toBe('Launch video');

        AliasSnapshotYouTube::$fail = true;
        Craft::$app->getCache()->flush();
        $video = (new Videos())->getVideoByUrl(ALIAS_SNAPSHOT_WATCH, false, $field);
        expect($video->hasErrors())->toBeFalse()
            ->and($video->title)->toBe('Launch video')
            ->and($video->sourceHandle)->toBe($source->handle)
            ->and(AliasSnapshotYouTube::$requests)->toBe(1);
    } finally {
        aliasSnapshotCleanup($source, $field);
    }
});

it('revalidates private snapshots found through another URL in a field', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Alias private', 'handle' => 'aliasPrivate' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $source = $other = null;

    try {
        $source = aliasSnapshotSource($suffix, ['fields' => [$field->uid]]);
        // The row could have come from a source this field can't use.
        $other = aliasSnapshotSource('other' . $suffix, ['fields' => []]);
        AliasSnapshotYouTube::$private = true;
        Craft::$app->getCache()->flush();
        expect((new Videos())->getVideoByUrl(ALIAS_SNAPSHOT_CANONICAL, false, $field)->private)->toBeTrue();

        // Those private rows go back to the field's own sources, whichever URL found them.
        $video = (new Videos())->getVideoByUrl(ALIAS_SNAPSHOT_WATCH, false, $field);
        expect($video->title)->toBe('Launch video')
            ->and(AliasSnapshotYouTube::$requests)->toBe(2);

        AliasSnapshotYouTube::$fail = true;
        $failed = (new Videos())->getVideoByUrl(ALIAS_SNAPSHOT_WATCH, false, $field);
        expect($failed->hasErrors('url'))->toBeTrue()
            ->and($failed->title)->toBeNull()
            ->and($failed->url)->toBe(ALIAS_SNAPSHOT_WATCH)
            ->and(AliasSnapshotYouTube::$requests)->toBe(3);
    } finally {
        if ($other?->id) {
            VideoPicker::$plugin->getSources()->deleteSource($other);
        }

        aliasSnapshotCleanup($source, $field);
    }
});

it('never serves a snapshot for a different video with a matching ID', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $source = null;

    try {
        $source = aliasSnapshotSource($suffix);
        // Another provider can use the same ID, and MySQL compares IDs without case.
        aliasSnapshotInsert('12345678901', 'https://vimeo.com/12345678901', [
            'id' => '12345678901', 'url' => 'https://vimeo.com/12345678901', 'title' => 'Vimeo video', 'sourceHandle' => 'vimeo',
        ]);
        aliasSnapshotInsert('ABCDEFGHIJK', 'https://youtu.be/ABCDEFGHIJK', [
            'id' => 'ABCDEFGHIJK', 'url' => 'https://youtu.be/ABCDEFGHIJK', 'title' => 'Other video', 'sourceHandle' => $source->handle,
        ]);
        AliasSnapshotYouTube::$fail = true;

        $vimeoId = (new Videos())->getVideoByUrl('https://www.youtube.com/watch?v=12345678901');
        $otherCase = (new Videos())->getVideoByUrl(ALIAS_SNAPSHOT_WATCH);
        expect($vimeoId->hasErrors('url'))->toBeTrue()
            ->and($vimeoId->title)->toBeNull()
            ->and($otherCase->hasErrors('url'))->toBeTrue()
            ->and($otherCase->title)->toBeNull();
    } finally {
        aliasSnapshotCleanup($source);
    }
});

it('only serves a Vimeo snapshot to URLs with the same unlisted hash', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $source = new AliasSnapshotVimeo([
        'name' => 'Alias Vimeo ' . $suffix, 'handle' => 'aliasVimeo' . $suffix, 'enabled' => true,
        'clientId' => 'fixture', 'clientSecret' => 'fixture',
    ]);

    try {
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();
        aliasSnapshotInsert('123456789', 'https://vimeo.com/123456789/913062c8ff', [
            'id' => '123456789', 'url' => 'https://vimeo.com/123456789/913062c8ff', 'title' => 'Unlisted video', 'sourceHandle' => $source->handle,
        ]);
        aliasSnapshotInsert('987654321', 'https://vimeo.com/987654321', [
            'id' => '987654321', 'url' => 'https://vimeo.com/987654321', 'title' => 'Public video', 'sourceHandle' => $source->handle,
        ]);
        Craft::$app->getCache()->flush();

        // The provider fails, so only a matched snapshot can supply a title.
        $sameHash = (new Videos())->getVideoByUrl('https://vimeo.com/123456789?h=913062c8ff');
        $public = (new Videos())->getVideoByUrl('https://vimeo.com/channels/staffpicks/987654321');
        expect($sameHash->title)->toBe('Unlisted video')
            ->and($public->title)->toBe('Public video');

        // Without the hash, or with another one, the URL resolves as it did before.
        foreach (['https://vimeo.com/123456789', 'https://vimeo.com/123456789/aaaaaaaaaa'] as $url) {
            $video = (new Videos())->getVideoByUrl($url);
            expect($video?->title)->toBeNull()
                ->and($video?->url)->not->toBe('https://vimeo.com/123456789/913062c8ff');
        }
    } finally {
        aliasSnapshotCleanup($source);
    }
});

it('serves a public Vimeo snapshot to URLs that add a privacy hash', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $source = new AliasSnapshotVimeo([
        'name' => 'Alias Vimeo ' . $suffix, 'handle' => 'aliasVimeo' . $suffix, 'enabled' => true,
        'clientId' => 'fixture', 'clientSecret' => 'fixture',
    ]);

    try {
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();
        aliasSnapshotInsert('987654321', 'https://vimeo.com/987654321', [
            'id' => '987654321', 'url' => 'https://vimeo.com/987654321', 'title' => 'Public video', 'sourceHandle' => $source->handle,
        ]);
        aliasSnapshotInsert('192837465', 'https://vimeo.com/192837465', [
            'id' => '192837465', 'url' => 'https://vimeo.com/192837465', 'title' => 'Private video', 'private' => true, 'sourceHandle' => $source->handle,
        ]);
        Craft::$app->getCache()->flush();

        // Vimeo embed codes add the hash to public videos' player URLs too. The provider fails,
        // so only a matched snapshot can supply a title. The hash stays on the video and its player.
        foreach (['https://player.vimeo.com/video/987654321?h=0a1b2c3d4e', 'https://vimeo.com/987654321/0a1b2c3d4e'] as $url) {
            $video = (new Videos())->getVideoByUrl($url);
            expect($video->hasErrors())->toBeFalse()
                ->and($video->title)->toBe('Public video')
                ->and($video->url)->toBe($url)
                ->and($video->getEmbedUrl())->toContain('h=0a1b2c3d4e');
        }

        // A failed Refresh falls back to the same snapshot, still with the URL's hash.
        $refreshed = (new Videos())->getVideoByUrl('https://vimeo.com/987654321/0a1b2c3d4e', true);
        expect($refreshed->hasErrors())->toBeFalse()
            ->and($refreshed->title)->toBe('Public video')
            ->and($refreshed->url)->toBe('https://vimeo.com/987654321/0a1b2c3d4e');

        // Private videos still resolve as they did before.
        expect((new Videos())->getVideoByUrl('https://vimeo.com/192837465/0a1b2c3d4e')?->title)->toBeNull();
    } finally {
        aliasSnapshotCleanup($source);
    }
});

it('keeps the hash a field value adds to a public Vimeo snapshot', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $source = new AliasSnapshotVimeo([
        'name' => 'Alias Vimeo ' . $suffix, 'handle' => 'aliasVimeo' . $suffix, 'enabled' => true,
        'clientId' => 'fixture', 'clientSecret' => 'fixture',
    ]);
    $field = new VideoPickerField(['name' => 'Alias hash', 'handle' => 'aliasHash' . $suffix]);
    $hashed = 'https://vimeo.com/987654321/0a1b2c3d4e';

    try {
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue()
            ->and(Craft::$app->getFields()->saveField($field))->toBeTrue();

        // Saved while the video was public. The owner has since made it unlisted, and an editor pastes its new share link.
        aliasSnapshotInsert('987654321', 'https://vimeo.com/987654321', [
            'id' => '987654321', 'url' => 'https://vimeo.com/987654321', 'title' => 'Public video', 'sourceHandle' => $source->handle,
        ]);
        $before = VideoRecord::findOne(['videoUrl' => 'https://vimeo.com/987654321'])->getAttributes();
        Craft::$app->getCache()->flush();

        $video = $field->normalizeValue($hashed);
        expect($video->hasErrors())->toBeFalse()
            ->and($video->title)->toBe('Public video')
            ->and($field->serializeValue($video))->toBe($hashed)
            ->and($video->getEmbedUrl())->toContain('h=0a1b2c3d4e');

        // Saving the content doesn't copy the snapshot under the hashed URL, which would outlive the saved row.
        $layout = new FieldLayout(['type' => GlobalSet::class]);
        $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)]])]);
        $element = new GlobalSet();
        $element->setFieldLayout($layout);
        $element->setFieldValue($field->handle, $video);
        $field->afterElementSave($element, false);

        expect(VideoRecord::findOne(['videoUrl' => $hashed]))->toBeNull()
            ->and(VideoRecord::findOne(['videoUrl' => 'https://vimeo.com/987654321'])->getAttributes())->toBe($before);
    } finally {
        VideoRecord::deleteAll(['videoUrl' => $hashed]);
        aliasSnapshotCleanup($source, $field);
    }
});
