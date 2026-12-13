<?php

declare(strict_types=1);

use craft\helpers\Db;
use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\migrations\m261213_000000_private_video_sources;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Sources;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\CloudflareStream;

const SAVED_VIDEO_UID = 'fedcba9876543210fedcba9876543210';
const SAVED_VIDEO_URL = 'https://customer-abc.cloudflarestream.com/' . SAVED_VIDEO_UID . '/watch';

class SavedVideoCloudflare extends CloudflareStream
{
    public static array $requests = [];
    public static bool $private = false;

    /** Tokens of the accounts that can see the video. */
    public static array $owners = [];

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        self::$requests[] = $this->handle;

        if (!in_array($this->apiToken, self::$owners, true)) {
            throw new RuntimeException('Unavailable');
        }

        return ['success' => true, 'result' => [
            'uid' => SAVED_VIDEO_UID,
            'preview' => SAVED_VIDEO_URL,
            'meta' => ['name' => 'Saved by ' . $this->apiToken],
            'duration' => 12,
            'created' => '2026-01-01T00:00:00Z',
            'readyToStream' => true,
            'requireSignedURLs' => self::$private,
        ]];
    }

    protected function fetchConnection(): bool
    {
        return true;
    }
}

function savedVideoField(): VideoPickerField
{
    $handle = 'savedVideo' . bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => $handle, 'handle' => $handle]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

    return $field;
}

function savedVideoSource(string $token, array|string $fields = '*', bool $connect = true): SavedVideoCloudflare
{
    $handle = $token . bin2hex(random_bytes(4));
    $source = new SavedVideoCloudflare([
        'name' => $handle, 'handle' => $handle, 'enabled' => true,
        'accountId' => 'acc', 'apiToken' => $token, 'fields' => $fields,
    ]);
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();

    if ($connect) {
        expect($source->checkConnection(false))->toBeTrue();
    }

    return $source;
}

/** Changing the API token drops the connected status until someone connects the source again. */
function savedVideoLapse(SavedVideoCloudflare $source): void
{
    VideoPicker::$plugin->set('sources', Sources::class);
    $source = VideoPicker::$plugin->getSources()->getSourceById($source->id);
    $source->apiToken = 'rotated';
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();
    VideoPicker::$plugin->set('sources', Sources::class);
    expect(VideoPicker::$plugin->getSources()->getSourceById($source->id)->isConnected())->toBeFalse();
}

/** Read the field's video on fresh services, as a new request would. */
function savedVideoRead(VideoPickerField $field, bool $refresh = false, string $url = SAVED_VIDEO_URL): ?Video
{
    VideoPicker::$plugin->set('sources', Sources::class);
    VideoPicker::$plugin->set('videos', Videos::class);
    SavedVideoCloudflare::$requests = [];

    return VideoPicker::$plugin->getVideos()->getVideoByUrl($url, $refresh, $field);
}

function savedVideoExpire(): void
{
    expect(VideoRecord::updateAll([
        'fetchedAt' => Db::prepareDateForDb(new DateTime('-30 days')),
        'expiresAt' => Db::prepareDateForDb(new DateTime('-1 minute')),
    ], ['videoUrl' => SAVED_VIDEO_URL]))->toBe(1);
}

beforeEach(function() {
    AdminUser::login();
    Craft::$app->getCache()->flush();
    VideoRecord::deleteAll(['like', 'videoUrl', SAVED_VIDEO_UID]);
    SavedVideoCloudflare::$private = false;
    SavedVideoCloudflare::$owners = ['ours', 'theirs', 'rotated'];
});

afterEach(function() {
    AdminUser::login();
    VideoPicker::$plugin->set('sources', Sources::class);
    VideoPicker::$plugin->set('videos', Videos::class);

    foreach (VideoPicker::$plugin->getSources()->getAllSources() as $source) {
        if ($source instanceof SavedVideoCloudflare) {
            VideoPicker::$plugin->getSources()->deleteSource($source);
        }
    }

    foreach (Craft::$app->getFields()->getAllFields() as $field) {
        if ($field instanceof VideoPickerField && str_starts_with($field->handle, 'savedVideo')) {
            Craft::$app->getFields()->deleteField($field);
        }
    }

    VideoRecord::deleteAll(['like', 'videoUrl', SAVED_VIDEO_UID]);
    Craft::$app->getCache()->flush();
});

