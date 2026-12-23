<?php

declare(strict_types=1);

use craft\helpers\Db;
use craft\web\TemplateResponseBehavior;
use craft\web\View;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\SourceInterface;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\sources\Mux;
use verbb\videopicker\sources\Wistia;

/**
 * Post a connected Wistia source's form with a blank name, and return the source the edit page shows again with.
 */
function sourceAfterRefusedSave(string $type, array $settings): SourceInterface
{
    $sources = VideoPicker::$plugin->getSources();
    $handle = 'refusedSave' . bin2hex(random_bytes(4));
    $source = new Wistia(['name' => $handle, 'handle' => $handle, 'enabled' => true, 'accessToken' => 'stored-token']);
    expect($sources->saveSource($source))->toBeTrue();
    // What a successful Connect stores, without calling the provider.
    (new ReflectionMethod(Wistia::class, 'setConnectionCache'))->invoke($sources->getSourceById($source->id), Wistia::CONNECT_SUCCESS);
    Db::update('{{%video_picker_sources}}', ['dateCreated' => '2026-03-04 05:06:07', 'dateUpdated' => '2026-04-05 06:07:08'], ['id' => $source->id], [], false);
    (new ReflectionProperty($sources, '_sources'))->setValue($sources, null);

    AdminUser::login();
    CpRequestContext::activate('actions/video-picker/sources/save');
    Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
    Craft::$app->getRequest()->setBodyParams([
        'sourceId' => $source->id,
        'type' => $type,
        'name' => '',
        'handle' => $handle,
        'enabled' => '1',
        'fields' => '*',
        'types' => [$type => $settings],
    ]);

    // Console tests have no session for Craft's fail flash.
    $controller = new class('sources', VideoPicker::$plugin) extends SourcesController {
        public function setFailFlash(?string $default = null, array $settings = []): void
        {
        }
    };

    try {
        expect($controller->actionSave())->toBeNull();
        $posted = Craft::$app->getUrlManager()->getRouteParams()['source'];

        return $controller->actionEdit($handle, $posted)->getBehavior(TemplateResponseBehavior::NAME)->variables['source'];
    } finally {
        $sources->deleteSourceById($source->id);
    }
}

it('shows the stored dates and connection status after a refused save', function(string $type, array $settings, string $status) {
    $source = sourceAfterRefusedSave($type, $settings);

    expect($source->getErrors('name'))->not->toBe([])
        // The form keeps what was posted.
        ->and($source)->toBeInstanceOf($type)
        ->and((string)$source->name)->toBe('')
        ->and(array_intersect_key($source->getSettings(), $settings))->toBe($settings)
        ->and($source->getConnectionStatus())->toBe($status)
        ->and($source->dateCreated?->getTimestamp())->toBe(strtotime('2026-03-04 05:06:07 UTC'))
        ->and($source->dateUpdated?->getTimestamp())->toBe(strtotime('2026-04-05 06:07:08 UTC'));
})->with([
    'credentials unchanged' => [Wistia::class, ['accessToken' => 'stored-token'], 'connected'],
    // The stored status is for the old credentials.
    'credentials changed' => [Wistia::class, ['accessToken' => 'new-token'], 'disconnected'],
    'provider changed' => [Mux::class, ['tokenId' => 'id', 'tokenSecret' => 'secret'], 'disconnected'],
]);
