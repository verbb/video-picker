<?php

declare(strict_types=1);

use verbb\videopicker\VideoPicker;
use verbb\videopicker\models\Video;
use verbb\videopicker\services\Sources;
use verbb\videopicker\sources\Dailymotion;

class PrivateEmbedDailymotion extends Dailymotion
{
    public static array $data = [];

    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        return self::$data;
    }
}

it('embeds a Dailymotion video with the ID its player needs', function(string $visibility, string $urlId, string $playerId) {
    $handle = 'dailymotionPrivate' . bin2hex(random_bytes(4));
    $source = new PrivateEmbedDailymotion(['name' => $handle, 'handle' => $handle, 'enabled' => true, 'apiKey' => 'fixture', 'apiSecret' => 'fixture']);
    PrivateEmbedDailymotion::$data = ['video_id' => 'x54321', 'title' => 'Fixture', 'visibility' => $visibility, 'video_url' => 'https://www.dailymotion.com/video/' . $urlId];

    try {
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();
        $video = $source->getVideoById('x54321');

        // A saved copy is rebuilt from its JSON.
        foreach ([$video, new Video(json_decode($video->serializeData(), true))] as $item) {
            expect($item->id)->toBe('x54321')
                ->and($item->private)->toBe($visibility !== 'public')
                ->and($item->getEmbedUrl())->toBe('https://www.dailymotion.com/embed/video/' . $playerId)
                ->and($item->getEmbedHtml())->toContain('/embed/video/' . $playerId . '"')
                ->and($item->getEmbedUrl(['loop' => true]))->toBe('https://www.dailymotion.com/embed/video/' . $playerId . '?loop=true');
        }
    } finally {
        VideoPicker::$plugin->set('sources', Sources::class);

        if ($source->id) {
            VideoPicker::$plugin->getSources()->deleteSource($source);
        }
    }
})->with([
    'private' => ['private', 'k543219876', 'k543219876'],
    'public' => ['public', 'x54321', 'x54321'],
    'password protected' => ['password', 'x54321', 'x54321'],
]);
