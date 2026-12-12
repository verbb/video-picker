<?php

declare(strict_types=1);

use verbb\videopicker\sources\BunnyStream;
use verbb\videopicker\sources\SproutVideo;

/**
 * Sprout source whose `request()` is a fixture with 500 folders. Folder `f9` fails to load, as does
 * the whole folder list when `$failList` is set. Video `def456` is in `f9`, every other video in `f7`.
 */
function folderNameSproutSource(): SproutVideo
{
    return new class(['uid' => 'folder-name-sprout', 'handle' => 'sproutFolders' . bin2hex(random_bytes(4)), 'apiKey' => 'fixture']) extends SproutVideo {
        public static array $requests = [];
        public static bool $failList = false;

        public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
        {
            self::$requests[] = $uri;

            if ($uri === 'folders') {
                if (self::$failList) {
                    throw new Exception('Internal error');
                }

                $page = $options['query']['page'];
                $folders = array_map(fn($i) => ['id' => 'f' . $i, 'name' => $i === 7 ? 'Marketing' : 'Folder ' . $i], range(($page - 1) * 50 + 1, $page * 50));

                return ['folders' => $folders, 'next_page' => $page < 10 ? 'next' : null];
            }

            if ($uri === 'folders/f7') {
                return ['id' => 'f7', 'name' => 'Marketing'];
            }

            if ($uri === 'folders/f9') {
                throw new Exception('Internal error');
            }

            if ($uri === 'account') {
                return ['company' => 'Fixture Account'];
            }

            if ($uri === 'videos') {
                return ['videos' => [['id' => 'abc123', 'folder_id' => 'f7', 'title' => 'Listed', 'privacy' => 2]], 'total' => 1];
            }

            $folderId = $uri === 'videos/def456' ? 'f9' : 'f7';

            return ['id' => basename($uri), 'folder_id' => $folderId, 'title' => 'T', 'privacy' => 2];
        }
    };
}

/**
 * Bunny source whose `request()` is a fixture with 500 collections. Collection `c9` fails to load.
 * Video `def456` is in `c9`, every other video in `c7`.
 */
function folderNameBunnySource(): BunnyStream
{
    return new class(['uid' => 'folder-name-bunny', 'handle' => 'bunnyFolders' . bin2hex(random_bytes(4)), 'libraryId' => '52200', 'streamApiKey' => 'fixture']) extends BunnyStream {
        public static array $requests = [];

        public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
        {
            self::$requests[] = $uri;

            if ($uri === 'library/52200/collections') {
                $page = $options['query']['page'];
                $items = array_map(fn($i) => ['guid' => 'c' . $i, 'name' => $i === 7 ? 'Marketing' : 'Collection ' . $i], range(($page - 1) * 50 + 1, $page * 50));

                return ['items' => $items, 'totalItems' => 500];
            }

            if ($uri === 'library/52200/collections/c7') {
                return ['guid' => 'c7', 'name' => 'Marketing'];
            }

            if ($uri === 'library/52200/collections/c9') {
                throw new Exception('Internal error');
            }

            $guid = basename($uri);

            return ['guid' => $guid, 'videoLibraryId' => 52200, 'collectionId' => $guid === 'def456' ? 'c9' : 'c7', 'title' => 'T'];
        }
    };
}

it('looks up only the folder a single Sprout video is in, once per request', function() {
    $source = folderNameSproutSource();
    $source->clearLocalCache();
    $source::$requests = [];

    try {
        expect($source->getVideoById('abc123')?->authorName)->toBe('Marketing');

        // `Videos::getVideoByUrl()` clears the provider cache before each refresh, so a second video in
        // the same folder must be answered from the request's own memo.
        $source->clearLocalCache();

        expect($source->getVideoById('ghi789')?->authorName)->toBe('Marketing')
            ->and($source::$requests)->toBe(['videos/abc123', 'folders/f7', 'videos/ghi789']);

        // A folder that can't be loaded falls back to the account name instead of failing the video,
        // and isn't asked for again by the next video in it.
        expect($source->getVideoById('def456')?->authorName)->toBe('Fixture Account');
        $source->clearLocalCache();
        expect($source->getVideoById('def456')?->authorName)->toBe('Fixture Account')
            ->and(array_count_values($source::$requests)['folders/f9'])->toBe(1);

        // Explorer pages still name folders from the folder list.
        expect($source->getVideos('videos')['videos'][0]->authorName)->toBe('Marketing');
    } finally {
        $source->clearLocalCache();
    }
});

it('falls back on Sprout explorer pages when the folder list fails', function() {
    $source = folderNameSproutSource();
    $source->clearLocalCache();
    $source::$failList = true;

    try {
        expect($source->getVideos('videos')['videos'][0]->authorName)->toBe('Fixture Account');

        // A failed list doesn't stop a single video from looking up its own folder.
        expect($source->getVideoById('abc123')?->authorName)->toBe('Marketing');
    } finally {
        $source::$failList = false;
        $source->clearLocalCache();
    }
});

it('looks up only the collection a single Bunny video is in, once per request', function() {
    $source = folderNameBunnySource();
    $source->clearLocalCache();
    $source::$requests = [];

    try {
        expect($source->getVideoById('abc123')?->authorName)->toBe('Marketing');
        $source->clearLocalCache();

        expect($source->getVideoById('ghi789')?->authorName)->toBe('Marketing')
            ->and($source::$requests)->toBe(['library/52200/videos/abc123', 'library/52200/collections/c7', 'library/52200/videos/ghi789']);

        // A collection that can't be loaded falls back to the library label instead of failing the video.
        expect($source->getVideoById('def456')?->authorName)->toBe('Library 52200');
        $source->clearLocalCache();
        expect($source->getVideoById('def456')?->authorName)->toBe('Library 52200')
            ->and(array_count_values($source::$requests)['library/52200/collections/c9'])->toBe(1);
    } finally {
        $source->clearLocalCache();
    }
});
