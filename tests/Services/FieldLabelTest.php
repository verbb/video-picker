<?php

declare(strict_types=1);

use craft\helpers\Cp;
use craft\web\View;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;

/**
 * Render the field with its label in each namespace, as Craft's `CustomField::formHtml()` does, and return the posted
 * name of whatever each label's `for` points at.
 */
function fieldLabelTargets(array $namespaces): array
{
    // Console requests skip craft-plugin-vite's manifest mapping, so point it at the committed build.
    $vite = VideoPicker::$plugin->get('vite');
    $manifestPath = $vite->manifestPath;
    $serverPublic = $vite->serverPublic;
    $vite->manifestPath = dirname(__DIR__, 2) . '/src/web/assets/field/dist/manifest.json';
    $vite->serverPublic = 'https://example.invalid/cpresources/vp/';
    $field = new VideoPickerField(['name' => 'Featured Video', 'handle' => 'fieldLabel']);
    $html = '';

    try {
        foreach ($namespaces as $namespace) {
            $html .= Craft::$app->getView()->namespaceInputs(Cp::fieldHtml($field->getInputHtml(null), [
                'id' => $field->getInputId(),
                'label' => $field->name,
            ]), $namespace);
        }
    } finally {
        $vite->manifestPath = $manifestPath;
        $vite->serverPublic = $serverPublic;
    }

    $document = new DOMDocument();
    $document->loadHTML('<!DOCTYPE html><meta charset="utf-8">' . $html, LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $targets = [];

    foreach ($xpath->query('//label') as $label) {
        $for = $label->getAttribute('for');
        $names = [];

        foreach ($xpath->query(sprintf('//*[@id="%s"]', $for)) as $target) {
            $names[] = $xpath->evaluate('string(.//input[@data-video-picker-value]/@name)', $target);
        }

        $targets[] = [$for, $names];
    }

    return $targets;
}

it('points each copy of the field’s label at its own input', function() {
    expect(fieldLabelTargets(['fields', 'fields[blocks][entries][uid:one][fields]', 'fields[blocks][entries][uid:two][fields]', 'slideout[fields]']))->toBe([
        ['fields-fieldLabel', ['fields[fieldLabel]']],
        ['fields-blocks-entries-uid-one-fields-fieldLabel', ['fields[blocks][entries][uid:one][fields][fieldLabel]']],
        ['fields-blocks-entries-uid-two-fields-fieldLabel', ['fields[blocks][entries][uid:two][fields][fieldLabel]']],
        ['slideout-fields-fieldLabel', ['slideout[fields][fieldLabel]']],
    ]);
});

it('keeps the input id the field reports', function() {
    expect((new VideoPickerField(['handle' => 'fieldLabel']))->getInputId())->toBe('fieldLabel');
});

it('renders the input template without an id', function() {
    // A field class that overrides `inputHtml()` can render the template with the variables it had before `id`.
    $html = Craft::$app->getView()->renderTemplate('video-picker/_field/input', [
        'name' => 'fieldLabel',
        'value' => '',
        'componentSettings' => '{}',
    ], View::TEMPLATE_MODE_CP);

    expect($html)->toContain('<div class="vp-input-component"')->not->toContain(' id=');
});
