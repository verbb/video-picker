<?php

declare(strict_types=1);

use verbb\videopicker\VideoPicker;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Sources;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\BunnyStream;
use verbb\videopicker\sources\CloudflareStream;

const VIDEO_PICKER_DELETED_SOURCE_UID = '0123456789abcdef0123456789abcdef';
const VIDEO_PICKER_DELETED_SOURCE_URL = 'https://customer-abc.cloudflarestream.com/' . VIDEO_PICKER_DELETED_SOURCE_UID . '/watch';

class DeletedSourceSnapshotCloudflare extends CloudflareStream
{
    public static array $requests = [];
    public static bool $connected = true;
    public static bool $failing = false;

    public function isConnected(): bool
    {
        return self::$connected;
    }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        self::$requests[] = $this->handle . ' ' . $uri;

        if (self::$failing) {
            return ['success' => false, 'errors' => [['message' => 'Unavailable']]];
        }

        if (preg_match('#stream/([a-f0-9]{32})$#', $uri, $matches)) {
            return ['success' => true, 'result' => [
                'uid' => $matches[1],
                'preview' => 'https://customer-abc.cloudflarestream.com/' . $matches[1] . '/watch',
                'meta' => ['name' => 'Demo'],
                'duration' => 12,
                'created' => '2026-01-01T00:00:00Z',
                'readyToStream' => true,
                'requireSignedURLs' => false,
            ]];
        }

        return ['success' => true, 'result' => []];
    }
}

class DeletedSourceSnapshotBunny extends BunnyStream
{
    public function isConnected(): bool
    {
        return true;
    }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        return [];
    }
}

/**
 * Look the URL up as a template does, on fresh services as a new request would.
 */
function videoPickerDeletedSourceLookup(): ?Video
{
    VideoPicker::$plugin->set('sources', Sources::class);
    VideoPicker::$plugin->set('videos', Videos::class);
    DeletedSourceSnapshotCloudflare::$requests = [];

    return VideoPicker::$plugin->getVideos()->getVideoByUrl(VIDEO_PICKER_DELETED_SOURCE_URL);
}

function videoPickerDeletedSourceCreate(string $handle): DeletedSourceSnapshotCloudflare
{
    $source = new DeletedSourceSnapshotCloudflare([
        'name' => $handle,
        'handle' => $handle . bin2hex(random_bytes(3)),
        'enabled' => true,
        'accountId' => 'acc',
        'apiToken' => 'tok',
        'fields' => '*',
    ]);
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();

    return $source;
}

function videoPickerDeletedSourceCreateBunny(string $handle): DeletedSourceSnapshotBunny
{
    $source = new DeletedSourceSnapshotBunny([
        'name' => $handle,
        'handle' => $handle,
        'enabled' => true,
        'libraryId' => '123',
        'streamApiKey' => 'k',
        'fields' => '*',
    ]);
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();

    return $source;
}

function videoPickerDeletedSourceDelete(string $handle): void
{
    $sources = VideoPicker::$plugin->getSources();

    if ($source = $sources->getSourceByHandle($handle)) {
        $sources->deleteSource($source);
    }
}

