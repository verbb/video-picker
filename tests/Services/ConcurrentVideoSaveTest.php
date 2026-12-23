<?php

declare(strict_types=1);

use craft\db\Connection;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use yii\base\Event;
use yii\db\BaseActiveRecord;
use yii\db\Exception as DbException;
use yii\db\Expression;

const CONCURRENT_VIDEO_URL = 'https://example.test/concurrent-save';

function concurrentVideo(string $title): Video
{
    return new Video(['id' => 'concurrent-save', 'url' => CONCURRENT_VIDEO_URL, 'title' => $title]);
}

/** The saved row as the other request sees it, so nothing uncommitted counts. */
function concurrentVideoRow(Connection $other): array
{
    return (new Query())->from(VideoRecord::tableName())->where(['videoUrl' => CONCURRENT_VIDEO_URL])->one($other) ?: [];
}

beforeEach(function() {
    VideoRecord::deleteAll(['videoUrl' => CONCURRENT_VIDEO_URL]);

    // A second connection stands in for the other request.
    $this->other = Craft::createObject(App::dbConfig());

    // Saves the same video from the other request, dated in the past so that a later save shows.
    $this->saveFromOther = function() {
        $past = '2026-01-01 00:00:00';
        Db::insert(VideoRecord::tableName(), [
            'videoId' => 'concurrent-save',
            'videoUrl' => CONCURRENT_VIDEO_URL,
            'data' => concurrentVideo('Theirs')->serializeData(),
            'dataVersion' => 1,
            'fetchedAt' => $past,
            'expiresAt' => $past,
            'dateCreated' => $past,
            'dateUpdated' => $past,
        ], $this->other);
        $this->theirs = concurrentVideoRow($this->other);
    };
});

afterEach(function() {
    Event::off(VideoRecord::class, BaseActiveRecord::EVENT_INIT);
    Event::off(VideoRecord::class, BaseActiveRecord::EVENT_BEFORE_UPDATE);
    Craft::$app->getDb()->getTransaction()?->rollBack();
    $this->other->close();
    VideoRecord::deleteAll(['videoUrl' => CONCURRENT_VIDEO_URL]);
});

it('saves a video another request saves first', function(bool $inTransaction, string $when, bool $replaceExisting) {
    $db = Craft::$app->getDb();
    $transaction = $inTransaction ? $db->beginTransaction() : null;

    // MySQL fixes what a transaction can see at its first read.
    expect(VideoRecord::findOne(['videoUrl' => CONCURRENT_VIDEO_URL]))->toBeNull();

    if ($when === 'during the lookup') {
        ($this->saveFromOther)();
    } else {
        // The new record is created once no row is found, right before it's saved.
        Event::on(VideoRecord::class, BaseActiveRecord::EVENT_INIT, function() {
            Event::off(VideoRecord::class, BaseActiveRecord::EVENT_INIT);
            ($this->saveFromOther)();
        });
    }

    (new Videos())->saveVideo(concurrentVideo('Ours'), $replaceExisting);

    // The rest of the element save still has a working transaction.
    expect((new Query())->select(new Expression('1'))->scalar())->toEqual(1);
    $transaction?->commit();
    $row = concurrentVideoRow($this->other);

    expect(json_decode($row['data'], true)['title'])->toBe($replaceExisting ? 'Ours' : 'Theirs')
        ->and($row['expiresAt'] > $this->theirs['expiresAt'])->toBe($replaceExisting)
        ->and($row['dateUpdated'] > $this->theirs['dateUpdated'])->toBe($replaceExisting)
        ->and([$row['id'], $row['uid'], $row['dateCreated']])->toBe([$this->theirs['id'], $this->theirs['uid'], $this->theirs['dateCreated']]);
})->with([
    'in a transaction' => [true],
    'outside a transaction' => [false],
])->with([
    'during the lookup',
    'right before the insert',
])->with([
    'replacing the saved copy' => [true],
    'keeping the saved copy' => [false],
]);

it('gives a new video its dates and UID', function() {
    (new Videos())->saveVideo(concurrentVideo('Ours'));
    $record = VideoRecord::findOne(['videoUrl' => CONCURRENT_VIDEO_URL]);

    expect($record->uid)->toMatch('/^[0-9a-f-]{36}$/')
        ->and(strtotime($record->dateCreated . ' UTC'))->toBeGreaterThan(time() - 60)
        ->and($record->dateUpdated)->toBe($record->dateCreated)
        ->and($record->status)->toBe(Videos::CACHE_OK);

    (new Videos())->saveVideo(concurrentVideo('Ours again'));
    $again = VideoRecord::findOne(['videoUrl' => CONCURRENT_VIDEO_URL]);

    expect($again->getAttributes(['id', 'uid', 'dateCreated']))->toBe($record->getAttributes(['id', 'uid', 'dateCreated']))
        ->and(json_decode($again->data, true)['title'])->toBe('Ours again');
});

it('leaves a failed save to the transaction it’s in', function(bool $inTransaction, int $attempts) {
    // A deadlock ends the whole transaction, so saving again would keep this row and lose the ones before it.
    $transaction = $inTransaction ? Craft::$app->getDb()->beginTransaction() : null;
    $tried = 0;
    Event::on(VideoRecord::class, BaseActiveRecord::EVENT_INIT, function() use (&$tried) {
        $tried++;
    });

    // Longer than the column allows, which fails on every database.
    $video = concurrentVideo('Ours');
    $video->url = CONCURRENT_VIDEO_URL . str_repeat('x', 300);

    try {
        expect(fn() => (new Videos())->saveVideo($video))->toThrow(DbException::class);
    } finally {
        $transaction?->rollBack();
    }

    expect($tried)->toBe($attempts);
})->with([
    'in a transaction' => [true, 1],
    'outside a transaction' => [false, 2],
]);

it('leaves a failed update of a saved video to the transaction it’s in', function(bool $inTransaction, int $attempts) {
    ($this->saveFromOther)();
    $transaction = $inTransaction ? Craft::$app->getDb()->beginTransaction() : null;
    $tried = 0;
    Event::on(VideoRecord::class, BaseActiveRecord::EVENT_BEFORE_UPDATE, function() use (&$tried) {
        $tried++;
        throw new DbException('Not saved.');
    });

    try {
        expect(fn() => (new Videos())->saveVideo(concurrentVideo('Ours')))->toThrow(DbException::class);
    } finally {
        $transaction?->rollBack();
    }

    expect($tried)->toBe($attempts)
        ->and(concurrentVideoRow($this->other))->toBe($this->theirs);
})->with([
    'in a transaction' => [true, 1],
    'outside a transaction' => [false, 2],
]);
