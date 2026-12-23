<?php

declare(strict_types=1);

use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\web\View;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\sources\BunnyStream;
use verbb\videopicker\sources\Vimeo;

/**
 * Render a refused source's Provider tab, with config overriding one credential, as the given saved user.
 */
function providerTabWithOverride(string $type, array $settings, array $overrides, bool $admin): string
{
    $sources = VideoPicker::$plugin->getSources();
    $overridesProperty = new ReflectionProperty($sources, '_overrides');
    $original = $overridesProperty->getValue($sources);
    $edition = Craft::$app->edition;
    $user = null;

    try {
        CpRequestContext::activate('video-picker/sources/new', 'GET');
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);

        if ($admin) {
            AdminUser::login();
        } else {
            Craft::$app->edition = CmsEdition::Pro;
            $name = 'credential-manager-' . bin2hex(random_bytes(4));
            $user = new User(['username' => $name, 'email' => $name . '@example.test', 'active' => true]);
            expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp', 'accessPlugin-video-picker', 'videoPicker-sources', VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION]);
            expect($user->can(VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION))->toBeTrue();
            Craft::$app->getUser()->setIdentity($user);
        }

        $overridesProperty->setValue($sources, ['sources' => ['literalOverride' => $overrides]]);
        $source = $sources->createSource(['type' => $type, 'name' => 'Literal override', 'handle' => 'literalOverride', 'enabled' => true, 'settings' => $settings]);
        expect($source->validate())->toBeFalse();

        return $source->getSettingsHtml();
    } finally {
        $overridesProperty->setValue($sources, $original);
        AdminUser::login();

        if ($user?->id) {
            // Craft's own delete ends the user's sessions, which console tests don't have. The rest cascades.
            Db::delete('{{%elements}}', ['id' => $user->id]);
        }

        Craft::$app->edition = $edition;
    }
}

it('shows a setting’s error when config sets another credential to a literal value', function(string $type, array $settings, array $overrides, string $error, bool $admin) {
    $html = providerTabWithOverride($type, $settings, $overrides, $admin);

    expect($html)->toContain($error)
        ->and($html)->not->toContain('literal-value');
})->with([
    'credentials source' => [BunnyStream::class, ['libraryId' => '', 'streamApiKey' => ''], ['streamApiKey' => 'literal-value'], 'Library Id cannot be blank.'],
    'OAuth source' => [Vimeo::class, ['clientId' => '', 'clientSecret' => ''], ['clientId' => 'literal-value'], 'Client Secret cannot be blank.'],
])->with(['admin' => [true], 'credential manager' => [false]]);
