<?php

declare(strict_types=1);

use craft\base\Field;
use craft\db\Query;
use craft\db\Table;
use craft\elements\GlobalSet;
use craft\events\DefineFieldHtmlEvent;
use craft\events\DefineFieldKeywordsEvent;
use craft\events\FieldElementEvent;
use craft\fieldlayoutelements\CustomField;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\sources\YouTube;
use yii\base\Event;

class FieldEventsYouTube extends YouTube
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        return ['items' => [['id' => 'fieldEvent1', 'snippet' => ['title' => 'Event fixture', 'description' => 'Fixture description', 'channelTitle' => 'Fixture Channel', 'publishedAt' => '2026-09-16T00:00:00Z'], 'contentDetails' => ['duration' => 'PT1M'], 'status' => ['privacyStatus' => 'public']]]];
    }
}

/**
 * Save a searchable Video Picker field on a global set, with a stubbed YouTube source, and run the callback.
 */
function withFieldEventsFixture(callable $callback): void
{
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $fields = Craft::$app->getFields();
    $field = new VideoPickerField(['name' => 'Field events ' . $suffix, 'handle' => 'fieldEvents' . $suffix, 'searchable' => true]);
    expect($fields->saveField($field))->toBeTrue();
    $source = new FieldEventsYouTube(['name' => 'Field events ' . $suffix, 'handle' => 'fieldEvents' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();
    $layout = new FieldLayout(['type' => GlobalSet::class]);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)]])]);
    expect($fields->saveLayout($layout))->toBeTrue();
    $set = new GlobalSet(['name' => 'Field events ' . $suffix, 'handle' => 'fieldEvents' . $suffix, 'fieldLayoutId' => $layout->id]);
    $set->setFieldLayout($layout);

    try {
        expect(Craft::$app->getGlobals()->saveSet($set))->toBeTrue();
        $callback($field, $set);
    } finally {
        if ($set->id) {
            Craft::$app->getGlobals()->deleteSet($set);
        }

        VideoPicker::$plugin->getSources()->deleteSource($source);
        $fields->deleteField($field);
        VideoRecord::deleteAll(['like', 'videoUrl', 'fieldEvent1']);
    }
}

it('lets listeners replace the search keywords', function() {
    withFieldEventsFixture(function(VideoPickerField $field, GlobalSet $set) {
        $set->setFieldValue($field->handle, 'https://youtu.be/fieldEvent1');
        expect(Craft::$app->getElements()->saveElement($set))->toBeTrue();
        $value = $set->getFieldValue($field->handle);

        // Without a listener, the field still indexes its own keywords.
        expect($field->getSearchKeywords($value, $set))->toContain('Event fixture')->toContain('Fixture Channel');

        $calls = 0;
        $handler = function(DefineFieldKeywordsEvent $event) use (&$calls) {
            $calls++;
            $event->keywords = 'customkeyword';
            $event->handled = true;
        };
        Event::on(VideoPickerField::class, Field::EVENT_DEFINE_KEYWORDS, $handler);

        try {
            expect($field->getSearchKeywords($value, $set))->toBe('customkeyword');
            expect($calls)->toBe(1);
            expect(Craft::$app->getSearch()->indexElementAttributes($set))->toBeTrue();
            expect($calls)->toBe(2);
            $keywords = (new Query())->select('keywords')->from(Table::SEARCHINDEX)
                ->where(['elementId' => $set->id, 'fieldId' => $field->id])->scalar();
            expect(trim((string)$keywords))->toBe('customkeyword');
        } finally {
            Event::off(VideoPickerField::class, Field::EVENT_DEFINE_KEYWORDS, $handler);
        }
    });
});

it('lets listeners change the input HTML', function() {
    withFieldEventsFixture(function(VideoPickerField $field, GlobalSet $set) {
        $calls = 0;
        $handler = function(DefineFieldHtmlEvent $event) use (&$calls) {
            $calls++;
            $event->html .= '<p class="hook-marker">hooked ' . $event->sender->handle . '</p>';
        };

        // Console requests skip craft-plugin-vite's manifest mapping, so point it at the committed build.
        $vite = VideoPicker::$plugin->get('vite');
        $manifestPath = $vite->manifestPath;
        $serverPublic = $vite->serverPublic;
        $vite->manifestPath = dirname(__DIR__, 2) . '/src/web/assets/field/dist/manifest.json';
        $vite->serverPublic = 'https://example.invalid/cpresources/vp/';
        Event::on(VideoPickerField::class, Field::EVENT_DEFINE_INPUT_HTML, $handler);

        try {
            $html = $field->getInputHtml(null, $set);
            expect($html)->toContain('vp-input-component')->toContain('hooked ' . $field->handle);
            expect($calls)->toBe(1);

            // The element stays optional, as it was before the input moved into inputHtml().
            $html = $field->getInputHtml(null);
            expect($html)->toContain('vp-input-component')->toContain('hooked ' . $field->handle);
            expect(substr_count($html, 'hook-marker'))->toBe(1);
            expect($calls)->toBe(2);

            expect($set->getFieldLayout()->createForm($set)->render())->toContain('hooked ' . $field->handle);
            expect($calls)->toBe(3);
        } finally {
            Event::off(VideoPickerField::class, Field::EVENT_DEFINE_INPUT_HTML, $handler);
            $vite->manifestPath = $manifestPath;
            $vite->serverPublic = $serverPublic;
        }
    });
});

it('fires the after element save event and still seeds the video cache', function() {
    withFieldEventsFixture(function(VideoPickerField $field, GlobalSet $set) {
        $calls = [];
        $handler = function(FieldElementEvent $event) use (&$calls) {
            $calls[] = [$event->sender->handle, $event->element->id, $event->isNew];
        };
        Event::on(VideoPickerField::class, Field::EVENT_AFTER_ELEMENT_SAVE, $handler);

        try {
            $set->setFieldValue($field->handle, 'https://youtu.be/fieldEvent1');
            expect(Craft::$app->getElements()->saveElement($set))->toBeTrue();
            expect($calls)->toBe([[$field->handle, $set->id, false]]);
            expect(VideoRecord::find()->where(['like', 'videoUrl', 'fieldEvent1'])->exists())->toBeTrue();
        } finally {
            Event::off(VideoPickerField::class, Field::EVENT_AFTER_ELEMENT_SAVE, $handler);
        }
    });
});
