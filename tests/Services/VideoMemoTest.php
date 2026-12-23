<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\YouTube;

class VideoMemoYouTube extends YouTube
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        throw new RuntimeException('Provider requests are not expected.');
    }
}

it('keeps only recent lookups in the video memo when one process loads many videos', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(2));
    $field = new VideoPickerField(['name' => 'Video memo', 'handle' => 'videoMemo' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $source = new VideoMemoYouTube(['name' => 'Video memo ' . $suffix, 'handle' => 'videoMemo' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);
    $sources = VideoPicker::$plugin->getSources();
    $originalVideos = VideoPicker::$plugin->getVideos();
    $urls = [];

    try {
        expect($sources->saveSource($source))->toBeTrue();

        // Fresh snapshots, as a resave of a large video section reads them.
        for ($i = 0; $i < 300; $i++) {
            $id = $suffix . str_pad((string)$i, 7, '0', STR_PAD_LEFT);
            $urls[] = $url = 'https://youtu.be/' . $id;
            $record = new VideoRecord();
            $record->setAttributes([
                'videoId' => $id, 'videoUrl' => $url, 'dataVersion' => 1, 'status' => Videos::CACHE_OK,
                'data' => (new Video(['id' => $id, 'url' => $url, 'sourceHandle' => $source->handle, 'title' => 'Video ' . $i, 'raw' => ['description' => str_repeat('x', 4000)]]))->serializeData(),
                'fetchedAt' => new DateTime(), 'expiresAt' => new DateTime('+7 days'),
            ], false);
            expect($record->save(false))->toBeTrue();
        }

        $videos = new Videos();
        VideoPicker::$plugin->set('videos', $videos);
        $memo = new ReflectionProperty(Videos::class, '_videosByUrl');

        foreach ($urls as $i => $url) {
            $video = $field->normalizeValue($url);
            expect($video?->title)->toBe('Video ' . $i);
            unset($video);
        }

        // The memo no longer keeps every video the process has seen.
        expect(count($memo->getValue($videos)))->toBeLessThanOrEqual(100);

        // Repeated lookups of a recent video still come from the memo.
        $last = end($urls);
        expect($videos->getVideoByUrl($last, false, $field))->toBe($videos->getVideoByUrl($last, false, $field));
    } finally {
        VideoPicker::$plugin->set('videos', $originalVideos);

        if ($source->id) {
            $sources->deleteSource($source);
        }

        VideoRecord::deleteAll(['videoUrl' => $urls]);
        Craft::$app->getFields()->deleteField($field);
    }
});
