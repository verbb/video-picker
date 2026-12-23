<?php

declare(strict_types=1);

use craft\elements\GlobalSet;
use craft\fieldlayoutelements\CustomField;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\web\Session;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\controllers\VideosController;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\sources\Wistia;

// Starts out open, as it is once Craft has checked who's signed in.
class ProviderSessionLockSession extends Session
{
    public bool $open = true;

    public function init(): void {}
    public function close(): void { $this->open = false; }
}

class ProviderSessionLockWistia extends Wistia
{
    /** @var bool[] Whether the session was open during each provider call. */
    public static array $calls = [];

    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        self::$calls[] = Craft::$app->get('session')->open;

        return [];
    }
}

it('releases the session before waiting on a provider', function(string $controller, string $action, array $params) {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Session lock', 'handle' => 'sessionLock' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $layout = new FieldLayout(['type' => GlobalSet::class]);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)]])]);
    expect(Craft::$app->getFields()->saveLayout($layout))->toBeTrue();
    $set = new GlobalSet(['name' => 'Session lock', 'handle' => 'sessionLock' . $suffix, 'fieldLayoutId' => $layout->id]);
    $set->setFieldLayout($layout);
    $sources = VideoPicker::$plugin->getSources();
    $source = new ProviderSessionLockWistia(['name' => 'Session lock ' . $suffix, 'handle' => 'sessionLock' . $suffix, 'enabled' => true, 'accessToken' => 'fixture', 'fields' => [$field->uid]]);

    try {
        expect($sources->saveSource($source))->toBeTrue()
            ->and(Craft::$app->getGlobals()->saveSet($set))->toBeTrue();
        CpRequestContext::activate('actions/video-picker');
        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setBodyParams(['fieldId' => $field->id, 'elementId' => $set->id, 'siteId' => $set->siteId, 'sourceId' => $source->id]
            + array_map(fn($value) => $value === '{source}' ? $source->handle : $value, $params));
        ProviderSessionLockWistia::$calls = [];
        Craft::$app->set('session', new ProviderSessionLockSession());

        try {
            (new $controller('fixture', VideoPicker::$plugin))->$action();
        } catch (Throwable) {
            // The empty response isn't a valid one. Only the state of the session during the call matters here.
        }

        expect(ProviderSessionLockWistia::$calls)->not->toBeEmpty()
            ->and(ProviderSessionLockWistia::$calls)->not->toContain(true);
    } finally {
        Craft::$app->set('session', null);
        Craft::$app->getRequest()->setIsCpRequest(false);

        if ($set->id) {
            Craft::$app->getGlobals()->deleteSet($set);
        }

        if ($source->id) {
            $source->clearLocalCache();
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
    }
})->with([
    'a source’s collections' => [VideosController::class, 'actionGetSources', ['hydrate' => '{source}', 'refresh' => true]],
    'a page of videos' => [VideosController::class, 'actionGetVideos', ['source' => '{source}', 'method' => 'medias', 'options' => []]],
    'a video URL' => [VideosController::class, 'actionGetVideo', ['url' => 'https://fixture.wistia.com/medias/abcde12345', 'refresh' => true]],
    'a connection check' => [SourcesController::class, 'actionCheckConnection', []],
]);
