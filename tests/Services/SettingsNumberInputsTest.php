<?php

declare(strict_types=1);

use craft\web\View;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;

it('uses number inputs for whole-number plugin settings', function(string $template, string $setting, string $min, ?string $max) {
    AdminUser::login();
    $view = Craft::$app->getView();
    $templateMode = $view->getTemplateMode();
    $originalRequest = Craft::$app->getRequest();

    try {
        CpRequestContext::activate($template, 'GET');
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);

        // Render only the form fields, with the page's imports, as the full CP layout needs a web session.
        $source = $view->getTwig()->getLoader()->getSourceContext($template)->getCode();
        expect(preg_match('/{% block settingsContent %}(.*){% endblock %}/s', $source, $match))->toBe(1);
        $html = $view->renderString(
            "{% import '_includes/forms' as forms %}{% import 'verbb-base/_macros' as macros %}" . $match[1],
            ['settings' => VideoPicker::$plugin->getSettings()],
            View::TEMPLATE_MODE_CP,
        );
    } finally {
        $view->setTemplateMode($templateMode);
        Craft::$app->set('request', $originalRequest);
    }

    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);

    try {
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }

    $input = (new DOMXPath($document))->query('//input[@name="' . $setting . '"]')->item(0);

    expect($input)->toBeInstanceOf(DOMElement::class)
        ->and($input->getAttribute('type'))->toBe('number')
        ->and($input->getAttribute('min'))->toBe($min)
        ->and($input->getAttribute('max'))->toBe($max ?? '')
        ->and($input->getAttribute('value'))->toBe((string)VideoPicker::$plugin->getSettings()->$setting);
})->with([
    'Videos Per Page' => ['video-picker/settings', 'videosPerPage', '1', '50'],
    'Provider Cache Duration' => ['video-picker/settings/cache', 'providerCacheDuration', '60', null],
    'Provider Search Cache Duration' => ['video-picker/settings/cache', 'providerSearchCacheDuration', '60', null],
    'Embed Cache Duration' => ['video-picker/settings/cache', 'embedCacheDuration', '60', null],
    'Embed Error Cache Duration' => ['video-picker/settings/cache', 'embedErrorCacheDuration', '0', null],
    'Video Cache Duration' => ['video-picker/settings/cache', 'videoCacheDuration', '3600', null],
]);
