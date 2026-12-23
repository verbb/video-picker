<?php

declare(strict_types=1);

use craft\web\View;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\sources\YouTube;
use verbb\videopicker\utilities\VideosUtility;

it('lists sources in the utility’s source cache dropdown in their Sources page order', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(3));
    $sources = VideoPicker::$plugin->getSources();
    $view = Craft::$app->getView();
    $templateMode = $view->getTemplateMode();
    $originalRequest = Craft::$app->getRequest();
    $created = [];

    try {
        foreach (['Alpha', 'Bravo', 'Charlie'] as $name) {
            $source = new YouTube(['name' => $name . ' ' . $suffix, 'handle' => 'utilityOrder' . $name . $suffix, 'enabled' => false]);
            expect($sources->saveSource($source))->toBeTrue();
            $created[] = $source;
        }

        CpRequestContext::activate('utilities/video-picker', 'GET');
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $html = VideosUtility::contentHtml();

        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $options = [];

        foreach ((new DOMXPath($dom))->query('//select[@name="sourceId"]/option') as $option) {
            $options[] = (int)$option->getAttribute('value');
        }

        $expected = array_map(fn($source) => $source->id, $sources->getAllSources());

        // The Sources page and the explorer list sources by sort order, and the first option is the one preselected.
        expect($options)->toBe($expected)
            ->and(array_values(array_intersect($options, array_map(fn($source) => $source->id, $created))))
            ->toBe(array_map(fn($source) => $source->id, $created));
    } finally {
        $view->setTemplateMode($templateMode);
        Craft::$app->set('request', $originalRequest);

        foreach ($created as $source) {
            $sources->deleteSourceById($source->id);
        }
    }
});
