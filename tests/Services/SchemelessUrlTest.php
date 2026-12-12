<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\sources\YouTube;

class SchemelessUrlYouTube extends YouTube
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        $id = (string)($options['query']['id'] ?? '');

        return ['items' => [['id' => $id, 'snippet' => ['title' => 'Stub ' . $id, 'publishedAt' => '2026-09-16T00:00:00Z'], 'contentDetails' => ['duration' => 'PT1M'], 'status' => ['privacyStatus' => 'public']]]];
    }
}

it('saves URLs the field preview resolves without a scheme or with non-ASCII characters', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Schemeless ' . $suffix, 'handle' => 'schemeless' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $source = new SchemelessUrlYouTube(['name' => 'Schemeless ' . $suffix, 'handle' => 'schemeless' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();

    try {
        foreach ([
            'www.youtube.com/watch?v=schemeUrl01' => 'https://youtu.be/schemeUrl01',
            'youtu.be/schemeUrl02' => 'https://youtu.be/schemeUrl02',
            'youtube.com/watch?v=schemeUrl03' => 'https://youtu.be/schemeUrl03',
            'https://www.youtube.com/watch?v=schemeUrl04&ab_channel=Café' => 'https://youtu.be/schemeUrl04',
            'https://www.youtube.com/watch?v=schemeUrl05' => 'https://youtu.be/schemeUrl05',
        ] as $url => $saved) {
            $video = $field->normalizeValue($url, null);

            expect($video->getErrors())->toBe([])
                ->and($video->title)->toBe('Stub ' . substr($saved, -11))
                ->and($field->serializeValue($video, null))->toBe($saved);
        }

        // Text that isn't a URL is still refused.
        expect($field->normalizeValue('not a video', null)->getFirstError('url'))->toBe('Unable to find the video.');
    } finally {
        VideoPicker::$plugin->getSources()->deleteSource($source);
        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['like', 'videoUrl', 'schemeUrl']);
    }
});
