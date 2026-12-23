<?php

declare(strict_types=1);

use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\web\View;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Sources;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\MissingSource;

/**
 * A source row whose class no longer loads, such as a removed custom source, with one saved video.
 */
function missingSourceEmbedSetup(string $handle, string $url, string $expiresAt): void
{
    Db::insert('{{%video_picker_sources}}', [
        'name' => 'Removed custom source',
        'handle' => $handle,
        'enabled' => true,
        'type' => 'modules\videos\RemovedSource',
        'settings' => '{}',
        'cache' => '[]',
        'sortOrder' => 99,
        'uid' => StringHelper::UUID(),
    ]);

    Db::insert('{{%video_picker_videos}}', [
        'videoId' => 'abc',
        'videoUrl' => $url,
        'dataVersion' => 1,
        'status' => 'ok',
        'expiresAt' => $expiresAt,
        'fetchedAt' => Db::prepareDateForDb(new DateTime()),
        'data' => Json::encode(new Video(['id' => 'abc', 'url' => $url, 'sourceHandle' => $handle, 'title' => 'Demo'])),
    ]);
}

it('returns no player for a saved video whose source class is missing', function(bool $expired) {
    $handle = 'missingEmbed' . bin2hex(random_bytes(3));
    $url = 'https://videos.example.com/watch/' . $handle;
    $view = Craft::$app->getView();
    $templateMode = $view->getTemplateMode();

    try {
        $expiresAt = $expired ? '2020-01-01 00:00:00' : Db::prepareDateForDb((new DateTime())->modify('+7 days'));
        missingSourceEmbedSetup($handle, $url, $expiresAt);
        VideoPicker::$plugin->set('sources', Sources::class);
        VideoPicker::$plugin->set('videos', Videos::class);

        $video = VideoPicker::$plugin->getVideos()->getVideoByUrl($url);

        // The saved video is still returned, as for a deleted source. Only its player is gone.
        expect($video?->hasErrors())->toBeFalse()
            ->and($video->title)->toBe('Demo')
            ->and($video->getSource())->toBeInstanceOf(MissingSource::class)
            ->and($video->getEmbedUrl())->toBeNull()
            ->and($video->getEmbedUrl(['autoplay' => true, 'muted' => true]))->toBeNull()
            ->and($video->getEmbedHtml())->toBeNull()
            ->and($video->getEmbedHtml(['autoplay' => true, 'muted' => true]))->toBeNull();

        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
        $html = $view->renderString('{{ craft.videoPicker.getVideoByUrl(url).getEmbedHtml({ width: 640, height: 360 }) ?? "fallback" }}', ['url' => $url]);

        expect($html)->toBe('fallback');
    } finally {
        $view->setTemplateMode($templateMode);
        Db::delete('{{%video_picker_videos}}', ['videoUrl' => $url]);
        Db::delete('{{%video_picker_sources}}', ['handle' => $handle]);
        VideoPicker::$plugin->set('sources', Sources::class);
        VideoPicker::$plugin->set('videos', Videos::class);
    }
})->with(['fresh' => false, 'expired' => true]);
