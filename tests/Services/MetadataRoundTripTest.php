<?php

declare(strict_types=1);

use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use craft\helpers\Json;
use craft\helpers\StringHelper;

it('preserves literal shortcodes and emoji through repeated metadata cache reads', function() {
    $video = new Video([
        'id' => 'metadata-literals',
        'url' => 'https://example.test/metadata-literals',
        'sourceHandle' => 'literalOriginal',
        'title' => 'Write :smile: literally 😄',
        'description' => ':heart: is text; ❤️ is an emoji. 日本語',
        'authorName' => ':smile: author',
        'raw' => ['url' => 'https://example.test/:smile:', 'nested' => ['literal' => ':heart:', 'emoji' => '📚']],
    ]);
    $expected = $video->toArray();

    try {
        for ($i = 0; $i < 2; $i++) {
            (new Videos())->saveVideo($video);
            $video = (new Videos())->getVideoByUrl($video->url);
            expect($video->toArray())->toBe($expected);
        }

        (new Videos())->renameSourceHandle('literalOriginal', 'literalRenamed');
        $expected['sourceHandle'] = 'literalRenamed';
        expect((new Videos())->getVideoByUrl($video->url)->toArray())->toBe($expected);
    } finally {
        VideoRecord::deleteAll(['videoUrl' => 'https://example.test/metadata-literals']);
    }
});

it('reads legacy emoji snapshots and upgrades their encoding on refresh', function() {
    $video = new Video(['id' => 'legacy-emoji', 'url' => 'https://example.test/legacy-emoji', 'title' => 'Legacy 😄 📚']);

    try {
        (new Videos())->saveVideo($video);
        $record = VideoRecord::findOne(['videoUrl' => $video->url]);
        $record->data = StringHelper::emojiToShortcodes(Json::encode($video));
        $record->dataVersion = 0;
        $record->save(false);
        expect((new Videos())->getVideoByUrl($video->url)->title)->toBe($video->title);

        $video->title = 'Refreshed :smile: text 😄';
        (new Videos())->saveVideo($video);
        expect((new Videos())->getVideoByUrl($video->url)->title)->toBe($video->title)
            ->and((int)VideoRecord::findOne(['videoUrl' => $video->url])->dataVersion)->toBe(1);
    } finally {
        VideoRecord::deleteAll(['videoUrl' => $video->url]);
    }
});

it('converts a legacy snapshot once, without a refresh', function() {
    $video = new Video(['id' => 'legacy-convert', 'url' => 'https://example.test/legacy-convert', 'title' => 'Legacy 😄 “日本語”', 'raw' => ['views' => 12, 'tags' => []]]);
    $load = fn() => VideoRecord::findOne(['videoUrl' => $video->url]);

    try {
        (new Videos())->saveVideo($video);
        $record = $load();
        $record->setAttributes(['data' => StringHelper::emojiToShortcodes(Json::encode($video)), 'dataVersion' => 0, 'status' => 'stale', 'lastError' => 'Gone.'], false);
        $record->save(false);
        $before = $load();

        // Someone's save must not depend on this, so a read during one converts the video but not the row.
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            expect((new Videos())->getVideoByUrl($video->url)->title)->toBe($video->title)
                ->and((int)$load()->dataVersion)->toBe(0);
        } finally {
            $transaction->rollBack();
        }

        expect((new Videos())->getVideoByUrl($video->url)->toArray())->toBe($video->toArray());
        $after = $load();

        // Only the encoding changes. It's still due to be refreshed when it was, for the same reason.
        expect((int)$after->dataVersion)->toBe(1)
            ->and($after->data)->toBe($video->serializeData())
            ->and($after->getAttributes(null, ['data', 'dataVersion']))->toBe($before->getAttributes(null, ['data', 'dataVersion']));

        expect((new Videos())->getVideoByUrl($video->url)->toArray())->toBe($video->toArray());
    } finally {
        VideoRecord::deleteAll(['videoUrl' => $video->url]);
    }
});

it('keeps case-distinct video paths in separate snapshots', function() {
    $base = 'https://example.test/letter-case/';
    $urls = [$base . 'FilmA', $base . 'Filma'];

    try {
        foreach ($urls as $url) {
            (new Videos())->saveVideo(new Video(['id' => basename($url), 'url' => $url, 'title' => basename($url)]));
        }

        foreach ($urls as $url) {
            expect((new Videos())->getVideoByUrl($url)?->title)->toBe(basename($url));
        }
    } finally {
        VideoRecord::deleteAll(['videoUrl' => $urls]);
    }
});
