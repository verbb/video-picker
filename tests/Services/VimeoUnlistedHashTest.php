<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\variables\VideoPickerVariable;

/**
 * Models Vimeo for an account that doesn't own an unlisted video. Only the ID with its
 * privacy hash finds it. Public videos (any other ID) resolve by ID alone.
 */
class UnlistedHashVimeo extends Vimeo
{
    public static array $uris = [];

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        self::$uris[] = $uri;

        if ($uri === 'videos/123456789:913062c8ff') {
            return ['uri' => '/videos/123456789:913062c8ff', 'link' => 'https://vimeo.com/123456789/913062c8ff', 'name' => 'Client promo', 'privacy' => ['view' => 'unlisted'], 'duration' => 60];
        }

        if ($uri === 'videos/987654321') {
            return ['uri' => '/videos/987654321', 'link' => 'https://vimeo.com/987654321', 'name' => 'Public video', 'privacy' => ['view' => 'anybody'], 'duration' => 30];
        }

        throw new RuntimeException("The requested video couldn't be found.");
    }
}

/**
 * Save a Vimeo source (stubbed, no network) available to a new field, and run the callback.
 */
function withUnlistedHashFixture(callable $callback): void
{
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Unlisted hash ' . $suffix, 'handle' => 'unlistedHash' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $sources = VideoPicker::$plugin->getSources();
    $source = new UnlistedHashVimeo(['name' => 'Unlisted hash ' . $suffix, 'handle' => 'unlistedHash' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);

    try {
        expect($sources->saveSource($source))->toBeTrue();
        $callback($field, $sources->getSourceById($source->id));
    } finally {
        if ($source->id) {
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['or', ['like', 'videoUrl', '123456789'], ['like', 'videoUrl', '987654321']]);
    }
}

it('looks up an unlisted Vimeo video with the privacy hash from its share link', function(string $url) {
    withUnlistedHashFixture(function(VideoPickerField $field, UnlistedHashVimeo $source) use ($url) {
        UnlistedHashVimeo::$uris = [];
        $video = $field->normalizeValue($url);

        expect($video->getErrors())->toBe([])
            ->and((string)$video->id)->toBe('123456789')
            ->and($video->title)->toBe('Client promo')
            ->and($video->url)->toBe('https://vimeo.com/123456789/913062c8ff')
            ->and(UnlistedHashVimeo::$uris)->toBe(['videos/123456789:913062c8ff']);

        // The stored URL resolves to the same video again.
        $reloaded = $field->normalizeValue($field->serializeValue($video));
        expect($reloaded->hasErrors())->toBeFalse()
            ->and((string)$reloaded->id)->toBe('123456789');
    });
})->with([
    'share link' => ['https://vimeo.com/123456789/913062c8ff'],
    'player link' => ['https://player.vimeo.com/video/123456789?h=913062c8ff'],
]);

it('looks up unlisted Vimeo videos by hash from templates', function() {
    withUnlistedHashFixture(function(VideoPickerField $field, UnlistedHashVimeo $source) {
        UnlistedHashVimeo::$uris = [];
        $video = (new VideoPickerVariable())->getVideoByUrl('https://vimeo.com/123456789/913062c8ff');

        expect($video->getErrors())->toBe([])
            ->and($video->sourceHandle)->toBe($source->handle)
            ->and(UnlistedHashVimeo::$uris)->toBe(['videos/123456789:913062c8ff']);
    });
});

it('still looks up Vimeo links without a hash by ID alone', function(string $url) {
    withUnlistedHashFixture(function(VideoPickerField $field, UnlistedHashVimeo $source) use ($url) {
        UnlistedHashVimeo::$uris = [];
        $video = $source->getVideoByUrl($url);

        expect($video->getErrors())->toBe([])
            ->and($video->title)->toBe('Public video')
            ->and(UnlistedHashVimeo::$uris)->toBe(['videos/987654321']);
    });
})->with([
    'ID link' => ['https://vimeo.com/987654321'],
    'player link' => ['https://player.vimeo.com/video/987654321'],
    'channel link' => ['https://vimeo.com/channels/staffpicks/987654321'],
]);
