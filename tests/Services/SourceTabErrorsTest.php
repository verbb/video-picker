<?php

declare(strict_types=1);

use Tests\Support\CpRequestContext;
use Tests\Support\NonAdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\sources\BunnyStream;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\Wistia;
use verbb\videopicker\sources\YouTube;

use craft\web\TemplateResponseBehavior;
use craft\web\View;

/** The tabs of the source edit page that Craft marks as having errors, by ID. */
function sourceTabsWithErrors(array $variables): array
{
    // The full page needs a session, which console tests don't have, so render the page's tabs on their own.
    $html = Craft::$app->getView()->renderTemplate('video-picker/sources/_edit', $variables + [
        'parentLayout' => '_includes/tabs',
        'currentUser' => Craft::$app->getUser()->getIdentity(),
    ], View::TEMPLATE_MODE_CP);

    $document = new DOMDocument();
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    $tabs = [];

    expect($xpath->query('//a[@role="tab"]')->length)->toBe(3);

    foreach ($xpath->query('//a[@role="tab"][.//*[text()="This tab contains errors"]]') as $tab) {
        $tabs[] = $tab->getAttribute('data-id');
    }

    return $tabs;
}

/** Post the source form, then return the variables of the edit page Craft shows when the save is refused. */
function sourceTabsSaveFailure(array $bodyParams): array
{
    CpRequestContext::activate('actions/video-picker/sources/save');
    Craft::$app->getRequest()->setBodyParams($bodyParams + ['fields' => '*']);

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

it('marks the source edit tabs that hold the errors of a refused save', function(array $params, array $tabs) {
    NonAdminUser::loginWithPermissions(['videoPicker-sources', VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION]);

    expect(sourceTabsWithErrors(sourceTabsSaveFailure($params)))->toBe($tabs);
})->with([
    'missing credentials' => [
        ['type' => BunnyStream::class, 'name' => 'Tab errors fixture', 'handle' => 'tabErrorsFixture', 'enabled' => true],
        ['provider'],
    ],
    'no name' => [
        ['type' => BunnyStream::class, 'name' => '', 'handle' => 'tabErrorsFixture', 'enabled' => false],
        ['source'],
    ],
    'reserved handle and missing credentials' => [
        ['type' => BunnyStream::class, 'name' => 'Tab errors fixture', 'handle' => 'title', 'enabled' => true],
        ['source', 'provider'],
    ],
]);

it('marks the Provider tab when a new provider is refused its reference', function() {
    NonAdminUser::loginWithPermissions(['videoPicker-sources', VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION]);

    expect(sourceTabsWithErrors(sourceTabsSaveFailure([
        'type' => Wistia::class,
        'name' => 'Tab errors fixture',
        'handle' => 'tabErrorsFixture',
        'enabled' => true,
        'types' => [Wistia::class => ['accessToken' => '$CRAFT_SECURITY_KEY']],
    ])))->toBe(['provider']);
});

it('marks tabs for a source manager without the credentials permission', function() {
    $sources = VideoPicker::$plugin->getSources();
    $handle = 'tabErrors' . bin2hex(random_bytes(4));
    $source = new Vimeo(['name' => $handle, 'handle' => $handle, 'enabled' => false]);
    expect($sources->saveSource($source))->toBeTrue();
    NonAdminUser::loginWithPermissions(['videoPicker-sources']);
    $params = ['sourceId' => $source->id, 'name' => $handle, 'handle' => $handle];

    try {
        expect(sourceTabsWithErrors(sourceTabsSaveFailure($params + ['type' => Vimeo::class, 'enabled' => true])))->toBe(['provider'])
            // Provider is in the sidebar, which always shows, so its error doesn't belong to a tab.
            ->and(sourceTabsWithErrors(sourceTabsSaveFailure($params + ['type' => YouTube::class, 'enabled' => false])))->toBe([]);
    } finally {
        $sources->deleteSource($source);
    }
});

it('marks no tabs before a save', function() {
    NonAdminUser::loginWithPermissions(['videoPicker-sources', VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION]);
    CpRequestContext::activate('video-picker/sources/new', 'GET');
    $controller = new SourcesController('sources', VideoPicker::$plugin);

    expect(sourceTabsWithErrors($controller->actionEdit()->getBehavior(TemplateResponseBehavior::NAME)->variables))->toBe([]);
});
