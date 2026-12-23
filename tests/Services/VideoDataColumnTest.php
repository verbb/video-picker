<?php

declare(strict_types=1);

use craft\db\Query;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;

/** A video with a description of 5,000 characters, YouTube's maximum, repeated in the response as YouTube does. */
function videoPickerLongDescriptionVideo(string $id, string $text): Video
{
    $description = mb_substr(str_repeat($text, 5000), 0, 5000);

    return new Video([
        'id' => $id,
        'url' => 'https://example.test/data-column/' . $id,
        'sourceHandle' => 'dataColumn',
        'title' => $id,
        'description' => $description,
        'raw' => ['snippet' => ['description' => $description, 'localized' => ['description' => $description]]],
    ]);
}

/** What versions before 2.1.0 saved. Characters stayed as they were, apart from emoji. */
function videoPickerOldSnapshot(Video $video): string
{
    return StringHelper::emojiToShortcodes(Json::encode($video));
}

/** Save these snapshots by URL in the smaller column that MySQL installs had, then run the check and put the column back. */
function videoPickerWithSmallerColumn(array $snapshots, callable $check): void
{
    $db = Craft::$app->getDb();
    $table = VideoRecord::tableName();
    $type = fn() => $db->getTableSchema($table, true)->getColumn('data')->dbType;
    $installed = $type();

    try {
        if ($db->getIsMysql()) {
            $db->createCommand()->alterColumn($table, 'data', 'text')->execute();
        }

        foreach ($snapshots as $url => $data) {
            $db->createCommand()->insert($table, ['videoId' => $url, 'videoUrl' => $url, 'data' => $data])->execute();
        }

        $check();
    } finally {
        VideoRecord::deleteAll(['videoUrl' => array_keys($snapshots)]);

        // Leave the column as this database had it, even when a migration failed.
        if ($type() !== $installed) {
            $db->createCommand()->alterColumn($table, 'data', $installed)->execute();
            $db->getTableSchema($table, true);
        }
    }
}

/** Run the migrations with these dates in Craft's order, twice, as an update that failed later on is run again. */
function videoPickerRunMigrations(string ...$dates): void
{
    $migrator = VideoPicker::$plugin->getMigrator();
    $names = array_map(fn($file) => basename($file, '.php'), glob($migrator->migrationPath . '/m*.php'));
    $names = array_filter($names, fn($name) => in_array(strtok($name, '_'), $dates, true));
    sort($names);

    foreach ([...$names, ...$names] as $name) {
        ob_start();

        try {
            $migrated = $migrator->createMigration($name)->safeUp();
        } finally {
            ob_end_clean();
        }

        expect($migrated)->toBeTrue();
    }
}

/** What's saved for a URL, or null without a row. */
function videoPickerSavedSnapshot(string $url): ?string
{
    return (new Query())->select('data')->from(VideoRecord::tableName())->where(['videoUrl' => $url])->scalar() ?: null;
}

it('saves, renames and loads a video with a long description in any script', function(string $text) {
    $video = videoPickerLongDescriptionVideo('Long', $text);
    $expected = $video->toArray();

    try {
        (new Videos())->saveVideo($video);
        expect((new Videos())->getVideoByUrl($video->url)?->toArray())->toBe($expected);

        (new Videos())->renameSourceHandle('dataColumn', 'dataColumnRenamedToSomethingLonger');
        $expected['sourceHandle'] = 'dataColumnRenamedToSomethingLonger';
        expect((new Videos())->getVideoByUrl($video->url)?->toArray())->toBe($expected);
    } finally {
        VideoRecord::deleteAll(['videoUrl' => $video->url]);
    }
})->with([
    'Latin' => ['A film about the sea. '],
    'Cyrillic' => ['Фильм о море и людях. '],
    'Japanese' => ['海と人々についての映画。'],
    'emoji' => ['🌊📚'],
]);

it('gives a 2.3.0 install room for long descriptions and clears the snapshots that were cut', function() {
    $columns = fn() => Craft::$app->getDb()->getTableSchema(VideoRecord::tableName(), true)->columns;
    $collation = $columns()['videoUrl']->collation;
    $whole = videoPickerLongDescriptionVideo('Whole', 'A film about the sea. ');
    $cut = videoPickerLongDescriptionVideo('Cut', '海と人々についての映画。');

    videoPickerWithSmallerColumn([
        $whole->url => $whole->serializeData(),
        $cut->url => substr($cut->serializeData(), 0, 65535),
    ], function() use ($columns, $collation, $whole, $cut) {
        videoPickerRunMigrations('m260915');

        // Renaming a source reads the snapshots that name it.
        (new Videos())->renameSourceHandle('dataColumn', 'renamed');
        $whole->sourceHandle = 'renamed';

        expect(videoPickerSavedSnapshot($whole->url))->toBe($whole->serializeData())
            ->and(videoPickerSavedSnapshot($cut->url))->toBeNull()
            ->and($columns()['data']->dbType)->toBe('mediumtext')
            ->and($columns()['data']->allowNull)->toBeTrue()
            ->and($columns()['videoUrl']->collation)->toBe($collation);
    });
})->skip(fn() => !Craft::$app->getDb()->getIsMysql(), 'PostgreSQL text columns have no size limit.');

it('updates a long private video saved before 2.1.0', function(string $text) {
    $video = videoPickerLongDescriptionVideo('Private', $text);
    $video->private = true;
    $snapshot = videoPickerOldSnapshot($video);

    // It fits until its characters are escaped.
    expect(strlen($snapshot))->toBeLessThan(65535)
        ->and(strlen($video->serializeData()))->toBeGreaterThan(65535);

    videoPickerWithSmallerColumn([$video->url => $snapshot], function() use ($video, $snapshot) {
        videoPickerRunMigrations('m260915', 'm260916', 'm261213');

        // m261213 clears the source of private videos, and nothing else changes.
        expect(Json::decode(videoPickerSavedSnapshot($video->url)))
            ->toBe(array_replace(Json::decode($snapshot), ['sourceHandle' => null]));
    });
})->with([
    'Cyrillic' => ['Фильм о море и людях. '],
    'Japanese' => ['海と人々についての映画。'],
]);

it('updates an install with a snapshot that was cut before 2.1.0', function() {
    $whole = videoPickerLongDescriptionVideo('Whole', 'A film about the sea. ');
    $cut = videoPickerLongDescriptionVideo('Cut', '海と人々についての映画。');
    $cut->raw['chapters'] = [$cut->description, $cut->description];

    videoPickerWithSmallerColumn([
        $whole->url => videoPickerOldSnapshot($whole),
        $cut->url => mb_strcut(videoPickerOldSnapshot($cut), 0, 65535),
    ], function() use ($whole, $cut) {
        videoPickerRunMigrations('m260915', 'm260916', 'm261213');

        expect(videoPickerSavedSnapshot($whole->url))->toBe(videoPickerOldSnapshot($whole))
            ->and(videoPickerSavedSnapshot($cut->url))->toBeNull();
    });
})->skip(fn() => !Craft::$app->getDb()->getIsMysql(), 'PostgreSQL text columns have no size limit.');
