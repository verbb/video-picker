<?php

declare(strict_types=1);

use verbb\videopicker\sources\Vimeo;

class VimeoPlaysFixture extends Vimeo
{
    public static array $stats = [];

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        $data = ['uri' => '/videos/262262262', 'name' => 'Fixture', 'link' => 'https://vimeo.com/262262262', 'created_time' => '2026-09-16T00:00:00+00:00', 'duration' => 60, 'privacy' => ['view' => 'anybody']];

        if (self::$stats !== ['omit']) {
            $data['stats'] = self::$stats;
        }

        return $data;
    }
}

it('keeps a Vimeo play count the API does not report unknown', function(array $stats, ?int $plays) {
    $vimeo = new VimeoPlaysFixture(['handle' => 'vimeoPlays' . bin2hex(random_bytes(4)), 'clientId' => 'fixture', 'clientSecret' => 'fixture']);
    VimeoPlaysFixture::$stats = $stats;
    $vimeo->clearLocalCache();

    try {
        $video = $vimeo->getVideoById('262262262');

        expect($video->plays)->toBe($plays)
            ->and($video->getVideoData()['plays'])->toBe($plays);
    } finally {
        $vimeo->clearLocalCache();
    }
})->with([
    'reported' => [['plays' => 5], 5],
    'reported as zero' => [['plays' => 0], 0],
    'hidden by the owner' => [['plays' => null], null],
    'empty stats' => [[], null],
    'no stats' => [['omit'], null],
]);
