<?php

declare(strict_types=1);

use craft\helpers\Json;
use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;

const VIDEO_PICKER_CHARSET_TITLE = 'Été à Paris — 東京 🎬';
const VIDEO_PICKER_CHARSET_URL = 'https://93.184.215.14/watch/charset';

function videoPickerCharsetTitle(string $html): ?string
{
    return preg_match('/title="([^"]*)"/', $html, $matches) ? html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
}

/**
 * Prime the generic embed cache with an oEmbed-style iframe, so nothing is fetched. The literal IP keeps URL checks
 * from needing DNS.
 */
function videoPickerCharsetKey(): string
{
    $settings = VideoPicker::$plugin->getSettings();

    return 'video-picker:embed:' . md5(Json::encode([VIDEO_PICKER_CHARSET_URL, $settings->embedAllowedDomains, $settings->embedClientSettings, $settings->embedDetectorsSettings, $settings->resolveHiResEmbedImage]));
}

function videoPickerCharsetPrime(): void
{
    Craft::$app->getCache()->set(videoPickerCharsetKey(), [
        'title' => VIDEO_PICKER_CHARSET_TITLE,
        'url' => VIDEO_PICKER_CHARSET_URL,
        'hasProviderCode' => true,
        'code' => '<iframe width="200" height="113" src="https://93.184.215.14/embed/charset?feature=oembed" frameborder="0" allowfullscreen title="' . VIDEO_PICKER_CHARSET_TITLE . '"></iframe>',
    ], 300);
}

describe('Non-ASCII generic embed attributes', function() {
    beforeEach(function() {
        videoPickerCharsetPrime();
        VideoPicker::$plugin->set('videos', Videos::class);
    });

    afterEach(function() {
        Craft::$app->getCache()->delete(videoPickerCharsetKey());
    });

    it('keeps them through the embed helpers', function() {
        $videos = VideoPicker::$plugin->getVideos();

        expect(videoPickerCharsetTitle($videos->getEmbedData(VIDEO_PICKER_CHARSET_URL)['code']))->toBe(VIDEO_PICKER_CHARSET_TITLE)
            ->and(videoPickerCharsetTitle($videos->getEmbedHtml(VIDEO_PICKER_CHARSET_URL, ['width' => 640, 'height' => 360])))->toBe(VIDEO_PICKER_CHARSET_TITLE);
    });

    it('keeps them in a generic field snapshot', function() {
        AdminUser::login();
        $field = new VideoPickerField(['name' => 'Embed charset', 'handle' => 'embedCharset' . bin2hex(random_bytes(4))]);
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

        try {
            $video = $field->normalizeValue(VIDEO_PICKER_CHARSET_URL);

            expect($video->generic)->toBeTrue()
                ->and($video->raw['embedAttributes']['title'] ?? null)->toBe(VIDEO_PICKER_CHARSET_TITLE)
                ->and(videoPickerCharsetTitle((string)$video->getEmbedHtml()))->toBe(VIDEO_PICKER_CHARSET_TITLE);
        } finally {
            VideoRecord::deleteAll(['videoUrl' => VIDEO_PICKER_CHARSET_URL]);
            Craft::$app->getFields()->deleteField($field);
        }
    });
});
