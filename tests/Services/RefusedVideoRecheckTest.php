<?php

declare(strict_types=1);

use craft\base\Element;
use craft\models\FieldLayout;
use craft\services\Elements;
use craft\services\Fields;
use Tests\Support\CpRequestContext;
use Tests\Support\NonAdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\VideosController;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\YouTube;

class RefusedVideoYouTube extends YouTube
{
    public static array $requests = [];
    public static ?array $video = [];
    /** Handle of a source whose account can't see the video. */
    public static ?string $hiddenFrom = null;

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        self::$requests[] = $uri;

        if (self::$video === null) {
            throw new RuntimeException('503 Service Unavailable');
        }

        if ($this->handle === self::$hiddenFrom) {
            return ['items' => []];
        }

        return ['items' => [[
            'id' => 'aaaaaaaaaaa',
            'snippet' => ['title' => self::$video['title'] ?? 'Fixture', 'publishedAt' => '2026-07-12T10:00:00Z', 'thumbnails' => []],
            'status' => ['privacyStatus' => self::$video['privacy'] ?? 'public'],
            'contentDetails' => ['duration' => self::$video['duration'] ?? 'PT30S'],
        ]]];
    }
}

/** An element with one Video Picker field, which normalizes its value as Craft does. */
class RefusedVideoElement extends Element
{
    public ?VideoPickerField $field = null;
    public mixed $value = null;
    public int $changes = 0;

    public function getFieldValue(string $fieldHandle): mixed
    {
        return $this->value = $this->field->normalizeValue($this->value, $this);
    }

    public function setFieldValue(string $fieldHandle, mixed $value): void
    {
        $this->changes++;
        $this->value = $value;
    }

    public function getFieldLayout(): ?FieldLayout
    {
        return new class($this->field) extends FieldLayout {
            public function __construct(private readonly VideoPickerField $videoField)
            {
                parent::__construct();
            }

            public function getCustomFields(): array
            {
                return [$this->videoField];
            }
        };
    }
}

const REFUSED_VIDEO_URL = 'https://youtu.be/aaaaaaaaaaa';

/** Validate the field as a save does, in a request of its own, and return the error. */
function refusedVideoSave(VideoPickerField $field, int $validations = 1): ?string
{
    refusedVideoNewRequest();
    $element = new RefusedVideoElement(['field' => $field, 'value' => REFUSED_VIDEO_URL]);

    // An element is validated again for each site it's saved to.
    for ($i = 0; $i < $validations; $i++) {
        $element->clearErrors();
        $field->validateVideoSelection($element);
    }

    $error = $element->getFirstError($field->handle);
    expect($element->getFieldValue($field->handle)->getFirstError('url'))->toBe($error);

    return $error;
}

/**
 * Save elements that all have the video, as an entry and its nested entries do, and return the errors. Craft reads every
 * posted value before it validates any of them.
 */
function refusedVideoSaveTogether(array $fields): array
{
    refusedVideoNewRequest();
    $elements = array_map(fn($field) => new RefusedVideoElement(['field' => $field, 'value' => REFUSED_VIDEO_URL]), $fields);

    foreach ($elements as $element) {
        $element->getFieldValue($element->field->handle);
    }

    return array_map(function($element) {
        $element->field->validateVideoSelection($element);

        return $element->getFirstError($element->field->handle);
    }, $elements);
}

/** Look the URL up as the field does when someone pastes it, in a request of its own. */
function refusedVideoPaste(VideoPickerField $field): array
{
    refusedVideoNewRequest();
    CpRequestContext::activate('actions/video-picker/videos/get-video');
    $request = Craft::$app->getRequest();
    $request->getHeaders()->set('Accept', 'application/json');
    $request->setBodyParams(['fieldId' => $field->id, 'elementId' => 1, 'siteId' => 1, 'url' => REFUSED_VIDEO_URL]);

    return (new VideosController('videos', VideoPicker::$plugin))->actionGetVideo()->data;
}

