<?php

declare(strict_types=1);

use craft\i18n\Formatter;
use craft\web\TemplateResponseBehavior;
use craft\web\View;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\CredentialsSource;
use verbb\videopicker\base\SourceInterface;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\sources\Dailymotion;
use verbb\videopicker\sources\Mux;
use verbb\videopicker\sources\Wistia;
use verbb\videopicker\sources\YouTube;

class UnsavedConnectionCustomSource extends CredentialsSource
{
    public static string $providerHandle = 'unsavedConnectionCustom';

    public ?string $apiKey = null;
}

/**
 * The edit page's variables for a saved source, or for the page that comes back after a save with these changes and no
 * name is refused. `settings` is `false` for a settings page without inputs, and `$config` applies to both handles.
 */
function sourceEditVariables(SourceInterface $source, ?array $changes, array $config = []): array
{
    $sources = VideoPicker::$plugin->getSources();
    $source->name = $source->handle = 'unsavedConnection' . bin2hex(random_bytes(4));
    expect($sources->saveSource($source))->toBeTrue();
    $overrides = new ReflectionProperty($sources, '_overrides');
    $originalOverrides = $overrides->getValue($sources);
    $overrides->setValue($sources, ['sources' => array_fill_keys([$source->handle, $changes['handle'] ?? $source->handle], $config)]);
    AdminUser::login();
    CpRequestContext::activate('actions/video-picker/sources/save');
    Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);

    // Console tests have no session for Craft's fail flash.
    $controller = new class('sources', VideoPicker::$plugin) extends SourcesController {
        public function setFailFlash(?string $default = null, array $settings = []): void
        {
        }
    };

    try {
        $posted = null;

        if ($changes !== null) {
            $type = $changes['type'] ?? get_class($source);
            Craft::$app->getRequest()->setBodyParams([
                'sourceId' => (string)$source->id,
                'type' => $type,
                'name' => '',
                'handle' => $changes['handle'] ?? $source->handle,
                'enabled' => '1',
                'fields' => $changes['fields'] ?? '*',
                'types' => ($changes['settings'] ?? []) === false ? [] : [$type => ($changes['settings'] ?? []) + (isset($changes['type']) ? [] : array_diff_key($source->getSettings(), ['fields' => true, 'scopes' => true]))],
            ]);
            expect($controller->actionSave())->toBeNull();
            $posted = Craft::$app->getUrlManager()->getRouteParams()['source'];
            expect($posted->getErrors('name'))->not->toBe([]);
        }

        return $controller->actionEdit($source->handle, $posted)->getBehavior(TemplateResponseBehavior::NAME)->variables;
    } finally {
        $overrides->setValue($sources, $originalOverrides);
        $sources->deleteSourceById($source->id);
    }
}

