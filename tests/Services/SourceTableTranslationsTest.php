<?php

declare(strict_types=1);

use craft\web\View;
use Tests\Support\CpRequestContext;
use Tests\Support\NonAdminUser;
use verbb\videopicker\sources\Wistia;
use yii\base\Event;
use yii\i18n\MessageSource;
use yii\i18n\MissingTranslationEvent;

/** The messages the sources table's script translates, by category. */
function sourceTableMessages(): array
{
    $template = file_get_contents(Craft::getAlias('@verbb/videopicker/templates/sources/index.html'));
    preg_match_all("/Craft\.t\('([^']+)', '([^']+)'\)/", $template, $matches, PREG_SET_ORDER);
    $messages = [];

    foreach ($matches as [, $category, $message]) {
        $messages[$category][$message] = $message;
    }

    return array_map(array_values(...), $messages);
}

it('registers every message the sources table translates', function() {
    NonAdminUser::loginWithPermissions(['videoPicker-sources']);
    CpRequestContext::activate('video-picker/sources', 'GET');
    $source = new Wistia(['name' => 'Fixture', 'handle' => 'fixture', 'enabled' => true]);

    // Craft only sends a message to `Craft.t()` when its translation differs, so translate everything.
    $handler = function(MissingTranslationEvent $event) {
        $event->translatedMessage = '[xx] ' . $event->message;
    };

    $view = Craft::$app->getView();
    $language = Craft::$app->language;
    $previousJs = $view->js;
    Event::on(MessageSource::class, MessageSource::EVENT_MISSING_TRANSLATION, $handler);
    // A language without any messages, so that Craft's own are missing too.
    Craft::$app->language = 'xx';

    try {
        $view->js = [];
        $view->renderTemplate('video-picker/sources/index', [
            'sources' => [$source],
            // The full page needs a session, which console tests don't have. Any template does here, as only the script matters.
            'parentLayout' => 'video-picker/_includes/spots/sources',
        ], View::TEMPLATE_MODE_CP);
        $js = implode("\n", $view->js[View::POS_BEGIN] ?? []);
    } finally {
        Event::off(MessageSource::class, MessageSource::EVENT_MISSING_TRANSLATION, $handler);
        Craft::$app->language = $language;
        $view->js = $previousJs;
    }

    preg_match_all('/Craft\.translations\["([^"]+)"\]\[(".*?(?<!\\\\)")\] = /', $js, $matches, PREG_SET_ORDER);
    $registered = [];

    foreach ($matches as [, $category, $message]) {
        $registered[$category][] = json_decode($message);
    }

    $used = sourceTableMessages();
    expect(array_keys($used))->toBe(['app', 'video-picker']);

    foreach ($used as $category => $messages) {
        expect(array_values(array_diff($messages, $registered[$category] ?? [])))->toBe([]);
    }
});

it('has every sources table message in the source translations', function() {
    $used = sourceTableMessages();
    $plugin = require Craft::getAlias('@verbb/videopicker/translations/en/video-picker.php');
    $craft = require Craft::getAlias('@app/translations/en/app.php');

    expect(array_values(array_diff($used['video-picker'], array_keys($plugin))))->toBe([])
        ->and(array_values(array_diff($used['app'], array_keys($craft))))->toBe([]);
});
