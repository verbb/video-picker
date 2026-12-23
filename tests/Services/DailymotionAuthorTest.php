<?php

declare(strict_types=1);

use verbb\videopicker\sources\Dailymotion;

it('reads the Dailymotion author’s username', function(array $profile, ?string $name, ?string $username) {
    $source = new class(['handle' => 'dailymotionAuthor' . bin2hex(random_bytes(4))]) extends Dailymotion {
        public array $profile = [];

        public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
        {
            return ['video_id' => 'x8abc12', 'title' => 'Author fixture'] + ($this->profile ? ['profile' => $this->profile] : []);
        }
    };
    $source->profile = $profile;
    $source->clearLocalCache();
    $video = $source->getVideoById('x8abc12');

    expect($video->authorName)->toBe($name)
        ->and($video->authorUsername)->toBe($username);
})->with([
    'name and display name' => [['name' => 'verbbfilms', 'display_name' => 'Verbb Films', 'profile_id' => 'x123'], 'Verbb Films', 'verbbfilms'],
    'name only' => [['name' => 'verbbfilms'], 'verbbfilms', 'verbbfilms'],
    'no profile' => [[], null, null],
]);