describe('Private videos in fields', function() {
    beforeEach(function() {
        SavedVideoCloudflare::$private = true;
    });

    it('uses the saved copy when the field allows every source that could supply it', function(string $fields) {
        $field = savedVideoField();
        savedVideoSource('ours', $fields === 'all' ? '*' : [$field->uid]);
        expect(savedVideoRead($field)->private)->toBeTrue();

        SavedVideoCloudflare::$owners = [];

        // Another URL for the same video uses the same copy.
        foreach ([SAVED_VIDEO_URL, 'https://iframe.videodelivery.net/' . SAVED_VIDEO_UID] as $url) {
            $video = savedVideoRead($field, url: $url);
            expect($video->hasErrors())->toBeFalse()
                ->and($video->title)->toBe('Saved by ours')
                ->and(SavedVideoCloudflare::$requests)->toBe([]);
        }
    })->with(['all', 'this field']);

    it('keeps the last copy when its expiry refresh fails, as for public videos', function() {
        $field = savedVideoField();
        savedVideoSource('ours');
        savedVideoRead($field);
        savedVideoExpire();
        SavedVideoCloudflare::$owners = [];

        $video = savedVideoRead($field);
        expect($video->hasErrors())->toBeFalse()
            ->and($video->title)->toBe('Saved by ours')
            ->and($video->cacheStatus)->not->toBe(Videos::CACHE_OK)
            ->and(SavedVideoCloudflare::$requests)->toHaveCount(1);

        // Refresh reports the failure, but doesn't lose the copy for later reads.
        expect(savedVideoRead($field, true)->hasErrors('url'))->toBeTrue()
            ->and(savedVideoRead($field)->title)->toBe('Saved by ours')
            ->and(SavedVideoCloudflare::$requests)->toBe([]);
    });

    it('never shows a copy saved by a source the field can’t use', function(string $state) {
        $field = savedVideoField();
        $otherField = savedVideoField();
        savedVideoSource('ours');
        $theirs = savedVideoSource('theirs', [$otherField->uid]);
        SavedVideoCloudflare::$owners = ['theirs'];
        expect(savedVideoRead($otherField)->title)->toBe('Saved by theirs');

        // Without its source, the saved copy is the only sign that it belonged to another account.
        if ($state === 'disabled') {
            $theirs->enabled = false;
            expect(VideoPicker::$plugin->getSources()->saveSource($theirs))->toBeTrue();
        } elseif ($state === 'deleted') {
            VideoPicker::$plugin->getSources()->deleteSource($theirs);
        }

        foreach ([false, true] as $refresh) {
            $video = savedVideoRead($field, $refresh);
            expect($video->hasErrors('url'))->toBeTrue()
                ->and($video->title)->toBeNull()
                ->and($video->url)->toBe(SAVED_VIDEO_URL);
        }
    })->with(['enabled', 'disabled', 'deleted']);

    it('never shows a copy from a deleted source whose handle was reused before upgrading', function(bool $expired) {
        $field = savedVideoField();
        $theirs = savedVideoSource('theirs');
        savedVideoRead($field);

        // Earlier versions left the deleted source's handle on its saved videos.
        Db::delete('{{%video_picker_sources}}', ['id' => $theirs->id]);
        VideoPicker::$plugin->set('sources', Sources::class);
        $ours = savedVideoSource('ours');
        $ours->handle = $theirs->handle;
        expect(VideoPicker::$plugin->getSources()->saveSource($ours))->toBeTrue();
        SavedVideoCloudflare::$owners = ['theirs'];

        if ($expired) {
            savedVideoExpire();
        }

        ob_start();
        expect((new m261213_000000_private_video_sources())->safeUp())->toBeTrue();
        ob_end_clean();

        $video = savedVideoRead($field);
        expect($video->hasErrors('url'))->toBeTrue()
            ->and($video->title)->toBeNull();
    })->with(['fresh' => false, 'expired' => true]);

    it('checks a copy again after its source is opened to more fields', function() {
        $field = savedVideoField();
        $otherField = savedVideoField();
        $source = savedVideoSource('theirs', [$otherField->uid]);
        expect(savedVideoRead($otherField)->title)->toBe('Saved by theirs');

        // The source now uses another account, which can't see the video saved for the first field.
        $source->apiToken = 'ours';
        $source->fields = '*';
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue()
            ->and($source->checkConnection(false))->toBeTrue();
        SavedVideoCloudflare::$owners = ['theirs'];

        $video = savedVideoRead($field);
        expect($video->hasErrors('url'))->toBeTrue()
            ->and($video->title)->toBeNull();
    });

    it('checks the provider on every read when another source is limited to other fields', function() {
        $field = savedVideoField();
        savedVideoSource('ours');
        savedVideoSource('theirs', []);

        foreach ([1, 2] as $read) {
            expect(savedVideoRead($field)->title)->toBe('Saved by ours')
                ->and(SavedVideoCloudflare::$requests)->not->toBe([]);
        }
    });

    it('leaves the saved copy alone when a field that can’t use it fails to check it', function() {
        $field = savedVideoField();
        $otherField = savedVideoField();
        savedVideoSource('ours');
        savedVideoSource('theirs', [$otherField->uid]);
        SavedVideoCloudflare::$owners = ['theirs'];
        savedVideoRead($otherField);
        expect(savedVideoRead($field)->hasErrors())->toBeTrue();

        $video = savedVideoRead($otherField);
        expect($video->title)->toBe('Saved by theirs')
            ->and($video->cacheStatus)->toBe(Videos::CACHE_OK)
            ->and(SavedVideoCloudflare::$requests)->toBe([]);
    });
});