/** Read the video as a page does, in a request of its own. */
function refusedVideoRead(VideoPickerField $field): Video
{
    refusedVideoNewRequest();

    return $field->normalizeValue(REFUSED_VIDEO_URL);
}

function refusedVideoNewRequest(): void
{
    VideoPicker::$plugin->set('videos', new Videos());
    RefusedVideoYouTube::$requests = [];
}

/** Move the saved copy into the past, without letting it expire. */
function refusedVideoAge(int $seconds = 60): void
{
    $record = VideoRecord::findOne(['videoUrl' => REFUSED_VIDEO_URL]);
    $record->fetchedAt = (new DateTime('now', new DateTimeZone('UTC')))->modify("-$seconds seconds")->format('Y-m-d H:i:s');
    $record->save(false);
}

/** Let the saved copy expire. */
function refusedVideoExpire(): void
{
    $record = VideoRecord::findOne(['videoUrl' => REFUSED_VIDEO_URL]);
    $record->expiresAt = '2026-01-01 00:00:00';
    $record->save(false);
}

function refusedVideoRow(): array
{
    return VideoRecord::findOne(['videoUrl' => REFUSED_VIDEO_URL])->getAttributes(['data', 'fetchedAt', 'expiresAt', 'status', 'lastError']);
}

beforeEach(function() {
    NonAdminUser::loginWithPermissions(['accessCp', 'videoPicker-explore']);
    $this->videos = VideoPicker::$plugin->get('videos');
    $this->fields = Craft::$app->getFields();
    $this->elements = Craft::$app->getElements();
    $sources = VideoPicker::$plugin->getSources();
    $handle = 'refused' . bin2hex(random_bytes(4));
    $this->source = new RefusedVideoYouTube(['name' => $handle, 'handle' => $handle, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture']);
    expect($sources->saveSource($this->source))->toBeTrue();
    VideoRecord::deleteAll(['videoUrl' => REFUSED_VIDEO_URL]);

    $this->field = function(array $rules): VideoPickerField {
        $field = new VideoPickerField($rules + ['id' => 990000 + random_int(1, 9999), 'uid' => craft\helpers\StringHelper::UUID(), 'name' => 'Refused', 'handle' => 'refusedVideo']);
        $element = new RefusedVideoElement(['field' => $field]);

        // The paste request loads its field and element by ID.
        Craft::$app->set('fields', new class($field) extends Fields {
            public function __construct(private readonly VideoPickerField $videoField)
            {
                parent::__construct();
            }

            public function getFieldById(int $fieldId): ?craft\base\FieldInterface
            {
                return $this->videoField;
            }
        });
        Craft::$app->set('elements', new class($element) extends Elements {
            public function __construct(private readonly Element $element)
            {
                parent::__construct();
            }

            public function getElementById(int $elementId, ?string $elementType = null, array|int|string|null $siteId = null, array $criteria = []): ?craft\base\ElementInterface
            {
                return $this->element;
            }

            public function canView(craft\base\ElementInterface $element, ?craft\elements\User $user = null): bool
            {
                return true;
            }
        });

        return $field;
    };
});

afterEach(function() {
    VideoPicker::$plugin->set('videos', $this->videos);
    Craft::$app->set('fields', $this->fields);
    Craft::$app->set('elements', $this->elements);
    VideoPicker::$plugin->getSources()->deleteSource($this->source);
    VideoRecord::deleteAll(['videoUrl' => REFUSED_VIDEO_URL]);
    RefusedVideoYouTube::$video = [];
    RefusedVideoYouTube::$requests = [];
    RefusedVideoYouTube::$hiddenFrom = null;
});

dataset('refusals', [
    'private' => [['publicOnly' => true], ['privacy' => 'private'], [], 'Private videos are not allowed for this field.'],
    'too long' => [['maxDuration' => 60], ['duration' => 'PT2M'], ['duration' => 'PT45S'], 'This video is longer than the maximum duration for this field.'],
    'too short' => [['minDuration' => 60], ['duration' => 'PT45S'], ['duration' => 'PT2M'], 'This video is shorter than the minimum duration for this field.'],
]);

it('accepts a refused video once it’s fixed at the provider', function(array $rules, array $refused, array $fixed, string $error) {
    $field = ($this->field)($rules);
    RefusedVideoYouTube::$video = $refused;

    // The first lookup asks the provider once, not again to check the refusal.
    expect(refusedVideoPaste($field))->toBe(['error' => $error])
        ->and(RefusedVideoYouTube::$requests)->toHaveCount(1);

    RefusedVideoYouTube::$video = $fixed + ['title' => 'Fixed'];

    // Someone saving straight after choosing it in Browse videos.
    refusedVideoAge();
    expect(refusedVideoSave($field))->toBeNull()
        ->and(RefusedVideoYouTube::$requests)->toHaveCount(1)
        ->and(refusedVideoRead($field)->title)->toBe('Fixed');

    // Someone pasting the URL again.
    VideoPicker::$plugin->getVideos()->clearVideoCache(REFUSED_VIDEO_URL);
    RefusedVideoYouTube::$video = $refused;
    refusedVideoPaste($field);
    refusedVideoAge();
    RefusedVideoYouTube::$video = $fixed + ['title' => 'Fixed'];
    expect(refusedVideoPaste($field)['title'] ?? null)->toBe('Fixed')
        ->and(RefusedVideoYouTube::$requests)->toHaveCount(1);
})->with('refusals');

it('accepts a fixed video in every field of an entry on the first save', function(array $rules) {
    $hero = ($this->field)(['publicOnly' => true, 'handle' => 'hero']);
    $teaser = ($this->field)($rules + ['handle' => 'teaser']);
    RefusedVideoYouTube::$video = ['privacy' => 'private', 'duration' => 'PT2M'];
    refusedVideoPaste($teaser);
    refusedVideoAge();
    RefusedVideoYouTube::$video = [];

    // The second field is also in two Matrix blocks.
    expect(refusedVideoSaveTogether([$hero, $teaser, $teaser, $teaser]))->toBe([null, null, null, null])
        ->and(RefusedVideoYouTube::$requests)->toHaveCount(1);
})->with([
    'same rule' => [['publicOnly' => true]],
    'another rule' => [['maxDuration' => 60]],
]);

it('doesn’t give a field another account’s private copy that was saved for the field before it', function() {
    $hero = ($this->field)(['maxDuration' => 60, 'handle' => 'hero']);
    $teaser = ($this->field)(['maxDuration' => 60, 'handle' => 'teaser']);
    $handle = $this->source->handle . 'Shared';
    $shared = new RefusedVideoYouTube(['name' => $handle, 'handle' => $handle, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture']);
    $sources = VideoPicker::$plugin->getSources();
    $this->source->fields = [$hero->uid];
    expect($sources->saveSource($shared))->toBeTrue()
        ->and($sources->saveSource($this->source))->toBeTrue();

    try {
        RefusedVideoYouTube::$video = ['duration' => 'PT2M'];
        refusedVideoPaste($teaser);
        refusedVideoAge();
        RefusedVideoYouTube::$video = ['privacy' => 'private', 'title' => 'Other account'];
        RefusedVideoYouTube::$hiddenFrom = $handle;

        expect(refusedVideoSaveTogether([$hero, $teaser]))->toBe([null, 'This video is longer than the maximum duration for this field.'])
            ->and(refusedVideoRead($hero)->title)->toBe('Other account')
            ->and(refusedVideoRead($teaser)->title)->toBeNull();
    } finally {
        $sources->deleteSource($shared);
    }
});

it('keeps refusing a video that still breaks the field’s rules', function(array $rules, array $refused, array $fixed, string $error) {
    $field = ($this->field)($rules);
    RefusedVideoYouTube::$video = $refused;
    refusedVideoPaste($field);
    refusedVideoAge();

    expect(refusedVideoSave($field, 3))->toBe($error)
        ->and(RefusedVideoYouTube::$requests)->toHaveCount(1);
    refusedVideoAge();
    expect(refusedVideoPaste($field))->toBe(['error' => $error]);
})->with('refusals');

it('refuses a video with the reason that applies now', function() {
    $field = ($this->field)(['publicOnly' => true, 'maxDuration' => 60]);
    RefusedVideoYouTube::$video = ['privacy' => 'private'];
    refusedVideoPaste($field);
    refusedVideoAge();
    RefusedVideoYouTube::$video = ['duration' => 'PT2M'];

    expect(refusedVideoSave($field))->toBe('This video is longer than the maximum duration for this field.');
});

it('keeps the refusal and the saved copy when the provider can’t be reached', function() {
    $field = ($this->field)(['maxDuration' => 60]);
    RefusedVideoYouTube::$video = ['duration' => 'PT2M'];
    refusedVideoPaste($field);
    refusedVideoAge();
    $row = refusedVideoRow();
    RefusedVideoYouTube::$video = null;
    $error = 'This video is longer than the maximum duration for this field.';

    // Another field can be using the same copy, so its expiry mustn't change.
    expect(refusedVideoSave($field, 3))->toBe($error)
        ->and(RefusedVideoYouTube::$requests)->toHaveCount(1)
        ->and(refusedVideoPaste($field))->toBe(['error' => $error])
        ->and(refusedVideoRow())->toBe($row);
});

it('asks a provider that’s down once when the saved copy has expired', function() {
    $field = ($this->field)(['maxDuration' => 60]);
    RefusedVideoYouTube::$video = ['duration' => 'PT2M'];
    refusedVideoPaste($field);
    RefusedVideoYouTube::$video = null;
    $error = 'This video is longer than the maximum duration for this field.';

    // Reading the value has already asked.
    refusedVideoAge();
    refusedVideoExpire();
    expect(refusedVideoSave($field, 3))->toBe($error)
        ->and(RefusedVideoYouTube::$requests)->toHaveCount(1);
    refusedVideoExpire();
    expect(refusedVideoPaste($field))->toBe(['error' => $error])
        ->and(RefusedVideoYouTube::$requests)->toHaveCount(1);
});

it('still asks a field’s own source after another field’s source failed', function() {
    $teaser = ($this->field)(['maxDuration' => 60, 'handle' => 'teaser']);
    $hero = ($this->field)(['maxDuration' => 60, 'handle' => 'hero']);
    $handle = $this->source->handle . 'Teaser';
    $other = new RefusedVideoYouTube(['name' => $handle, 'handle' => $handle, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$teaser->uid]]);
    $sources = VideoPicker::$plugin->getSources();
    $this->source->fields = [$hero->uid];
    expect($sources->saveSource($other))->toBeTrue()
        ->and($sources->saveSource($this->source))->toBeTrue();

    try {
        RefusedVideoYouTube::$video = ['duration' => 'PT2M'];
        refusedVideoPaste($hero);
        refusedVideoAge();
        refusedVideoExpire();
        RefusedVideoYouTube::$video = [];
        RefusedVideoYouTube::$hiddenFrom = $handle;

        // The first field reads the expired copy first, so its source's failure is the one that's remembered.
        expect(refusedVideoSaveTogether([$teaser, $hero])[1])->toBeNull();
    } finally {
        $sources->deleteSource($other);
    }
});

it('accepts a video another field’s source has just found after this field’s source failed', function(bool $expired) {
    $hero = ($this->field)(['maxDuration' => 60, 'handle' => 'hero']);
    $teaser = ($this->field)(['maxDuration' => 60, 'handle' => 'teaser']);
    $footer = ($this->field)(['maxDuration' => 60, 'handle' => 'footer']);
    $handle = $this->source->handle . 'Other';
    $other = new RefusedVideoYouTube(['name' => $handle, 'handle' => $handle, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$hero->uid, $footer->uid]]);
    $sources = VideoPicker::$plugin->getSources();
    $this->source->fields = [$teaser->uid];
    expect($sources->saveSource($other))->toBeTrue()
        ->and($sources->saveSource($this->source))->toBeTrue();

    try {
        RefusedVideoYouTube::$video = ['duration' => 'PT2M'];
        refusedVideoPaste($teaser);
        refusedVideoAge();

        if ($expired) {
            refusedVideoExpire();
        }

        RefusedVideoYouTube::$video = [];
        RefusedVideoYouTube::$hiddenFrom = $handle;

        // The first and last fields share the source that fails, and the one between them saves the fixed video.
        expect(refusedVideoSaveTogether([$hero, $teaser, $footer]))->toBe(['This video is longer than the maximum duration for this field.', null, null])
            ->and(RefusedVideoYouTube::$requests)->toHaveCount(2);
    } finally {
        $sources->deleteSource($other);
    }
})->with([
    'current copy' => [false],
    'expired copy' => [true],
]);

it('asks a provider that’s down once for two fields with the same sources', function() {
    $hero = ($this->field)(['maxDuration' => 60, 'handle' => 'hero']);
    $teaser = ($this->field)(['maxDuration' => 60, 'handle' => 'teaser']);
    RefusedVideoYouTube::$video = ['duration' => 'PT2M'];
    refusedVideoPaste($hero);
    refusedVideoAge();
    RefusedVideoYouTube::$video = null;
    $error = 'This video is longer than the maximum duration for this field.';

    expect(refusedVideoSaveTogether([$hero, $teaser]))->toBe([$error, $error])
        ->and(RefusedVideoYouTube::$requests)->toHaveCount(1);
});

it('doesn’t ask again for a video this request fetched more than a few seconds ago', function() {
    $field = ($this->field)(['maxDuration' => 60]);
    RefusedVideoYouTube::$video = ['duration' => 'PT2M'];
    refusedVideoNewRequest();
    $element = new RefusedVideoElement(['field' => $field, 'value' => REFUSED_VIDEO_URL]);
    $element->getFieldValue($field->handle);

    // As it is when other videos in the entry were slow to load.
    refusedVideoAge();
    $field->validateVideoSelection($element);

    expect($element->getFirstError($field->handle))->toBe('This video is longer than the maximum duration for this field.')
        ->and(RefusedVideoYouTube::$requests)->toHaveCount(1);
});

it('never asks the provider when reading a video, or about one the field accepts', function() {
    $field = ($this->field)(['publicOnly' => true]);
    RefusedVideoYouTube::$video = ['privacy' => 'private'];
    refusedVideoPaste($field);
    refusedVideoAge();

    // A page only reads the value.
    expect(refusedVideoRead($field)->getFirstError('url'))->toBe('Private videos are not allowed for this field.')
        ->and(RefusedVideoYouTube::$requests)->toBe([]);

    $accepting = ($this->field)([]);
    expect(refusedVideoRead($accepting)->hasErrors())->toBeFalse()
        ->and(RefusedVideoYouTube::$requests)->toBe([])
        ->and(refusedVideoSave($accepting))->toBeNull()
        ->and(RefusedVideoYouTube::$requests)->toBe([])
        ->and(refusedVideoPaste($accepting)['title'])->toBe('Fixture')
        ->and(RefusedVideoYouTube::$requests)->toBe([]);
});

it('only asks sources the field can use', function() {
    $field = ($this->field)(['maxDuration' => 60]);
    RefusedVideoYouTube::$video = ['duration' => 'PT2M'];
    refusedVideoPaste($field);
    refusedVideoAge();
    $video = refusedVideoRead($field);
    $this->source->fields = [];
    expect(VideoPicker::$plugin->getSources()->saveSource($this->source))->toBeTrue();
    refusedVideoNewRequest();
    RefusedVideoYouTube::$video = [];

    expect($field->recheckRefusedVideo($video))->toBe($video)
        ->and(RefusedVideoYouTube::$requests)->toBe([]);
});
