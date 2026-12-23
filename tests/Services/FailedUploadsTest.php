<?php

declare(strict_types=1);

use verbb\videopicker\sources\BunnyStream;
use verbb\videopicker\sources\CloudflareStream;
use verbb\videopicker\sources\Mux;

class FailedUploadsMux extends Mux
{
    public array $items = [];
    public function cachedRequest(string $method = 'GET', string $uri = '', array $options = [])
    {
        return ['data' => $this->items];
    }
}

class FailedUploadsCloudflare extends CloudflareStream
{
    public array $items = [];
    public function cachedRequest(string $method = 'GET', string $uri = '', array $options = [])
    {
        return ['success' => true, 'result' => $this->items];
    }
}

class FailedUploadsBunny extends BunnyStream
{
    public array $items = [];
    public function cachedRequest(string $method = 'GET', string $uri = '', array $options = [])
    {
        return ['items' => $this->items, 'totalItems' => 20];
    }
}

it('leaves out Mux assets that failed', function() {
    $asset = fn(string $status) => ['id' => $status, 'status' => $status, 'playback_ids' => [['id' => $status, 'policy' => 'public']], 'meta' => ['creator_id' => 'fixture']];
    $page = (new FailedUploadsMux(['items' => array_map($asset, ['ready', 'preparing', 'errored'])]))->getVideos('assets', [], 3);

    expect(array_column($page['videos'], 'id'))->toBe(['ready', 'preparing'])
        ->and($page['nextPage'])->toBe(2);
});

it('leaves out Cloudflare Stream videos that failed or were never uploaded', function(string $method) {
    $item = fn(string $uid, string $state, array $extra = []) => ['uid' => $uid, 'creator' => 'fixture', 'status' => ['state' => $state], 'created' => '2026-01-01T00:00:00Z'] + $extra;
    $source = new FailedUploadsCloudflare(['items' => [
        $item('ready', 'ready'),
        $item('processing', 'inprogress'),
        $item('uploading', 'pendingupload', ['uploadExpiry' => gmdate('c', time() + 600)]),
        $item('uploading-without-expiry', 'pendingupload'),
        $item('never-uploaded', 'pendingupload', ['uploadExpiry' => gmdate('c', time() - 600)]),
        ['created' => '2025-12-01T00:00:00Z'] + $item('failed', 'error'),
    ]]);
    $page = $source->getVideos($method, [], 6);

    // The next page starts after the last item listed, even though that one failed.
    expect(array_column($page['videos'], 'id'))->toBe(['ready', 'processing', 'uploading', 'uploading-without-expiry'])
        ->and($page['nextPage'])->toBe('2025-12-01T00:00:00Z');
})->with(['videos', 'search']);

it('leaves out Bunny Stream videos that failed', function(string $method) {
    $item = fn(int $status) => ['guid' => 'status-' . $status, 'videoLibraryId' => 1, 'title' => 'Video', 'status' => $status];
    $page = (new FailedUploadsBunny(['libraryId' => '1', 'items' => array_map($item, range(0, 8))]))->getVideos($method, [], 9);

    expect(array_column($page['videos'], 'id'))->toBe(['status-0', 'status-1', 'status-2', 'status-3', 'status-4', 'status-7', 'status-8'])
        ->and($page['nextPage'])->toBe(2);
})->with(['videos', 'search']);
