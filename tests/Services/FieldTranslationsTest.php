<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\web\View;
use Tests\Support\NonAdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\web\assets\field\VideoPickerAsset;
use yii\base\Event;
use yii\i18n\MessageSource;
use yii\i18n\MissingTranslationEvent;

/**
 * Every `Craft.t('video-picker', '…')` message used by the field and explorer scripts.
 */
function fieldScriptMessages(): array
{
    $messages = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/web/assets/field/src/js', FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if (!preg_match('/\.(ts|js)$/', $file->getFilename())) {
            continue;
        }

        preg_match_all('/Craft\.t\(\s*[\'"]video-picker[\'"]\s*,\s*([\'"`])((?:(?!\1)[^\\\\]|\\\\.)*)\1/s', file_get_contents($file->getPathname()), $matches);

        foreach ($matches[2] as $message) {
            $messages[stripcslashes($message)] = true;
        }
    }

    ksort($messages);

    return array_keys($messages);
}

it('registers every message the field scripts translate', function(bool $static) {
    NonAdminUser::loginWithPermissions(['accessCp', 'videoPicker-explore']);
    $used = fieldScriptMessages();
    expect($used)->not->toBeEmpty();

    // Craft only sends a message to `Craft.t()` when its translation differs, so translate everything.
    $handler = function(MissingTranslationEvent $event) {
        if ($event->category === 'video-picker') {
            $event->translatedMessage = '[de] ' . $event->message;
        }
    };

    $view = Craft::$app->getView();
    $language = Craft::$app->language;
    $previousJs = $view->js;
    $previousBundles = $view->assetBundles;
    // Console requests skip craft-plugin-vite's manifest mapping, so point it at the committed build.
    $vite = VideoPicker::$plugin->get('vite');
    $manifestPath = $vite->manifestPath;
    $serverPublic = $vite->serverPublic;
    $vite->manifestPath = dirname(__DIR__, 2) . '/src/web/assets/field/dist/manifest.json';
    $vite->serverPublic = 'https://example.invalid/cpresources/vp/';
    Event::on(MessageSource::class, MessageSource::EVENT_MISSING_TRANSLATION, $handler);
    Craft::$app->language = 'de';

    try {
        $view->js = [];
        $view->assetBundles = [];
        $field = new VideoPickerField(['handle' => 'video']);
        // A revision, or an entry someone can only view, shows the static input. Craft discards any JavaScript from it.
        $static ? $field->getStaticHtml(null, new Entry()) : $field->getInputHtml(null);

        // Craft does this for each bundle at the end of the page. The others need a full control panel request.
        expect($view->assetBundles)->toHaveKey(VideoPickerAsset::class);
        $view->assetBundles[VideoPickerAsset::class]->registerAssetFiles($view);
        $js = implode("\n", $view->js[View::POS_BEGIN] ?? []);
    } finally {
        Event::off(MessageSource::class, MessageSource::EVENT_MISSING_TRANSLATION, $handler);
        Craft::$app->language = $language;
        $view->js = $previousJs;
        $view->assetBundles = $previousBundles;
        $vite->manifestPath = $manifestPath;
        $vite->serverPublic = $serverPublic;
    }

    preg_match_all('/Craft\.translations\["video-picker"\]\[(".*?(?<!\\\\)")\] = /', $js, $matches);
    $registered = array_map(fn(string $json) => json_decode($json), $matches[1]);

    expect(array_values(array_diff($used, $registered)))->toBe([]);
})->with([
    'an editable field' => false,
    'a read-only field' => true,
]);

it('lists every field script message in the source translations', function() {
    $translations = require dirname(__DIR__, 2) . '/src/translations/en/video-picker.php';

    expect(array_values(array_diff(fieldScriptMessages(), array_keys($translations))))->toBe([]);
});
