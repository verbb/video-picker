<?php

declare(strict_types=1);

use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\sources\Dailymotion;
use verbb\videopicker\sources\Mux;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\YouTube;

class UrlShapesYouTube extends YouTube
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        return ['items' => [[
            'id' => $options['query']['id'] ?? '',
            'snippet' => ['title' => 'Live stream archive', 'publishedAt' => '2026-09-16T00:00:00Z'],
            'contentDetails' => ['duration' => 'PT3M33S'],
            'status' => ['privacyStatus' => 'public'],
        ]]];
    }
}

class UrlShapesVimeo extends Vimeo
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        return ['uri' => '/videos/' . basename($uri), 'link' => 'https://vimeo.com/' . basename($uri), 'name' => 'Showcase video'];
    }
}

it('reads the video ID from YouTube URLs', function(string $url, ?string $expected) {
    expect((new YouTube())->getVideoIdFromUrl($url))->toBe($expected);
})->with([
    'watch' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'watch with a playlist' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=PL123', 'dQw4w9WgXcQ'],
    'short link' => ['https://youtu.be/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'shorts' => ['https://www.youtube.com/shorts/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'mobile' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'embed' => ['https://www.youtube.com/embed/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'live stream' => ['https://www.youtube.com/live/dQw4w9WgXcQ?si=abc', 'dQw4w9WgXcQ'],
    'watch from an embed' => ['https://www.youtube.com/watch?time_continue=12&v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'shared watch' => ['https://www.youtube.com/watch?feature=shared&v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'desktop watch' => ['https://www.youtube.com/watch?app=desktop&v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'privacy enhanced embed' => ['https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?wmode=transparent', 'dQw4w9WgXcQ'],
    'capitalised host' => ['https://www.YouTube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'capitalised short link' => ['https://YOUTU.BE/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'capitalised privacy enhanced embed' => ['https://www.YouTube-nocookie.com/embed/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'capitalised without a scheme' => ['Youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    'capital V after v' => ['https://www.youtube.com/watch?v=AAAAAAAAAAA&V=BBBBBBBBBBB', 'AAAAAAAAAAA'],
    'capital V after v and a capitalised host' => ['https://www.YouTube.com/watch?v=AAAAAAAAAAA&feature=x&V=BBBBBBBBBBB', 'AAAAAAAAAAA'],
    'channel' => ['https://www.youtube.com/channel/UCuAXFkgsw1L7xaCfnd5JJOw', null],
    'playlist player' => ['https://www.youtube.com/embed/videoseries?list=PL123', null],
    'privacy enhanced playlist player' => ['https://www.youtube-nocookie.com/embed/videoseries?list=PL123', null],
    'channel live stream player' => ['https://www.youtube.com/embed/live_stream?channel=UC123', null],
    'playlist' => ['https://www.youtube.com/playlist?list=PL123', null],
    'video with an ID in a playlist player' => ['https://www.youtube.com/embed/dQw4w9WgXcQ?list=PL123', 'dQw4w9WgXcQ'],
    'watch without a video' => ['https://www.youtube.com/watch?feature=shared', null],
]);

it('reads the video ID from Dailymotion URLs', function(string $url, ?string $expected) {
    expect((new Dailymotion())->getVideoIdFromUrl($url))->toBe($expected);
})->with([
    'video' => ['https://www.dailymotion.com/video/x8abc12', 'x8abc12'],
    'short link' => ['https://dai.ly/x8abc12', 'x8abc12'],
    'embed' => ['https://www.dailymotion.com/embed/video/x8abc12?autoplay=1', 'x8abc12'],
    'its own embed URL' => [(new Dailymotion())->getEmbedUrl('x8abc12'), 'x8abc12'],
    'player' => ['https://geo.dailymotion.com/player.html?video=x8abc12', 'x8abc12'],
    'player with a Player ID' => ['https://geo.dailymotion.com/player/xa1b2.html?mute=true&video=x8abc12', 'x8abc12'],
    'playlist player' => ['https://geo.dailymotion.com/player.html?playlist=x8abc12', null],
    'channel' => ['https://www.dailymotion.com/example', null],
]);

it('reads the video ID from Vimeo URLs', function(string $url, ?string $expected) {
    expect((new Vimeo())->getVideoIdFromUrl($url))->toBe($expected);
})->with([
    'video' => ['https://vimeo.com/123456789', '123456789'],
    'album' => ['https://vimeo.com/album/1234567/video/123456789', '123456789'],
    'player' => ['https://player.vimeo.com/video/123456789', '123456789'],
    'showcase' => ['https://vimeo.com/showcase/1234567/video/123456789', '123456789'],
    'showcase with a custom URL' => ['https://vimeo.com/showcase/product-tour/video/123456789', '123456789'],
    'showcase without a video' => ['https://vimeo.com/showcase/1234567', null],
    'capitalised host' => ['https://Vimeo.com/123456789', '123456789'],
    'capitalised player' => ['https://Player.Vimeo.com/video/123456789', '123456789'],
    'capitalised without a scheme' => ['Vimeo.com/123456789', '123456789'],
]);

it('resolves live stream and showcase URLs through their source', function(string $sourceClass, string $url, string $id) {
    $sources = VideoPicker::$plugin->getSources();
    $suffix = bin2hex(random_bytes(4));
    $source = new $sourceClass(['name' => 'URL shapes ' . $suffix, 'handle' => 'urlShapes' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture']);

    try {
        expect($sources->saveSource($source))->toBeTrue();
        $video = VideoPicker::$plugin->getVideos()->getVideoByUrl($url);

        expect($video)->not->toBeNull()
            ->and($video->hasErrors())->toBeFalse()
            ->and((string)$video->id)->toBe($id)
            ->and($video->sourceHandle)->toBe($source->handle);
    } finally {
        if ($source->id) {
            $sources->deleteSource($source);
        }

        VideoRecord::deleteAll(['videoId' => $id]);
    }
})->with([
    'YouTube live stream' => [UrlShapesYouTube::class, 'https://www.youtube.com/live/aBcDeFgHiJk?si=abc', 'aBcDeFgHiJk'],
    'Vimeo showcase' => [UrlShapesVimeo::class, 'https://vimeo.com/showcase/1234567/video/987654321', '987654321'],
    'YouTube capitalised host' => [UrlShapesYouTube::class, 'https://www.YouTube.com/watch?v=aBcDeFgHiJk', 'aBcDeFgHiJk'],
    'Vimeo capitalised host' => [UrlShapesVimeo::class, 'https://Vimeo.com/987654321', '987654321'],
]);

it('resolves capitalised hosts through the source in a Video Picker field', function(string $sourceClass, string $url, string $id) {
    $sources = VideoPicker::$plugin->getSources();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'URL shapes ' . $suffix, 'handle' => 'urlShapes' . $suffix]);
    $source = new $sourceClass(['name' => 'URL shapes ' . $suffix, 'handle' => 'urlShapes' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => '*']);
    $settings = VideoPicker::$plugin->getSettings();
    $allowedDomains = $settings->embedAllowedDomains;

    try {
        // A URL the source misses falls back to generic discovery, which this refuses before any request.
        $settings->embedAllowedDomains = ['example.com'];
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue()
            ->and($sources->saveSource($source))->toBeTrue();

        $video = $field->normalizeValue($url);

        expect($video)->not->toBeNull()
            ->and($video->hasErrors())->toBeFalse()
            ->and($video->generic)->toBeFalse()
            ->and((string)$video->id)->toBe($id)
            ->and($video->sourceHandle)->toBe($source->handle);
    } finally {
        $settings->embedAllowedDomains = $allowedDomains;

        if ($source->id) {
            $sources->deleteSource($source);
        }

        if ($field->id) {
            Craft::$app->getFields()->deleteField($field);
        }

        VideoRecord::deleteAll(['videoId' => $id]);
    }
})->with([
    'YouTube' => [UrlShapesYouTube::class, 'https://www.YouTube.com/watch?v=aBcDeFgHiJk', 'aBcDeFgHiJk'],
    'Vimeo' => [UrlShapesVimeo::class, 'https://Vimeo.com/987654321', '987654321'],
]);

it('reads the playback ID from Mux URLs', function(string $url, ?string $expected) {
    expect((new Mux())->getVideoIdFromUrl($url))->toBe($expected);
})->with([
    'player' => ['https://player.mux.com/DS00Spx1CV902MCtPj5WknGlR102V5HFkDe', 'DS00Spx1CV902MCtPj5WknGlR102V5HFkDe'],
    'player with options' => ['https://player.mux.com/DS00Spx1CV902MCtPj5WknGlR102V5HFkDe?autoplay=true', 'DS00Spx1CV902MCtPj5WknGlR102V5HFkDe'],
    'watch page' => ['https://player.mux.com/watch/DS00Spx1CV902MCtPj5WknGlR102V5HFkDe', 'DS00Spx1CV902MCtPj5WknGlR102V5HFkDe'],
    'watch page with options' => ['https://player.mux.com/watch/DS00Spx1CV902MCtPj5WknGlR102V5HFkDe?title=0', 'DS00Spx1CV902MCtPj5WknGlR102V5HFkDe'],
    'stream' => ['https://stream.mux.com/DS00Spx1CV902MCtPj5WknGlR102V5HFkDe.m3u8', 'DS00Spx1CV902MCtPj5WknGlR102V5HFkDe'],
    'ID that starts with watch' => ['https://player.mux.com/watch00Spx1CV902', 'watch00Spx1CV902'],
    'watch page without a video' => ['https://player.mux.com/watch', null],
    'watch page without a video, with a slash' => ['https://player.mux.com/watch/', null],
    'watch page without a video, with options' => ['https://player.mux.com/watch?title=0', null],
]);
