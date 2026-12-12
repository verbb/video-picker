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
use verbb\videopicker\sources\Wistia;
use yii\web\BadRequestHttpException;

class SearchSettingWistia extends Wistia
{
    public static array $calls = [];

    public function isConnected(): bool
    {
        return true;
    }

    protected function fetchVideosMedias(array $params = []): array
    {
        self::$calls[] = 'medias';

        return ['videos' => [], 'nextPage' => null];
    }

    protected function fetchVideosSearch(array $params = []): array
    {
        self::$calls[] = 'search';

        return ['videos' => [], 'nextPage' => null];
    }
}

it('only searches a source when the field allows it', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Search setting', 'handle' => 'search' . $suffix, 'allowSearch' => false]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $layout = new FieldLayout(['type' => GlobalSet::class]);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)]])]);
    expect(Craft::$app->getFields()->saveLayout($layout))->toBeTrue();
    $set = new GlobalSet(['name' => 'Search setting', 'handle' => 'search' . $suffix, 'fieldLayoutId' => $layout->id]);
    $set->setFieldLayout($layout);
    $sources = VideoPicker::$plugin->getSources();
    $source = new SearchSettingWistia(['name' => 'Search ' . $suffix, 'handle' => 'search' . $suffix, 'enabled' => true, 'accessToken' => 'fixture', 'fields' => [$field->uid]]);
    SearchSettingWistia::$calls = [];

    try {
        expect($sources->saveSource($source))->toBeTrue()
            ->and(Craft::$app->getGlobals()->saveSet($set))->toBeTrue();
        CpRequestContext::activate('actions/video-picker/videos/get-videos');
        Craft::$app->getRequest()->setIsConsoleRequest(true);
        Craft::$app->getRequest()->getHeaders()->set('Accept', 'application/json');
        $controller = new VideosController('videos', VideoPicker::$plugin);
        $request = fn(string $method) => Craft::$app->getRequest()->setBodyParams([
            'fieldId' => $field->id, 'elementId' => $set->id, 'siteId' => $set->siteId,
            'source' => $source->handle, 'method' => $method, 'options' => $method === 'medias' ? [] : ['q' => 'cats'],
        ]);

        foreach (['search', 'Search', 'SEARCH'] as $method) {
            $request($method);
            expect(fn() => $controller->actionGetVideos())->toThrow(BadRequestHttpException::class, 'Search is disabled for this field.');
        }

        // Browsing still works, and so does search once the field allows it.
        $request('medias');
        $controller->actionGetVideos();
        expect(SearchSettingWistia::$calls)->toBe(['medias']);

        $field->allowSearch = true;
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        $request('search');
        $controller->actionGetVideos();
        expect(SearchSettingWistia::$calls)->toBe(['medias', 'search']);
    } finally {
        Craft::$app->getRequest()->setIsCpRequest(false);
        if ($set->id) {
            Craft::$app->getGlobals()->deleteSet($set);
        }
        if ($source->id) {
            $sources->deleteSource($source);
        }
        Craft::$app->getFields()->deleteField($field);
    }
});
