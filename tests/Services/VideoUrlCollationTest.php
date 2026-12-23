<?php

declare(strict_types=1);

use craft\db\Query;
use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\migrations\m261212_000000_video_url_collation;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Wistia;

class CollationWistia extends Wistia
{
    public static bool $connected = true;

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return self::$connected; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        $id = basename($uri, '.json');

        return str_starts_with($uri, 'medias/') ? ['hashed_id' => $id, 'name' => $id, 'type' => 'Video'] : [];
    }
}

// Stands in for the page lookup of a URL no source handles.
class CollationVideos extends Videos
{
    public function getEmbedData(string $url): array
    {
        return ['title' => basename($url), 'url' => $url, 'code' => '<iframe src="https://player.example.com/embed/1"></iframe>', 'hasProviderCode' => true];
    }
}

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

it('keeps videos apart when the URL column is case-insensitive again', function() {
    $db = Craft::$app->getDb();

    if (!$db->getIsMysql()) {
        $this->markTestSkipped('PostgreSQL already compares URLs exactly.');
    }

    AdminUser::login();
    $table = '{{%video_picker_videos}}';
    $installed = $db->getTableSchema($table, true)->getColumn('videoUrl')->collation;
    $charset = explode('_', $installed, 2)[0];
    $suffix = bin2hex(random_bytes(4));
    $sources = VideoPicker::$plugin->getSources();
    $field = new VideoPickerField(['name' => 'Collation ' . $suffix, 'handle' => 'collation' . $suffix]);
    $source = new CollationWistia(['name' => 'Collation ' . $suffix, 'handle' => 'collation' . $suffix, 'enabled' => true, 'accessToken' => 'fixture']);
    $sourceUrls = ['https://home.wistia.com/medias/letterCaseA', 'https://home.wistia.com/medias/letterCasea'];
    $genericUrls = ['https://videos.example.com/collation/FilmA', 'https://videos.example.com/collation/Filma'];
    $lookup = fn(string $url) => (new CollationVideos())->getVideoByUrl($url, false, $field);

    try {
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue()
            ->and($sources->saveSource($source))->toBeTrue();

        // Leaves the column as `php craft db/convert-charset` does.
        $db->createCommand()->alterColumn($table, 'videoUrl', "varchar(255) COLLATE {$charset}_general_ci NOT NULL")->execute();

        foreach ([$sourceUrls, $genericUrls] as $urls) {
            // The second pass finds the other video's row each time.
            foreach ([...$urls, ...$urls] as $url) {
                $video = $lookup($url);

                expect($video->getErrors())->toBe([])
                    ->and($video->url)->toBe($url)
                    ->and($video->title)->toBe(basename($url));
            }
        }

        // A source that needs connecting again only serves the video that was saved.
        CollationWistia::$connected = false;

        expect($lookup($sourceUrls[1])?->title)->toBe('letterCasea')
            ->and($lookup($sourceUrls[0]))->toBeNull();
    } finally {
        CollationWistia::$connected = true;

        if ($source->id) {
            $sources->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['videoUrl' => [...$sourceUrls, ...$genericUrls]]);
        $db->createCommand()->alterColumn($table, 'videoUrl', "varchar(255) COLLATE {$installed} NOT NULL")->execute();
        $db->getTableSchema($table, true);
    }
});
