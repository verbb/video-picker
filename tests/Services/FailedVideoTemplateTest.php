<?php

declare(strict_types=1);

use craft\elements\GlobalSet;
use craft\fieldlayoutelements\CustomField;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\sources\YouTube;

class FailedVideoTemplateYouTube extends YouTube
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        $id = (string)($options['query']['id'] ?? '');

        return ['items' => $id === 'missingUrl1' ? [] : [['id' => $id, 'snippet' => ['title' => 'Found video', 'publishedAt' => '2026-09-16T00:00:00Z'], 'contentDetails' => ['duration' => 'PT12M'], 'status' => ['privacyStatus' => 'public']]]];
    }
}

/** What each documented snippet that checks a field's video prints for a saved URL. */
function failedVideoTemplateOutput(string $url, array $fieldConfig = []): array
{
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $sources = VideoPicker::$plugin->getSources();
    $field = new VideoPickerField($fieldConfig + ['name' => 'Failed video', 'handle' => 'failedVideo' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $layout = new FieldLayout(['type' => GlobalSet::class]);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)]])]);
    expect(Craft::$app->getFields()->saveLayout($layout))->toBeTrue();
    $set = new GlobalSet(['name' => 'Failed video', 'handle' => 'failedVideo' . $suffix, 'fieldLayoutId' => $layout->id]);
    $set->setFieldLayout($layout);
    $source = new FailedVideoTemplateYouTube(['name' => 'Failed video ' . $suffix, 'handle' => 'failedVideo' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);
    $output = [];

    try {
        expect($sources->saveSource($source))->toBeTrue();
        $set->setFieldValue($field->handle, $url);

        foreach (['template-guides/embedding-videos', 'template-guides/rendering-videos', 'guides/migrations-upgrades/migrating-from-dukt-videos', 'guides/migrations-upgrades/migrating-from-video-embedder'] as $page) {
            preg_match_all('/```twig[^\n]*\n(.*?)```/s', file_get_contents(dirname(__DIR__, 2) . "/docs/{$page}.md"), $matches);
            $snippet = array_values(array_filter($matches[1], fn(string $code) => str_contains($code, 'video.hasErrors()')))[0];
            $output[basename($page)] = trim(Craft::$app->getView()->renderString(str_replace('entry.featuredVideo', "entry.{$field->handle}", $snippet), ['entry' => $set]));
        }
    } finally {
        if ($source->id) {
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['videoUrl' => ['https://youtu.be/missingUrl1', 'https://youtu.be/loadedUrl01']]);
    }

    return $output;
}

it('shows the documented fallbacks when a field’s video can’t be loaded', function(string $url) {
    $fallback = '<p>The video is unavailable.</p>';

    expect(failedVideoTemplateOutput($url))->toBe([
        'embedding-videos' => $fallback,
        // This page says a failed lookup omits the card.
        'rendering-videos' => '',
        'migrating-from-dukt-videos' => $fallback,
        'migrating-from-video-embedder' => $fallback,
    ]);
})->with(['missing video' => ['https://youtu.be/missingUrl1'], 'not a URL' => ['not a video']]);

it('still shows a loaded video, including one the field’s limits now refuse', function(array $fieldConfig) {
    foreach (failedVideoTemplateOutput('https://youtu.be/loadedUrl01', $fieldConfig) as $page => $output) {
        expect($output)->toContain($page === 'rendering-videos' ? 'Found video' : '<iframe')
            ->not->toContain('unavailable');
    }
})->with(['no limits' => [[]], 'over Maximum Duration' => [['maxDuration' => 60]]]);

it('keeps only the errors of a video that couldn’t be loaded when it’s cloned', function(array $config, bool $kept) {
    $video = new Video($config + ['url' => 'https://example.com/video']);
    $video->addError('url', 'Refused.');

    expect((clone $video)->getErrors())->toBe($kept ? ['url' => ['Refused.']] : [])
        ->and($video->getErrors())->toBe(['url' => ['Refused.']]);
})->with([
    'not loaded' => [[], true],
    'loaded from a source' => [['id' => 'abc'], false],
    'loaded without a source' => [['generic' => true], false],
]);
