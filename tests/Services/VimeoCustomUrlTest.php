<?php

declare(strict_types=1);

use craft\helpers\StringHelper;
use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Vimeo;

class CustomUrlVimeo extends Vimeo
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        return [
            'uri' => '/videos/' . basename($uri), 'link' => 'https://vimeo.com/fixtureuser/custom-name',
            'name' => 'Custom URL video', 'width' => 1920, 'height' => 1080,
        ];
    }
}

class CustomUrlVideos extends Videos
{
    public static int $requests = 0;

    // Stands in for Vimeo's page and oEmbed lookup of a custom URL.
    public function getEmbedData(string $url): array
    {
        self::$requests++;

        return [
            'title' => 'Custom URL video',
            'url' => $url,
            'code' => '<iframe src="https://player.vimeo.com/video/123456789?badge=0&amp;app_id=58479" allowfullscreen></iframe>',
            'hasProviderCode' => true,
        ];
    }
}

it('stores a URL the Vimeo source can parse back to the same video', function(array $data, string $expected) {
    $parser = new ReflectionMethod(Vimeo::class, '_parseVideo');
    $video = $parser->invoke(new Vimeo(['handle' => 'vimeo']), $data);

    expect($video->url)->toBe($expected)
        ->and((new Vimeo())->getVideoIdFromUrl($video->url))->toBe('123456789');
})->with([
    'ID link' => [['uri' => '/videos/123456789', 'link' => 'https://vimeo.com/123456789'], 'https://vimeo.com/123456789'],
    'unlisted link' => [['uri' => '/videos/123456789', 'link' => 'https://vimeo.com/123456789/913062c8ff'], 'https://vimeo.com/123456789/913062c8ff'],
    'custom URL' => [['uri' => '/videos/123456789', 'link' => 'https://vimeo.com/fixtureuser/custom-name'], 'https://vimeo.com/123456789'],
    'custom URL with numeric user' => [['uri' => '/videos/123456789', 'link' => 'https://vimeo.com/2020films/custom-name'], 'https://vimeo.com/123456789'],
    'unlisted custom URL' => [['uri' => '/videos/123456789:913062c8ff', 'link' => 'https://vimeo.com/fixtureuser/custom-name'], 'https://vimeo.com/123456789/913062c8ff'],
]);

it('reads a Vimeo video ID only from a whole path segment', function(string $url, ?string $expected) {
    expect((new Vimeo())->getVideoIdFromUrl($url))->toBe($expected);
})->with([
    'custom URL with numeric user' => ['https://vimeo.com/2020films/our-story', null],
    'custom URL with digit-led user' => ['https://vimeo.com/1stavemachine/reel-2024', null],
    'ID' => ['https://vimeo.com/76979871', '76979871'],
    'unlisted' => ['https://vimeo.com/76979871/913062c8ff', '76979871'],
    'query string' => ['https://vimeo.com/76979871?share=copy', '76979871'],
    'fragment' => ['https://vimeo.com/76979871#t=10s', '76979871'],
    'player' => ['https://player.vimeo.com/video/76979871?h=913062c8ff', '76979871'],
    'channel' => ['https://vimeo.com/channels/staffpicks/76979871', '76979871'],
    'album' => ['https://vimeo.com/album/123/video/76979871', '76979871'],
]);

it('saves Vimeo videos that have a custom URL', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Custom URL', 'handle' => 'customUrl' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $sources = VideoPicker::$plugin->getSources();
    $source = new CustomUrlVimeo(['name' => 'Custom URL ' . $suffix, 'handle' => 'customUrl' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);
    $url = 'https://vimeo.com/123456789';

    try {
        expect($sources->saveSource($source))->toBeTrue();
        $selected = $field->normalizeValue($url);
        $stored = $field->serializeValue($selected);
        $reloaded = $field->normalizeValue($stored);

        expect($stored)->toBe($url)
            ->and($reloaded->hasErrors())->toBeFalse()
            ->and((string)$reloaded->id)->toBe('123456789')
            ->and($reloaded->width)->toBe(1920);
    } finally {
        if ($source->id) {
            $sources->deleteSource($source);
        }
        VideoRecord::deleteAll(['videoUrl' => $url]);
        Craft::$app->getFields()->deleteField($field);
    }
});

it('resolves pasted and previously stored Vimeo custom URLs through the Vimeo source', function(bool $allowed, string $alias) {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Custom URL alias', 'handle' => 'customAlias' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $plugin = VideoPicker::$plugin;
    $sources = $plugin->getSources();
    $original = $plugin->get('videos');
    // A source that doesn't allow this field must not resolve the alias for it.
    $source = new CustomUrlVimeo(['name' => 'Custom URL alias ' . $suffix, 'handle' => 'customAlias' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$allowed ? $field->uid : StringHelper::UUID()]]);
    $url = 'https://vimeo.com/123456789';

    try {
        expect($sources->saveSource($source))->toBeTrue();
        $plugin->set('videos', new CustomUrlVideos());
        CustomUrlVideos::$requests = 0;
        $video = $field->normalizeValue($alias);

        expect(CustomUrlVideos::$requests)->toBe(1)
            ->and(VideoRecord::findOne(['videoUrl' => $alias]))->toBeNull();

        if ($allowed) {
            expect($video->hasErrors())->toBeFalse()
                ->and($video->generic)->toBeFalse()
                ->and((string)$video->id)->toBe('123456789')
                ->and($video->sourceHandle)->toBe($source->handle)
                ->and($field->serializeValue($video))->toBe($url);
        } else {
            expect($video->hasErrors('url'))->toBeTrue();
        }
    } finally {
        $plugin->set('videos', $original);
        CustomUrlVideos::$requests = 0;
        if ($source->id) {
            $sources->deleteSource($source);
        }
        VideoRecord::deleteAll(['videoUrl' => [$url, $alias]]);
        Craft::$app->getFields()->deleteField($field);
    }
})->with([
    'field uses the source' => [true],
    'field does not use the source' => [false],
])->with([
    'custom URL' => ['https://vimeo.com/fixtureuser/custom-name'],
    'custom URL with numeric user' => ['https://vimeo.com/2020films/custom-name'],
]);
