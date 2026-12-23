<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use Tests\Support\NonAdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\SourceInterface;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\sources\Wistia;

use craft\web\View;

/**
 * Post the source form and return the source the edit page shows when the save is refused.
 */
function sourceSaveErrorsFailure(array $bodyParams): SourceInterface
{
    CpRequestContext::activate('actions/video-picker/sources/save');
    Craft::$app->getRequest()->setBodyParams($bodyParams);
    Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);

    // Console tests have no session for Craft's fail flash. Only the returned source matters here.
    $controller = new class('sources', VideoPicker::$plugin) extends SourcesController {
        public function setFailFlash(?string $default = null, array $settings = []): void
        {
        }
    };

    expect($controller->actionSave())->toBeNull();

    return Craft::$app->getUrlManager()->getRouteParams()['source'];
}

$sourceSaveErrorsActors = [
    'admin' => [fn() => AdminUser::login()],
    'source credentials manager' => [fn() => NonAdminUser::loginWithPermissions(['accessPlugin-video-picker', 'videoPicker-sources', VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION])],
    'delegated source manager' => [fn() => NonAdminUser::loginWithPermissions(['accessPlugin-video-picker', 'videoPicker-sources'])],
];

it('lists each validation error once when a new source fails to save', function(Closure $login) {
    $login();

    $source = sourceSaveErrorsFailure([
        'type' => Wistia::class,
        'name' => '',
        'handle' => 'id',
        'enabled' => false,
        'fields' => '*',
    ]);

    expect($source->getErrors('name'))->toBe(['Name cannot be blank.'])
        ->and($source->getErrors('handle'))->toHaveCount(1);
})->with($sourceSaveErrorsActors);

it('lists each validation error once when an existing source fails to save', function(Closure $login) {
    $sources = VideoPicker::$plugin->getSources();
    $stored = new Wistia(['name' => 'Save errors fixture', 'handle' => 'saveErrors' . bin2hex(random_bytes(3)), 'enabled' => false]);
    expect($sources->saveSource($stored))->toBeTrue();

    try {
        $login();

        $source = sourceSaveErrorsFailure([
            'sourceId' => $stored->id,
            'type' => Wistia::class,
            'name' => '',
            'handle' => 'id',
            'enabled' => false,
            'fields' => '*',
        ]);

        expect($source->getErrors('name'))->toBe(['Name cannot be blank.'])
            ->and($source->getErrors('handle'))->toHaveCount(1)
            ->and($sources->getSourceById($stored->id)?->name)->toBe('Save errors fixture');
    } finally {
        $sources->deleteSourceById($stored->id);
    }
})->with($sourceSaveErrorsActors);
