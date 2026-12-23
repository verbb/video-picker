<?php

declare(strict_types=1);

use craft\helpers\Json;
use craft\web\View;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\services\Videos;

const VIDEO_PICKER_GUIDE_PAGE_URL = 'https://93.184.215.14/guide/about';
const VIDEO_PICKER_GUIDE_PLAYER_URL = 'https://93.184.215.14/guide/watch';

function videoPickerGuideKey(string $url): string
{
    $settings = VideoPicker::$plugin->getSettings();

    return 'video-picker:embed:' . md5(Json::encode([$url, $settings->embedAllowedDomains, $settings->embedClientSettings, $settings->embedDetectorsSettings, $settings->resolveHiResEmbedImage]));
}

/**
 * The first Twig example under a heading of the generic embed guide, so the test follows the published snippet.
 */
function videoPickerGuideSnippet(string $heading): string
{
    $markdown = (string)file_get_contents(dirname(__DIR__, 2) . '/docs/template-guides/rendering-videos-from-urls.md');
    $section = explode("\n## ", (string)strstr($markdown, "## {$heading}\n"))[0];

    if (!preg_match('/```twig\n(.*?)```/s', $section, $matches)) {
        throw new RuntimeException("No Twig example under “{$heading}”.");
    }

    return $matches[1];
}

function videoPickerGuideRender(string $heading, string $url): string
{
    $view = Craft::$app->getView();
    $oldMode = $view->getTemplateMode();
    $view->setTemplateMode(View::TEMPLATE_MODE_SITE);

    try {
        return trim($view->renderString(videoPickerGuideSnippet($heading), ['entry' => ['videoUrl' => $url, 'title' => 'Guide entry']]));
    } finally {
        $view->setTemplateMode($oldMode);
    }
}

describe('Generic embed guide examples', function() {
    beforeEach(function() {
        VideoPicker::$plugin->set('videos', Videos::class);
        $cache = Craft::$app->getCache();

        // What getEmbedData() stores for a page it found with no player, so nothing is fetched.
        $cache->set(videoPickerGuideKey(VIDEO_PICKER_GUIDE_PAGE_URL), [
            'url' => VIDEO_PICKER_GUIDE_PAGE_URL,
            'title' => 'About',
            'hasProviderCode' => false,
            'code' => '<iframe src="' . VIDEO_PICKER_GUIDE_PAGE_URL . '"></iframe>',
        ], 300);

        $cache->set(videoPickerGuideKey(VIDEO_PICKER_GUIDE_PLAYER_URL), [
            'url' => VIDEO_PICKER_GUIDE_PLAYER_URL,
            'title' => 'Player',
            'hasProviderCode' => true,
            'code' => '<iframe width="200" height="113" src="https://93.184.215.14/guide/embed/1" allowfullscreen></iframe>',
        ], 300);
    });

    afterEach(function() {
        Craft::$app->getCache()->delete(videoPickerGuideKey(VIDEO_PICKER_GUIDE_PAGE_URL));
        Craft::$app->getCache()->delete(videoPickerGuideKey(VIDEO_PICKER_GUIDE_PLAYER_URL));
    });

    it('shows the fallback for a page with no player', function(string $heading) {
        $html = videoPickerGuideRender($heading, VIDEO_PICKER_GUIDE_PAGE_URL);

        expect($html)->toContain('The video is unavailable.')
            ->and($html)->not->toContain('<iframe');
    })->with(['Resolve Generic Embed Data', 'Building Your Own Iframe']);

    it('renders the provider player', function() {
        expect(videoPickerGuideRender('Resolve Generic Embed Data', VIDEO_PICKER_GUIDE_PLAYER_URL))->toContain('src="https://93.184.215.14/guide/embed/1"')
            ->and(videoPickerGuideRender('Building Your Own Iframe', VIDEO_PICKER_GUIDE_PLAYER_URL))->toContain('src="https://93.184.215.14/guide/embed/1?rel=0"');
    });
});