describe('Videos whose credentials source is no longer connected', function() {
    it('shows the saved copy until it expires', function(bool $private) {
        SavedVideoCloudflare::$private = $private;
        $field = savedVideoField();
        $source = savedVideoSource('ours');
        savedVideoRead($field);
        savedVideoLapse($source);

        // Another URL for the same video finds the same copy.
        foreach ([SAVED_VIDEO_URL, 'https://iframe.videodelivery.net/' . SAVED_VIDEO_UID] as $url) {
            $video = savedVideoRead($field, url: $url);
            expect($video?->hasErrors())->toBeFalse()
                ->and($video->title)->toBe('Saved by ours')
                ->and($video->sourceHandle)->toBe($source->handle)
                ->and($video->getEmbedUrl())->toContain(SAVED_VIDEO_UID)
                ->and(SavedVideoCloudflare::$requests)->toBe([]);
        }

        // Refresh and the next lookup after expiry both need the source connected again.
        expect(savedVideoRead($field, true))->toBeNull();
        savedVideoExpire();
        expect(savedVideoRead($field))->toBeNull()
            ->and(SavedVideoCloudflare::$requests)->toBe([]);
    })->with(['public' => false, 'private' => true]);

    it('keeps the saved copy after a refresh fails before the source is disconnected', function() {
        $field = savedVideoField();
        $source = savedVideoSource('ours');
        savedVideoRead($field);

        // A failed refresh sets a short expiry, so a connected source retries soon.
        SavedVideoCloudflare::$owners = [];
        savedVideoRead($field, true);
        savedVideoLapse($source);
        VideoRecord::updateAll(['expiresAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['videoUrl' => SAVED_VIDEO_URL]);

        expect(savedVideoRead($field)?->title)->toBe('Saved by ours');
    });

    it('still refuses a video that was never saved', function() {
        $field = savedVideoField();
        savedVideoLapse(savedVideoSource('ours'));

        expect(savedVideoRead($field))->toBeNull()
            ->and(SavedVideoCloudflare::$requests)->toBe([]);
    });

    it('does not show the copy to a field that can’t use the source', function() {
        $field = savedVideoField();
        $otherField = savedVideoField();
        $source = savedVideoSource('ours', [$field->uid]);
        savedVideoRead($field);
        savedVideoLapse($source);
        expect(savedVideoRead($field)?->title)->toBe('Saved by ours')
            ->and(savedVideoRead($otherField))->toBeNull();
    });

    it('does not show a private copy another source saved', function() {
        SavedVideoCloudflare::$private = true;
        $field = savedVideoField();
        $otherField = savedVideoField();
        $ours = savedVideoSource('ours');
        savedVideoSource('theirs', [$otherField->uid]);
        SavedVideoCloudflare::$owners = ['theirs'];
        expect(savedVideoRead($otherField)->title)->toBe('Saved by theirs');
        savedVideoLapse($ours);

        expect(savedVideoRead($field))->toBeNull();
    });
});
