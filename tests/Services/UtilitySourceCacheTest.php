<?php

declare(strict_types=1);

use craft\web\View;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\sources\YouTube;
use verbb\videopicker\utilities\VideosUtility;

it('shows source names as written in the utility’s source cache dropdown', function() {
    AdminUser::login();
    $name = 'Client\'s YouTube & "Promos" ' . bin2hex(random_bytes(3));
    $source = new YouTube(['name' => $name, 'handle' => 'utilityName' . bin2hex(random_bytes(4)), 'enabled' => false]);
    $sources = VideoPicker::$plugin->getSources();
    $view = Craft::$app->getView();
    $templateMode = $view->getTemplateMode();

    try {
        expect($sources->saveSource($source))->toBeTrue();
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

        $option = (new DOMXPath($dom))->query('//select[@name="sourceId"]/option[@value="' . $source->id . '"]')->item(0);

        expect($option?->textContent)->toBe($name);
    } finally {
        $view->setTemplateMode($templateMode);

        if ($source->id) {
            $sources->deleteSourceById($source->id);
        }
    }
});

it('doesn’t offer to clear a source cache when there are no sources', function() {
    AdminUser::login();
    $view = Craft::$app->getView();
    $templateMode = $view->getTemplateMode();

    // With no sources, the select would be empty and the form would post no `sourceId`.
    expect(VideoPicker::$plugin->getSources()->getAllSources())->toBeEmpty();

    try {
        CpRequestContext::activate('utilities/video-picker', 'GET');
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $html = VideosUtility::contentHtml();

        expect($html)->not->toContain('name="sourceId"')
            ->and($html)->not->toContain('Clear Source Cache')
            ->and($html)->toContain('No sources exist yet.')
            // The video cache form is unaffected.
            ->and($html)->toContain('Clear Video Cache');
    } finally {
        $view->setTemplateMode($templateMode);
    }
});