describe('Template lookups after a snapshot’s source changes', function() {
    beforeEach(function() {
        VideoRecord::deleteAll(['like', 'videoUrl', VIDEO_PICKER_DELETED_SOURCE_UID]);
        DeletedSourceSnapshotCloudflare::$connected = true;
        DeletedSourceSnapshotCloudflare::$failing = false;
        $this->handles = [];
    });

    afterEach(function() {
        VideoPicker::$plugin->set('sources', Sources::class);

        foreach ($this->handles as $handle) {
            videoPickerDeletedSourceDelete($handle);
        }

        VideoRecord::deleteAll(['like', 'videoUrl', VIDEO_PICKER_DELETED_SOURCE_UID]);
        DeletedSourceSnapshotCloudflare::$connected = true;
        DeletedSourceSnapshotCloudflare::$failing = false;
        VideoPicker::$plugin->set('sources', Sources::class);
        VideoPicker::$plugin->set('videos', Videos::class);
    });

    it('renders through the replacement when the source is deleted and replaced', function() {
        $old = videoPickerDeletedSourceCreate('cfOld');
        $this->handles[] = $old->handle;
        expect(videoPickerDeletedSourceLookup()?->sourceHandle)->toBe($old->handle);

        videoPickerDeletedSourceDelete($old->handle);
        $main = videoPickerDeletedSourceCreate('cfMain');
        $this->handles[] = $main->handle;
        $video = videoPickerDeletedSourceLookup();

        expect($video?->hasErrors())->toBeFalse()
            ->and($video->getSource()?->handle)->toBe($main->handle)
            ->and($video->getEmbedUrl())->toBe('https://iframe.videodelivery.net/' . VIDEO_PICKER_DELETED_SOURCE_UID)
            ->and(DeletedSourceSnapshotCloudflare::$requests)->toBe([]);
    });

    it('renders through the replacement when a refresh fails after the source is replaced', function() {
        $old = videoPickerDeletedSourceCreate('cfOld');
        $this->handles[] = $old->handle;
        expect(videoPickerDeletedSourceLookup())->not->toBeNull();

        videoPickerDeletedSourceDelete($old->handle);
        $main = videoPickerDeletedSourceCreate('cfMain');
        $this->handles[] = $main->handle;
        DeletedSourceSnapshotCloudflare::$failing = true;
        DeletedSourceSnapshotCloudflare::$requests = [];
        $video = VideoPicker::$plugin->getVideos()->getVideoByUrl(VIDEO_PICKER_DELETED_SOURCE_URL, true);

        expect($video?->cacheStatus)->not->toBe(Videos::CACHE_OK)
            ->and($video->getSource()?->handle)->toBe($main->handle)
            ->and($video->getEmbedUrl())->toBe('https://iframe.videodelivery.net/' . VIDEO_PICKER_DELETED_SOURCE_UID);
    });

    it('does not render another provider’s player when a deleted source’s handle is reused', function(bool $rename) {
        $old = videoPickerDeletedSourceCreate('videos');
        $handle = $old->handle;
        $this->handles[] = $handle;
        expect(videoPickerDeletedSourceLookup()?->sourceHandle)->toBe($handle);

        if ($rename) {
            $bunny = videoPickerDeletedSourceCreateBunny('bunny' . bin2hex(random_bytes(3)));
            $this->handles[] = $bunny->handle;
            videoPickerDeletedSourceDelete($handle);
            $bunny->handle = $handle;
            expect(VideoPicker::$plugin->getSources()->saveSource($bunny))->toBeTrue();
        } else {
            videoPickerDeletedSourceDelete($handle);
            videoPickerDeletedSourceCreateBunny($handle);
        }

        $video = videoPickerDeletedSourceLookup();

        expect($video?->hasErrors())->toBeFalse()
            ->and((string)$video->getEmbedUrl())->not->toContain('mediadelivery.net')
            ->and($video->getEmbedUrl())->toBeNull()
            ->and(DeletedSourceSnapshotCloudflare::$requests)->toBe([]);
    })->with(['new source' => false, 'renamed source' => true]);

    it('does not render another provider’s player when the source changes type', function(bool $withReplacement) {
        $source = videoPickerDeletedSourceCreate('videos');
        $this->handles[] = $source->handle;
        expect(videoPickerDeletedSourceLookup()?->sourceHandle)->toBe($source->handle);

        $sources = VideoPicker::$plugin->getSources();
        $bunny = $sources->createSource([
            'id' => $source->id,
            'type' => DeletedSourceSnapshotBunny::class,
            'name' => 'videos',
            'handle' => $source->handle,
            'enabled' => true,
            'fields' => '*',
            'settings' => ['libraryId' => '123', 'streamApiKey' => 'k'],
            'uid' => $source->uid,
        ]);
        expect($sources->saveSource($bunny))->toBeTrue();

        if ($withReplacement) {
            $this->handles[] = videoPickerDeletedSourceCreate('cfOther')->handle;
        }

        $video = videoPickerDeletedSourceLookup();

        expect($video?->hasErrors())->toBeFalse()
            ->and((string)$video->getEmbedUrl())->not->toContain('mediadelivery.net')
            ->and($video->getEmbedUrl())->toBe($withReplacement ? 'https://iframe.videodelivery.net/' . VIDEO_PICKER_DELETED_SOURCE_UID : null)
            ->and(DeletedSourceSnapshotCloudflare::$requests)->toBe([]);
    })->with([false, true]);

    it('keeps serving the snapshot while its source exists but is disconnected', function() {
        $source = videoPickerDeletedSourceCreate('cfLapsed');
        $this->handles[] = $source->handle;
        expect(videoPickerDeletedSourceLookup())->not->toBeNull();

        DeletedSourceSnapshotCloudflare::$connected = false;
        $video = videoPickerDeletedSourceLookup();

        expect($video?->hasErrors())->toBeFalse()
            ->and($video->sourceHandle)->toBe($source->handle)
            ->and($video->getEmbedUrl())->toContain(VIDEO_PICKER_DELETED_SOURCE_UID)
            ->and(DeletedSourceSnapshotCloudflare::$requests)->toBe([]);
    });
});