it('only offers Connect while the form has the saved connection', function(callable $source, ?array $changes, bool $unsaved) {
    expect(sourceEditVariables($source(), $changes)['connectionUnsaved'] ?? false)->toBe($unsaved);
})->with([
    'saved page' => [fn() => new Mux(['tokenId' => 'id', 'tokenSecret' => 'secret']), null, false],
    'only the name changed' => [fn() => new Mux(['tokenId' => 'id', 'tokenSecret' => 'secret']), [], false],
    'Available Fields changed' => [fn() => new Mux(['tokenId' => 'id', 'tokenSecret' => 'secret']), ['fields' => ''], false],
    'credential changed' => [fn() => new Mux(['tokenId' => 'id', 'tokenSecret' => 'secret']), ['settings' => ['tokenSecret' => 'other']], true],
    'credential changed to an environment variable' => [fn() => new Mux(['tokenId' => 'id', 'tokenSecret' => 'secret']), ['settings' => ['tokenSecret' => '$MUX_SECRET']], true],
    'numerically equal credential' => [fn() => new Mux(['tokenId' => '100', 'tokenSecret' => 'secret']), ['settings' => ['tokenId' => '1e2']], true],
    'handle changed' => [fn() => new Mux(['tokenId' => 'id', 'tokenSecret' => 'secret']), ['handle' => 'unsavedConnectionOther'], true],
    'provider changed' => [fn() => new Mux(['tokenId' => 'id', 'tokenSecret' => 'secret']), ['type' => Wistia::class, 'settings' => ['accessToken' => 'token']], true],
    'ordinary setting changed' => [fn() => new Dailymotion(['apiKey' => 'key', 'apiSecret' => 'secret', 'channelUser' => 'one']), ['settings' => ['channelUser' => 'two']], false],
    'OAuth handle changed' => [fn() => new YouTube(['clientId' => 'id', 'clientSecret' => 'secret']), ['handle' => 'unsavedConnectionOther'], true],
    'Proxy Redirect URI turned on' => [fn() => new YouTube(['clientId' => 'id', 'clientSecret' => 'secret']), ['settings' => ['proxyRedirect' => '1']], true],
    'Proxy Redirect URI unchanged' => [fn() => new YouTube(['clientId' => 'id', 'clientSecret' => 'secret', 'proxyRedirect' => '1']), [], false],
    'Proxy Redirect URI never saved' => [fn() => new YouTube(['clientId' => 'id', 'clientSecret' => 'secret']), ['settings' => ['proxyRedirect' => '0']], false],
    'ordinary OAuth setting changed' => [fn() => new YouTube(['clientId' => 'id', 'clientSecret' => 'secret']), ['settings' => ['privacyEnhanced' => '1']], false],
    'saved OAuth page' => [fn() => new YouTube(['clientId' => 'id', 'clientSecret' => 'secret']), null, false],
    'OAuth credential unchanged' => [fn() => new YouTube(['clientId' => 'id', 'clientSecret' => 'secret']), [], false],
    'OAuth credential changed' => [fn() => new YouTube(['clientId' => 'id', 'clientSecret' => 'secret']), ['settings' => ['clientSecret' => 'other']], true],
]);

it('treats an empty credential on the form like one that was never saved', function() {
    expect(sourceEditVariables(new Mux(['enabled' => false]), ['settings' => ['tokenId' => '', 'tokenSecret' => '']])['connectionUnsaved'])->toBeFalse();
});

it('compares credentials that are only in the config file, without posted settings', function(array $changes, bool $unsaved) {
    $source = new UnsavedConnectionCustomSource();
    expect(sourceEditVariables($source, $changes + ['settings' => false], ['apiKey' => 'configured'])['connectionUnsaved'] ?? false)->toBe($unsaved);
})->with([
    'same handle' => [[], false],
    'handle changed' => [['handle' => 'unsavedConnectionOther'], true],
]);

it('shows a message in place of the buttons while the connection isn’t saved', function(callable $source, string $button) {
    foreach ([[[], true], [['handle' => 'unsavedConnectionOther'], false]] as [$changes, $offered]) {
        $variables = sourceEditVariables($source(), $changes);

        // Console tests have no session for the full page, so render the sidebar with the macros its template imports.
        $twig = Craft::$app->getView()->getTwig();
        $page = $twig->load('video-picker/sources/_edit');
        (new ReflectionProperty($page->unwrap(), 'macros'))->setValue($page->unwrap(), [
            'forms' => $twig->load('_includes/forms')->unwrap(),
            // Twig keeps an import named `macros` under an escaped key, so it can't clash with its own variable.
            "\u{035C}macros" => $twig->load('verbb-base/_macros')->unwrap(),
        ]);
        // Craft's own formatter needs a web user, for the dates under the panel.
        $formatter = Craft::$app->getComponents()['formatter'];
        Craft::$app->set('formatter', new Formatter(['locale' => 'en-US']));

        try {
            $html = $page->renderBlock('details', $variables + ['canManageSourceCredentials' => true, 'saveShortcutRedirect' => '']);
        } finally {
            Craft::$app->set('formatter', $formatter);
        }

        expect(str_contains($html, $button))->toBe($offered)
            ->and(str_contains($html, '>Save this source to connect.<'))->toBe(!$offered);
    }
})->with([
    'credentials source' => [fn() => new Mux(['tokenId' => 'id', 'tokenSecret' => 'secret']), '<pk-connect'],
    'OAuth source' => [fn() => new YouTube(['clientId' => 'id', 'clientSecret' => 'secret']), '<pk-connect-oauth'],
]);
