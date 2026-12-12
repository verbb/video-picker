<?php

declare(strict_types=1);

use craft\db\Query;
use verbb\videopicker\migrations\m261212_000000_video_url_collation;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;

it('makes the URL column of an existing install case-sensitive', function() {
    $db = Craft::$app->getDb();

    if (!$db->getIsMysql()) {
        $this->markTestSkipped('PostgreSQL already compares URLs exactly.');
    }

    $table = '{{%video_picker_videos}}';
    $collation = fn() => $db->getTableSchema($table, true)->getColumn('videoUrl')->collation;
    $uniqueIndexes = fn() => $db->getSchema()->findUniqueIndexes($db->getTableSchema($table, true));
    $installed = $collation();
    $charset = explode('_', $installed, 2)[0];
    $base = 'https://example.test/collation/';
    $urls = [$base . 'FilmA', $base . 'Filma'];

    expect($installed)->toBe($charset . '_bin');

    try {
        // Start from the previous schema, which used the table's case-insensitive collation.
        $db->createCommand()->alterColumn($table, 'videoUrl', "varchar(255) COLLATE {$charset}_unicode_ci NOT NULL")->execute();
        $indexes = $uniqueIndexes();
        (new Videos())->saveVideo(new Video(['id' => 'FilmA', 'url' => $urls[0], 'title' => 'FilmA']));

        ob_start();
        $migrated = (new m261212_000000_video_url_collation())->safeUp();
        ob_end_clean();
        $column = $db->getTableSchema($table, true)->getColumn('videoUrl');

        expect($migrated)->toBeTrue()
            ->and($column->collation)->toBe($charset . '_bin')
            ->and($column->allowNull)->toBeFalse()
            ->and($column->size)->toBe(255)
            ->and($uniqueIndexes())->toBe($indexes);

        (new Videos())->saveVideo(new Video(['id' => 'Filma', 'url' => $urls[1], 'title' => 'Filma']));

        expect((new Query())->select('videoUrl')->from($table)->where(['videoUrl' => $urls])->orderBy('id')->column())->toBe($urls);
    } finally {
        VideoRecord::deleteAll(['videoUrl' => $urls]);
        $db->createCommand()->alterColumn($table, 'videoUrl', "varchar(255) COLLATE {$installed} NOT NULL")->execute();
        $db->getTableSchema($table, true);
    }
});
