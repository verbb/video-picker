<?php

declare(strict_types=1);

use craft\db\Query;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\migrations\m261209_000000_source_cache_mediumtext;
use verbb\videopicker\services\Sources;
use verbb\videopicker\sources\YouTube;

class SourceCacheColumnYouTube extends YouTube
{
    public static int $playlists = 600;
    public static int $requests = 0;

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        self::$requests++;

        if (!str_contains($uri, 'playlists')) {
            return ['items' => []];
        }

        // 50 playlists a page, with 34-character IDs and 30-character titles, as YouTube pages them.
        $page = (int)($options['query']['pageToken'] ?? 0);
        $items = [];

        for ($i = $page * 50; $i < min(self::$playlists, ($page + 1) * 50); $i++) {
            $items[] = ['id' => 'PL' . str_pad((string)$i, 32, 'x', STR_PAD_LEFT), 'snippet' => ['title' => mb_substr('Playlist title padded to 30ch ' . $i, 0, 30)]];
        }

        return ['items' => $items] + (($page + 1) * 50 < self::$playlists ? ['nextPageToken' => (string)($page + 1)] : []);
    }
}

it('stores the explorer cache of a source with hundreds of playlists', function() {
    $db = Craft::$app->getDb();
    $table = '{{%video_picker_sources}}';
    $originalType = $db->getTableSchema($table, true)->getColumn('cache')->dbType;
    $sources = VideoPicker::$plugin->getSources();
    $source = new SourceCacheColumnYouTube(['name' => 'Cache column', 'handle' => 'cacheColumn' . bin2hex(random_bytes(4)), 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture']);

    try {
        if ($db->getIsMysql()) {
            // Fresh installs already have the larger column, so start the migration from the previous schema.
            expect($originalType)->toBe('mediumtext');
            $db->createCommand()->alterColumn($table, 'cache', 'text')->execute();
        }

        expect((new m261209_000000_source_cache_mediumtext())->safeUp())->toBeTrue();

        if ($db->getIsMysql()) {
            expect($db->getTableSchema($table, true)->getColumn('cache')->dbType)->toBe('mediumtext');
        }

        expect($sources->saveSource($source))->toBeTrue();

        foreach ([12, 0] as $expectedRequests) {
            // A fresh source from the database, as the next hydrate request would load it.
            Craft::$app->getCache()->flush();
            VideoPicker::$plugin->set('sources', Sources::class);
            SourceCacheColumnYouTube::$requests = 0;
            $data = VideoPicker::$plugin->getSources()->getSourceById($source->id)->getExplorerData(false, true);

            expect($data['sections'])->toHaveCount(2)
                ->and(SourceCacheColumnYouTube::$requests)->toBe($expectedRequests);
        }

        expect((int)(new Query())->select('LENGTH(cache)')->from($table)->where(['id' => $source->id])->scalar())->toBeGreaterThan(65535);
    } finally {
        VideoPicker::$plugin->set('sources', Sources::class);

        if ($source->id) {
            $sources->deleteSource($source);
        }

        // Leave the column as this database had it, even when the migration failed.
        if ($db->getTableSchema($table, true)->getColumn('cache')->dbType !== $originalType) {
            $db->createCommand()->alterColumn($table, 'cache', $originalType)->execute();
            $db->getTableSchema($table, true);
        }
    }
});
