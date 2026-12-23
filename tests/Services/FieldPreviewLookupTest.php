<?php

declare(strict_types=1);

use craft\elements\GlobalSet;
use craft\fieldlayoutelements\CustomField;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\VideosController;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\sources\YouTube;

class PreviewLookupYouTube extends YouTube
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        $id = (string)($options['query']['id'] ?? '');

        return ['items' => [['id' => $id, 'snippet' => ['title' => 'Stub ' . $id, 'publishedAt' => '2026-09-16T00:00:00Z'], 'contentDetails' => ['duration' => 'PT1M'], 'status' => ['privacyStatus' => 'public']]]];
    }
}

it('previews the same text the field saves', function(string $text, ?string $savedUrl) {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Preview lookup', 'handle' => 'previewLookup' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $layout = new FieldLayout(['type' => GlobalSet::class]);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)]])]);
    expect(Craft::$app->getFields()->saveLayout($layout))->toBeTrue();
    $set = new GlobalSet(['name' => 'Preview lookup', 'handle' => 'previewLookup' . $suffix, 'fieldLayoutId' => $layout->id]);
    $set->setFieldLayout($layout);
    $sources = VideoPicker::$plugin->getSources();
    $source = new PreviewLookupYouTube(['name' => 'Preview lookup ' . $suffix, 'handle' => 'previewLookup' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);

    try {
        expect($sources->saveSource($source))->toBeTrue()
            ->and(Craft::$app->getGlobals()->saveSet($set))->toBeTrue();
        CpRequestContext::activate('actions/video-picker/videos/get-video');
        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', 'application/json');

        foreach ([false, true] as $refresh) {
            $request->setBodyParams(['fieldId' => $field->id, 'elementId' => $set->id, 'siteId' => $set->siteId, 'url' => $text, 'refresh' => $refresh]);
            $preview = (new VideosController('videos', VideoPicker::$plugin))->actionGetVideo()->data;
            $saved = $field->normalizeValue($text, null);

            if ($savedUrl === null) {
                expect($preview)->toBe(['error' => 'Unable to find the video.'])
                    ->and($saved->getFirstError('url'))->toBe('Unable to find the video.');
            } else {
                expect($preview['url'] ?? $preview)->toBe($savedUrl)
                    ->and($saved->getErrors())->toBe([])
                    ->and($field->serializeValue($saved, null))->toBe($savedUrl);
            }
        }
    } finally {
        Craft::$app->getRequest()->setIsCpRequest(false);

        if ($set->id) {
            Craft::$app->getGlobals()->deleteSet($set);
        }

        if ($source->id) {
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['like', 'videoUrl', 'previewUrl']);
    }
})->with([
    'full URL' => ['https://www.youtube.com/watch?v=previewUrl1', 'https://youtu.be/previewUrl1'],
    'spaces around the URL' => ['  https://youtu.be/previewUrl1 ', 'https://youtu.be/previewUrl1'],
    'no scheme' => ['youtu.be/previewUrl1', 'https://youtu.be/previewUrl1'],
    'embed code' => ['<iframe width="560" height="315" src="https://www.youtube.com/embed/previewUrl1" allowfullscreen></iframe>', null],
    'protocol-relative URL' => ['//www.youtube.com/embed/previewUrl1', null],
    'text before the URL' => ['Great video https://youtu.be/previewUrl1', null],
    'text after the URL' => ['https://youtu.be/previewUrl1 great video', null],
    'not a URL' => ['not a video', null],
]);
