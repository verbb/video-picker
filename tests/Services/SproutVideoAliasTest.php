<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\SproutVideo;

class SproutVideoAlias extends SproutVideo
{
    public static bool $down = false;
    public static int $privacy = 2;

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        if (self::$down) {
            throw new RuntimeException('The provider is down.');
        }

        // Sprout's video IDs are followed by a token when they're embedded, but its page URLs don't include it.
        return str_starts_with($uri, 'videos/')
            ? ['id' => substr($uri, 7), 'security_token' => '7ca00d6d622a8e8d', 'title' => 'Saved title', 'privacy' => self::$privacy]
            : [];
    }
}

const SPROUT_ALIAS_ID = 'a098d2bbd33e1c328';
const SPROUT_ALIAS_URL = 'https://sproutvideo.com/videos/' . SPROUT_ALIAS_ID;

function withSproutAlias(callable $test): void
{
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $sources = VideoPicker::$plugin->getSources();
    $field = new VideoPickerField(['name' => 'Sprout alias ' . $suffix, 'handle' => 'sproutAlias' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $created = [];
    $createSource = function(string $name, array $fields) use (&$created, $suffix, $sources) {
        $source = new SproutVideoAlias(['name' => $name . $suffix, 'handle' => $name . $suffix, 'enabled' => true, 'apiKey' => 'fixture', 'fields' => $fields]);
        expect($sources->saveSource($source))->toBeTrue();

        return $created[] = $source;
    };

    try {
        $source = $createSource('sproutAlias', [$field->uid]);
        (new Videos())->getVideoByUrl(SPROUT_ALIAS_URL);
        expect(VideoRecord::findOne(['videoUrl' => SPROUT_ALIAS_URL])->videoId)->toBe(SPROUT_ALIAS_ID . '/7ca00d6d622a8e8d');
        // The provider's cached responses are tagged with the saved source's UID, which this new model doesn't have.
        $sources->getSourceByHandle($source->handle)->clearLocalCache();
        SproutVideoAlias::$down = true;
        $test($field, $createSource);
    } finally {
        SproutVideoAlias::$down = false;
        SproutVideoAlias::$privacy = 2;

        foreach ($created as $source) {
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['like', 'videoUrl', 'sproutvideo.com/']);
    }
}

dataset('Sprout Video URLs', [
    'saved URL' => [SPROUT_ALIAS_URL],
    'http' => ['http://sproutvideo.com/videos/' . SPROUT_ALIAS_ID],
    'www' => ['https://www.sproutvideo.com/videos/' . SPROUT_ALIAS_ID],
    'trailing slash' => [SPROUT_ALIAS_URL . '/'],
    'tracking parameter' => [SPROUT_ALIAS_URL . '?utm_source=mail'],
    'embed URL' => ['https://videos.sproutvideo.com/embed/' . SPROUT_ALIAS_ID . '/7ca00d6d622a8e8d'],
    'embed URL without its token' => ['https://videos.sproutvideo.com/embed/' . SPROUT_ALIAS_ID],
]);

it('uses the saved copy for every URL of a Sprout Video video', function(string $url) {
    withSproutAlias(function(VideoPickerField $field) use ($url) {
        expect((new Videos())->getVideoByUrl($url)->title)->toBe('Saved title')
            ->and((new Videos())->getVideoByUrl($url, false, $field)->title)->toBe('Saved title');
    });
})->with('Sprout Video URLs');

it('clears the saved copy for every URL of a Sprout Video video', function(string $url) {
    withSproutAlias(function() use ($url) {
        expect((new Videos())->clearVideoCache($url))->toBeTrue()
            ->and(VideoRecord::findOne(['videoUrl' => SPROUT_ALIAS_URL]))->toBeNull();
    });
})->with('Sprout Video URLs');

it('doesn’t use the saved copy for another Sprout Video video or token', function(string $url) {
    withSproutAlias(function() use ($url) {
        expect((new Videos())->getVideoByUrl($url)->hasErrors())->toBeTrue()
            ->and((new Videos())->clearVideoCache($url))->toBeFalse()
            ->and(VideoRecord::findOne(['videoUrl' => SPROUT_ALIAS_URL]))->not->toBeNull();
    });
})->with([
    'start of the ID' => ['https://sproutvideo.com/videos/a098d2bbd33e'],
    'longer ID' => [SPROUT_ALIAS_URL . '9'],
    'different case' => ['https://sproutvideo.com/videos/' . strtoupper(SPROUT_ALIAS_ID)],
    'different token' => ['https://videos.sproutvideo.com/embed/' . SPROUT_ALIAS_ID . '/0000000000000000'],
]);

it('keeps a private Sprout Video copy from a field that can’t use every source', function() {
    SproutVideoAlias::$privacy = 1;

    withSproutAlias(function(VideoPickerField $field, callable $createSource) {
        $createSource('sproutAliasOther', []);

        foreach ([SPROUT_ALIAS_URL, 'http://sproutvideo.com/videos/' . SPROUT_ALIAS_ID] as $url) {
            $video = (new Videos())->getVideoByUrl($url, false, $field);
            expect($video->hasErrors())->toBeTrue()
                ->and($video->title)->toBeNull();
        }
    });
});
