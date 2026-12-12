<?php

declare(strict_types=1);

use craft\web\View;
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

it('registers every message the field scripts translate', function() {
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
    Event::on(MessageSource::class, MessageSource::EVENT_MISSING_TRANSLATION, $handler);
    Craft::$app->language = 'de';

    try {
        $view->js = [];
        $view->renderTemplate('video-picker/_field/input', ['name' => 'video', 'value' => '', 'componentSettings' => '{}'], View::TEMPLATE_MODE_CP);
        $js = implode("\n", $view->js[View::POS_BEGIN] ?? []);
    } finally {
        Event::off(MessageSource::class, MessageSource::EVENT_MISSING_TRANSLATION, $handler);
        Craft::$app->language = $language;
        $view->js = $previousJs;
    }

    preg_match_all('/Craft\.translations\["video-picker"\]\[(".*?(?<!\\\\)")\] = /', $js, $matches);
    $registered = array_map(fn(string $json) => json_decode($json), $matches[1]);

    expect(array_values(array_diff($used, $registered)))->toBe([]);
});

it('lists every field script message in the source translations', function() {
    $translations = require dirname(__DIR__, 2) . '/src/translations/en/video-picker.php';

    expect(array_values(array_diff(fieldScriptMessages(), array_keys($translations))))->toBe([]);
});
