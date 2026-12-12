<?php

declare(strict_types=1);

use Tests\Support\CpRequestContext;
use Tests\Support\NonAdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\sources\Mux;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\YouTube;

use craft\web\TemplateResponseBehavior;
use craft\web\View;

/**
 * Post the source form as a user who can manage sources but not their credentials, and return the
 * variables of the edit page Craft shows when the save is refused.
 */
function delegatedSourceSaveFailure(array $bodyParams): array
{
    NonAdminUser::loginWithPermissions(['accessPlugin-video-picker', 'videoPicker-sources']);
    CpRequestContext::activate('actions/video-picker/sources/save');
    Craft::$app->getRequest()->setBodyParams($bodyParams);
    Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);

    // Console tests have no session for Craft's fail flash. Only the page matters here.
    $controller = new class('sources', VideoPicker::$plugin) extends SourcesController {
        public function setFailFlash(?string $default = null, array $settings = []): void
        {
        }
    };

    expect($controller->actionSave())->toBeNull();

    $source = Craft::$app->getUrlManager()->getRouteParams()['source'];

    return $controller->actionEdit($source->handle, $source)->getBehavior(TemplateResponseBehavior::NAME)->variables;
}

it('tells a delegated source manager why enabling a source without credentials fails', function(string $type, array $errors) {
    // The Provider tab, which renders the source's settings.
    $html = delegatedSourceSaveFailure([
        'type' => $type,
        'name' => 'Delegated new fixture',
        'handle' => 'delegatedNewFixture',
        'enabled' => true,
        'fields' => '*',
    ])['source']->getSettingsHtml();

    expect(VideoPicker::$plugin->getSources()->getSourceByHandle('delegatedNewFixture'))->toBeNull()
        ->and($html)->not->toContain('configured and hidden');

    foreach ($errors as $error) {
        expect($html)->toContain($error);
    }
})->with([
    'OAuth source' => [YouTube::class, ['Client Id cannot be blank.', 'Client Secret cannot be blank.']],
    'credentials source' => [Mux::class, ['Token Id cannot be blank.', 'Token Secret cannot be blank.']],
]);

it('tells a delegated source manager why switching provider fails', function() {
    $sources = VideoPicker::$plugin->getSources();
    $source = new YouTube(['name' => 'Delegated switch fixture', 'handle' => 'delegatedSwitchFixture', 'enabled' => false]);
    expect($sources->saveSource($source))->toBeTrue();

    try {
        $variables = delegatedSourceSaveFailure([
            'sourceId' => $source->id,
            'type' => Vimeo::class,
            'name' => $source->name,
            'handle' => $source->handle,
            'enabled' => false,
            'fields' => '*',
        ]);

        // The sidebar holds the Provider select. The full page needs a session, which console tests
        // don't have, so render just that block, with the macros its template imports at the top.
        // The saved source's date meta needs a web user, so render the block without it.
        $variables['source']->id = null;
        $twig = Craft::$app->getView()->getTwig();
        $page = $twig->load('video-picker/sources/_edit');
        (new ReflectionProperty($page->unwrap(), 'macros'))->setValue($page->unwrap(), [
            'forms' => $twig->load('_includes/forms')->unwrap(),
            // Twig keeps an import named `macros` under an escaped key, so it can't clash with its own variable.
            "\u{035C}macros" => $twig->load('verbb-base/_macros')->unwrap(),
        ]);
        $html = $page->renderBlock('details', $variables + ['canManageSourceCredentials' => false]);

        expect($sources->getStoredSourceById($source->id))->toBeInstanceOf(YouTube::class)
            ->and($html)->toContain('You do not have permission to change a source’s provider type.');
    } finally {
        $sources->deleteSourceById($source->id);
    }
});
