<?php

declare(strict_types=1);

use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\sources\YouTube;

const SNAPSHOT_BATCH_URL = 'https://youtu.be/snapbatch';

/**
 * Insert snapshots straight into the table, as many sites accumulate them. Each row is `[sourceHandle, private]`,
 * and `$padding` grows every payload to about the size of a real YouTube snapshot.
 */
function seedSnapshotBatchRows(array $rows, int $padding = 0): void
{
    $now = Db::prepareDateForDb(new DateTime());
    $description = str_repeat('x', $padding);
    $insert = [];

    foreach ($rows as $i => [$handle, $private]) {
        $id = sprintf('snapbatch%05d', $i);
        $data = (new Video([
            'id' => $id,
            'url' => SNAPSHOT_BATCH_URL . $id,
            'sourceHandle' => $handle,
            // A title that mentions the handle matches the `LIKE` pre-filter without belonging to the source.
            'title' => 'Snapshot ' . $id . ' (see snapBatch)',
            'description' => $description,
            'private' => $private,
        ]))->serializeData();
        $insert[] = [$id, SNAPSHOT_BATCH_URL . $id, $data, 1, $now, $now, 'ok', $now, $now, StringHelper::UUID()];

        if (count($insert) === 500) {
            Db::batchInsert('{{%video_picker_videos}}', ['videoId', 'videoUrl', 'data', 'dataVersion', 'fetchedAt', 'expiresAt', 'status', 'dateCreated', 'dateUpdated', 'uid'], $insert);
            $insert = [];
        }
    }

    if ($insert) {
        Db::batchInsert('{{%video_picker_videos}}', ['videoId', 'videoUrl', 'data', 'dataVersion', 'fetchedAt', 'expiresAt', 'status', 'dateCreated', 'dateUpdated', 'uid'], $insert);
    }
}

/** The `sourceHandle` of every seeded snapshot, keyed by seed index. */
function snapshotBatchHandles(): array
{
    $handles = [];

    foreach (VideoRecord::find()->select(['videoId', 'data'])->where(['like', 'videoUrl', SNAPSHOT_BATCH_URL . '%', false])->asArray()->all() as $row) {
        $handles[(int)substr($row['videoId'], 9)] = Json::decode($row['data'])['sourceHandle'] ?? null;
    }

    ksort($handles);

    return $handles;
}

function deleteSnapshotBatchFixtures(): void
{
    VideoRecord::deleteAll(['like', 'videoUrl', SNAPSHOT_BATCH_URL . '%', false]);

    foreach (['snapBatch', 'snapBatchRenamed'] as $handle) {
        if ($source = VideoPicker::$plugin->getSources()->getSourceByHandle($handle)) {
            VideoPicker::$plugin->getSources()->deleteSource($source);
        }
    }
}

it('updates every snapshot of a source across several batches, and no others', function() {
    AdminUser::login();
    deleteSnapshotBatchFixtures();
    $sources = VideoPicker::$plugin->getSources();

    // 250 snapshots of the source (every tenth private) span three batches, mixed with snapshots of a source whose
    // handle contains this one and snapshots with no source.
    $rows = [];

    for ($i = 0; $i < 250; $i++) {
        $rows[] = ['snapBatch', $i % 10 === 0];

        if ($i % 50 === 0) {
            $rows[] = ['snapBatchOther', $i % 100 === 0];
            $rows[] = [null, true];
        }
    }

    $source = new YouTube(['name' => 'Snapshot batch', 'handle' => 'snapBatch', 'enabled' => false]);
    expect($sources->saveSource($source))->toBeTrue();

    try {
        seedSnapshotBatchRows($rows);

        // One save that changes Available Fields and renames the source, as the source edit page can.
        $source = $sources->getSourceByHandle('snapBatch');
        $source->fields = [];
        $source->handle = 'snapBatchRenamed';
        expect($sources->saveSource($source))->toBeTrue();

        $expected = array_map(fn(array $row) => match (true) {
            $row[0] !== 'snapBatch' => $row[0],
            $row[1] => null,
            default => 'snapBatchRenamed',
        }, $rows);
        expect(snapshotBatchHandles())->toBe($expected);

        // Deleting the source leaves all of its snapshots without one.
        $sources->deleteSource($sources->getSourceByHandle('snapBatchRenamed'));
        $expected = array_map(fn(?string $handle) => $handle === 'snapBatchRenamed' ? null : $handle, $expected);
        expect(snapshotBatchHandles())->toBe($expected);
    } finally {
        deleteSnapshotBatchFixtures();
    }
});

it('keeps memory bounded when changing Available Fields on a source with a large library', function() {
    AdminUser::login();
    deleteSnapshotBatchFixtures();
    $sources = VideoPicker::$plugin->getSources();
    $db = Craft::$app->getDb();
    $logging = [$db->enableLogging, $db->enableProfiling];

    $source = new YouTube(['name' => 'Snapshot batch', 'handle' => 'snapBatch', 'enabled' => false]);
    expect($sources->saveSource($source))->toBeTrue();

    try {
        // About 15 MB of snapshot JSON. Production doesn't keep every query in the log, so neither does this test.
        seedSnapshotBatchRows(array_map(fn(int $i) => ['snapBatch', $i % 100 === 0], range(0, 1999)), 7000);
        [$db->enableLogging, $db->enableProfiling] = [false, false];

        $source = $sources->getSourceByHandle('snapBatch');
        $source->fields = [];
        gc_collect_cycles();
        $start = memory_get_usage();
        memory_reset_peak_usage();
        expect($sources->saveSource($source))->toBeTrue();
        $peak = memory_get_peak_usage() - $start;
        [$db->enableLogging, $db->enableProfiling] = $logging;

        expect(array_count_values(array_map(fn(?string $handle) => $handle ?? 'none', snapshotBatchHandles())))
            ->toBe(['none' => 20, 'snapBatch' => 1980])
            ->and($peak)->toBeLessThan(5 * 1024 * 1024);
    } finally {
        [$db->enableLogging, $db->enableProfiling] = $logging;
        deleteSnapshotBatchFixtures();
    }
});
