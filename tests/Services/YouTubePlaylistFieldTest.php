<?php

declare(strict_types=1);

use craft\helpers\StringHelper;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\YouTube;

class PlaylistFieldYouTube extends YouTube
{
    public static int $requests = 0;

    public function isConfigured(): bool
    {
        return true;
    }
    public function isConnected(): bool
    {
        return true;
    }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        self::$requests++;

        return ['items' => []];
    }
}

/** Stands in for fetching the page. YouTube's oEmbed answers with its playlist player for a playlist page. */
class PlaylistFieldVideos extends Videos
{
    public function getEmbedData(string $url): array
    {
        $src = str_contains($url, '/playlist?') ? 'https://www.youtube.com/embed/videoseries?list=PL123' : $url;

        return ['title' => 'Playlist', 'url' => $url, 'providerName' => 'YouTube', 'code' => '<iframe src="' . htmlspecialchars($src) . '" allowfullscreen></iframe>', 'hasProviderCode' => true];
    }
}

it('embeds YouTube playlists and channel live streams with a YouTube source enabled', function(string $url, string $src) {
    $handle = 'playlist' . bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Playlist', 'handle' => 'playlist', 'uid' => StringHelper::UUID()]);
    $source = new PlaylistFieldYouTube(['name' => $handle, 'handle' => $handle, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture']);
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();
    $original = VideoPicker::$plugin->get('videos');
    VideoPicker::$plugin->set('videos', new PlaylistFieldVideos());
    PlaylistFieldYouTube::$requests = 0;

    try {
        $video = $field->normalizeValue($url);

        expect($video->hasErrors())->toBeFalse()
            ->and($video->generic)->toBeTrue()
            ->and($video->url)->toBe($url)
            ->and($video->getEmbedUrl())->toBe($src)
            ->and(PlaylistFieldYouTube::$requests)->toBe(0)
            // A single video still has to come from the source.
            ->and($field->normalizeValue('https://www.youtube.com/embed/aaaaaaaaaaa')->hasErrors())->toBeTrue()
            ->and(PlaylistFieldYouTube::$requests)->toBe(1);
    } finally {
        VideoPicker::$plugin->set('videos', $original);
        VideoRecord::deleteAll(['videoUrl' => $url]);
        VideoPicker::$plugin->getSources()->deleteSource($source);
    }
})->with([
    'playlist page' => ['https://www.youtube.com/playlist?list=PL123', 'https://www.youtube.com/embed/videoseries?list=PL123'],
    'playlist player' => ['https://www.youtube.com/embed/videoseries?list=PL123', 'https://www.youtube.com/embed/videoseries?list=PL123'],
    'channel live stream player' => ['https://www.youtube.com/embed/live_stream?channel=UC123', 'https://www.youtube.com/embed/live_stream?channel=UC123'],
]);
