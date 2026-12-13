<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use verbb\videopicker\fields\VideoPickerField;

it('uses number inputs for whole-number field settings', function(string $setting, string $min) {
    AdminUser::login();

    // A text input accepts "1,800", which Craft then casts to 1.
    $html = (new VideoPickerField([$setting => 12]))->getSettingsHtml();
    $document = new DOMDocument();
    @$document->loadHTML($html);
    $input = (new DOMXPath($document))->query('//input[@name="' . $setting . '"]')->item(0);

    expect($input)->toBeInstanceOf(DOMElement::class)
        ->and($input->getAttribute('type'))->toBe('number')
        ->and($input->getAttribute('min'))->toBe($min)
        ->and($input->getAttribute('value'))->toBe('12');
})->with([
    'Videos Per Page' => ['videosPerPage', '1'],
    'Minimum Duration' => ['minDuration', '0'],
    'Maximum Duration' => ['maxDuration', '0'],
]);
