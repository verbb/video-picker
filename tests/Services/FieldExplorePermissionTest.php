<?php

declare(strict_types=1);

use Tests\Support\NonAdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;

use craft\helpers\Json;

/**
 * Render the field input for a user with the given permissions and return its component settings.
 */
function explorePermissionInputSettings(array $permissions): array
{
    NonAdminUser::loginWithPermissions($permissions);

    // Console requests skip craft-plugin-vite's manifest mapping, so point it at the committed build.
    $vite = VideoPicker::$plugin->get('vite');
    $manifestPath = $vite->manifestPath;
    $serverPublic = $vite->serverPublic;
    $vite->manifestPath = dirname(__DIR__, 2) . '/src/web/assets/field/dist/manifest.json';
    $vite->serverPublic = 'https://example.invalid/cpresources/vp/';

    try {
        $html = (new VideoPickerField(['handle' => 'explorePermissionField']))->getInputHtml(null);
    } finally {
        $vite->manifestPath = $manifestPath;
        $vite->serverPublic = $serverPublic;
    }

    preg_match('/data-settings="([^"]*)"/', $html, $match);

    return Json::decode(html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5));
}

it('offers Browse and live lookup only to users who can explore videos', function() {
    $without = explorePermissionInputSettings(['accessCp']);
    $with = explorePermissionInputSettings(['accessCp', 'videoPicker-explore']);

    expect($without['showExplorer'])->toBeFalse()
        ->and($without['allowLookup'])->toBeFalse()
        ->and($without['allowUrlInput'])->toBeTrue()
        ->and($with['showExplorer'])->toBeTrue()
        ->and($with['allowLookup'])->toBeTrue();
});
