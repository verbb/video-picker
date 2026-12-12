<?php

declare(strict_types=1);

use verbb\videopicker\sources\CloudflareStream;
use verbb\videopicker\sources\Dailymotion;
use verbb\videopicker\sources\Mux;
use verbb\videopicker\sources\SproutVideo;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\Wistia;
use verbb\videopicker\sources\YouTube;

function setTranslationDebugOutput(bool $enabled): void
{
    Craft::$app->getConfig()->getGeneral()->translationDebugOutput = $enabled;

    // I18N memoises the setting on first use.
    (new ReflectionProperty(Craft::$app->getI18n(), '_translationDebugOutput'))->setValue(Craft::$app->getI18n(), null);
}

it('keeps embed URLs intact when translation debug output is on', function() {
    $original = Craft::$app->getConfig()->getGeneral()->translationDebugOutput;
    $sources = [
        'https://www.youtube.com/embed/abc123' => new YouTube(['handle' => 'yt']),
        'https://player.vimeo.com/video/abc123' => new Vimeo(['handle' => 'vimeo']),
        'https://fast.wistia.net/embed/iframe/abc123' => new Wistia(['handle' => 'wistia']),
        'https://player.mux.com/abc123' => new Mux(['handle' => 'mux']),
        'https://videos.sproutvideo.com/embed/abc123' => new SproutVideo(['handle' => 'sprout']),
        'https://iframe.videodelivery.net/abc123' => new CloudflareStream(['handle' => 'cf']),
        'https://www.dailymotion.com/embed/video/abc123' => new Dailymotion(['handle' => 'dm']),
    ];

    try {
        setTranslationDebugOutput(true);
        expect(Craft::t('app', 'Save'))->toBe('@Save@');

        foreach ($sources as $expected => $source) {
            expect(strtok($source->getEmbedUrl('abc123', ['autoplay' => true]), '?'))->toBe($expected);
        }

        expect($sources['https://fast.wistia.net/embed/iframe/abc123']->getEmbedHtml('abc123'))
            ->toContain('src="https://fast.wistia.net/embed/iframe/abc123"');
    } finally {
        setTranslationDebugOutput((bool)$original);
    }
});
