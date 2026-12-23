<?php

declare(strict_types=1);

use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\sources\Vimeo;

class VimeoDurationFixture extends Vimeo
{
    public static array $data = [];
    public static array $requested = [];

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        self::$requested[] = explode(',', $options['query']['fields']);
        $data = self::$data + ['uri' => '/videos/262262262', 'name' => 'Fixture', 'link' => 'https://vimeo.com/262262262', 'privacy' => ['view' => 'anybody']];

        return $uri === 'me/videos' ? ['data' => [$data]] : $data;
    }
}

it('treats a Vimeo video that is still processing as having no duration', function(array $data, ?int $expected, string $formatted, string $iso8601) {
    $vimeo = new VimeoDurationFixture(['handle' => 'vimeoDuration' . bin2hex(random_bytes(4)), 'clientId' => 'fixture', 'clientSecret' => 'fixture']);
    VimeoDurationFixture::$data = $data;
    VimeoDurationFixture::$requested = [];

    try {
        foreach ([$vimeo->getVideoById('262262262'), $vimeo->getVideos('uploads')['videos'][0]] as $video) {
            expect($video->duration)->toBe($expected)
                ->and($video->getFormattedDuration())->toBe($formatted)
                ->and($video->getDuration8601())->toBe($iso8601);

            // Duration limits only apply to a known duration.
            if ($expected === null) {
                expect((new VideoPickerField(['minDuration' => 5, 'maxDuration' => 600]))->selectionPolicyError($video))->toBeNull();
            }
        }

        // Vimeo only returns the fields that are asked for.
        expect(VimeoDurationFixture::$requested)->toHaveCount(2)
            ->each->toContain('duration', 'type');
    } finally {
        $vimeo->clearLocalCache();
    }
})->with([
    'still processing' => [['duration' => 0, 'type' => 'video'], null, '', ''],
    'no type returned' => [['duration' => 0], null, '', ''],
    'missing' => [['type' => 'video'], null, '', ''],
    'known' => [['duration' => 60, 'type' => 'video'], 60, '01:00', 'PT1M0S'],
    // A live event has no length yet, so it keeps the live marker.
    'live event' => [['duration' => 0, 'type' => 'live'], 0, '∞', 'PT0S'],
    'recorded live event' => [['duration' => 90, 'type' => 'live'], 90, '01:30', 'PT1M30S'],
]);
