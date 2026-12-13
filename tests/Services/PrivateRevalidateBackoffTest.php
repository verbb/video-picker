<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Vimeo;

class PrivateBackoffVimeo extends Vimeo
{
    public static int $calls = 0;
    public bool $fail = false;

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        self::$calls++;

        if ($this->fail) {
            throw new RuntimeException('429 Too Many Requests');
        }

        $id = basename($uri);

        return [
            'uri' => '/videos/' . $id, 'link' => 'https://vimeo.com/' . $id,
            'name' => 'Private video', 'privacy' => ['view' => 'disable'],
        ];
    }
}

const PRIVATE_BACKOFF_URL = 'https://vimeo.com/876543219';

function privateBackoffField(string $handle): VideoPickerField
{
    $field = new VideoPickerField(['name' => $handle, 'handle' => $handle]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();

    return $field;
}

function privateBackoffSource(string $handle, VideoPickerField $field): PrivateBackoffVimeo
{
    $source = new PrivateBackoffVimeo([
        'name' => $handle, 'handle' => $handle, 'enabled' => true,
        'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid],
    ]);
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();

    return $source;
}

/** Each read stands in for a separate request, with no request memo. */
function privateBackoffRead(VideoPickerField $field, bool $refresh = false)
{
    return (new Videos())->getVideoByUrl(PRIVATE_BACKOFF_URL, $refresh, $field);
}

function privateBackoffSetFail(PrivateBackoffVimeo $source, bool $fail): void
{
    // Sources load from the database for each lookup, so persist the flag.
    $source->fail = $fail;
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();
}

function privateBackoffCleanup(array $sources, array $fields): void
{
    PrivateBackoffVimeo::$calls = 0;

    foreach ($sources as $source) {
        if ($source?->id) {
            VideoPicker::$plugin->getSources()->deleteSource($source);
        }
    }

    foreach ($fields as $field) {
        if ($field?->id) {
            Craft::$app->getFields()->deleteField($field);
        }
    }

    VideoRecord::deleteAll(['videoUrl' => PRIVATE_BACKOFF_URL]);
    Craft::$app->getCache()->flush();
}

it('backs off after a private field video fails to revalidate, without serving the snapshot', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = privateBackoffField('privateBackoff' . $suffix);
    $otherField = privateBackoffField('privateOther' . $suffix);
    $source = $other = null;

    try {
        Craft::$app->getCache()->flush();
        $source = privateBackoffSource('privateBackoff' . $suffix, $field);
        // A source this field can't use keeps its private videos checked on every read.
        $other = privateBackoffSource('privateOther' . $suffix, $otherField);
        expect(privateBackoffRead($field)->private)->toBeTrue();

        privateBackoffSetFail($source, true);
        PrivateBackoffVimeo::$calls = 0;

        for ($i = 0; $i < 5; $i++) {
            $video = privateBackoffRead($field);
            expect($video->hasErrors('url'))->toBeTrue()
                ->and($video->getFirstError('url'))->toBe('429 Too Many Requests')
                ->and($video->title)->toBeNull()
                ->and($video->url)->toBe(PRIVATE_BACKOFF_URL);
        }

        // One failed attempt, then the backoff holds for the following requests.
        expect(PrivateBackoffVimeo::$calls)->toBe(1);

        // Refresh still asks the provider, and a successful one ends the backoff.
        privateBackoffSetFail($source, false);
        expect(privateBackoffRead($field, true)->title)->toBe('Private video');
        $video = privateBackoffRead($field);
        expect($video->hasErrors())->toBeFalse()
            ->and($video->title)->toBe('Private video')
            ->and(PrivateBackoffVimeo::$calls)->toBe(3);
    } finally {
        privateBackoffCleanup([$source, $other], [$field, $otherField]);
    }
});

it('keeps the private backoff to the sources that failed', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $failingField = privateBackoffField('privateFailing' . $suffix);
    $workingField = privateBackoffField('privateWorking' . $suffix);
    $failing = $working = null;

    try {
        Craft::$app->getCache()->flush();
        $failing = privateBackoffSource('privateFailing' . $suffix, $failingField);
        $working = privateBackoffSource('privateWorking' . $suffix, $workingField);
        expect(privateBackoffRead($workingField)->private)->toBeTrue();

        privateBackoffSetFail($failing, true);
        expect(privateBackoffRead($failingField)->hasErrors('url'))->toBeTrue();

        // Another field's account still verifies the video itself.
        PrivateBackoffVimeo::$calls = 0;
        $video = privateBackoffRead($workingField);
        expect($video->hasErrors())->toBeFalse()
            ->and($video->title)->toBe('Private video')
            ->and($video->sourceHandle)->toBe($working->handle)
            ->and(PrivateBackoffVimeo::$calls)->toBe(1);

        // The failing field stays backed off and never gets the other account's snapshot.
        $video = privateBackoffRead($failingField);
        expect($video->hasErrors('url'))->toBeTrue()
            ->and($video->title)->toBeNull()
            ->and(PrivateBackoffVimeo::$calls)->toBe(1);
    } finally {
        privateBackoffCleanup([$failing, $working], [$failingField, $workingField]);
    }
});
