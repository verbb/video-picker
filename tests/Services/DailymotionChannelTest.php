<?php

declare(strict_types=1);

use verbb\videopicker\sources\Dailymotion;

class ChannelUploadsDailymotion extends Dailymotion
{
    public array $requests = [];

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        $this->requests[] = $uri;

        if ($uri === 'me') {
            return ['user_id' => 'fixture-user', 'profiles' => [
                ['profile_id' => 'x8k2p1q', 'name' => 'xavierfilms'],
                ['profile_id' => 'x7m3n4r', 'name' => 'ourchannel'],
            ]];
        }

        if (preg_match('#^profiles/([^/]+)/videos$#', $uri, $match)) {
            return ['data' => [['video_id' => 'x9' . $match[1], 'title' => 'Uploads of ' . $match[1]]], 'pagination' => ['next' => false]];
        }

        throw new RuntimeException('Unexpected request: ' . $uri);
    }
}

it('resolves the Channel Uploads profile from a channel name or profile ID', function(string $channelUser, string $profileId) {
    $source = new ChannelUploadsDailymotion([
        'handle' => 'dmChannel' . bin2hex(random_bytes(4)),
        'apiKey' => 'fixture-key',
        'apiSecret' => 'fixture-secret',
        'channelUser' => $channelUser,
    ]);

    try {
        $result = $source->getVideos('uploads');

        expect($source->requests)->toBe(['me', 'profiles/' . $profileId . '/videos'])
            ->and(array_map(fn($video) => $video->title, $result['videos']))->toBe(['Uploads of ' . $profileId]);
    } finally {
        $source->clearLocalCache();
    }
})->with([
    // Channel names that also look like a profile ID.
    'name starting with x' => ['xavierfilms', 'x8k2p1q'],
    'name starting with x, other case' => ['XavierFilms', 'x8k2p1q'],
    'other name' => ['ourchannel', 'x7m3n4r'],
    'profile ID' => ['x7m3n4r', 'x7m3n4r'],
    // A profile the account doesn't manage is still requested by ID, as before.
    'unlisted profile ID' => ['x1y2z3', 'x1y2z3'],
]);

it('searches the channel set in Channel Username', function(string $channelUser, string $profileId) {
    $source = new ChannelUploadsDailymotion([
        'handle' => 'dmChannel' . bin2hex(random_bytes(4)),
        'apiKey' => 'fixture-key',
        'apiSecret' => 'fixture-secret',
        'channelUser' => $channelUser,
    ]);

    try {
        $result = $source->getVideos('search', ['q' => 'uploads']);

        expect($source->requests)->toBe(['me', 'profiles/' . $profileId . '/videos'])
            ->and(array_map(fn($video) => $video->title, $result['videos']))->toBe(['Uploads of ' . $profileId]);
    } finally {
        $source->clearLocalCache();
    }
})->with([
    'channel name' => ['ourchannel', 'x7m3n4r'],
    'profile ID' => ['x7m3n4r', 'x7m3n4r'],
    // Without a channel, search uses the account's first profile.
    'blank' => ['', 'x8k2p1q'],
]);
