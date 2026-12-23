<?php

declare(strict_types=1);

use craft\helpers\StringHelper;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\YouTube;
use yii\caching\ArrayCache;
use yii\db\Exception as DbException;

/**
 * Loses the transaction in one cache write and hides it, as Craft's database cache does when MySQL picks that write to end a deadlock.
 */
class CacheWriteLosesTransaction extends ArrayCache
{
    public ?string $loseOn = null;
    public int $lost = 0;

    public function set($key, $value, $duration = null, $dependency = null)
    {
        return $this->_lose((string)$key) ? false : parent::set($key, $value, $duration, $dependency);
    }

    public function delete($key)
    {
        return $this->_lose((string)$key) ? false : parent::delete($key);
    }

    // Clearing a source's cache writes its tag here.
    public function multiSet($items, $duration = null, $dependency = null)
    {
        return $this->_lose('tag') ? array_keys($items) : parent::multiSet($items, $duration, $dependency);
    }

    private function _lose(string $key): bool
    {
        $pdo = Craft::$app->getDb()->pdo;

        if ($this->loseOn === null || !str_contains($key, $this->loseOn) || !$pdo->inTransaction()) {
            return false;
        }

        $pdo->rollBack();
        $this->lost++;

        return true;
    }
}

class CacheWriteYouTube extends YouTube
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        throw new RuntimeException('Provider is down.');
    }
}

class CacheWriteAliasVideos extends Videos
{
    public function getEmbedData(string $url): array
    {
        return ['title' => 'Alias', 'url' => $url, 'code' => '<iframe src="https://www.youtube.com/embed/cacheWrite1"></iframe>', 'hasProviderCode' => true];
    }
}

/** A saved video that's due to be looked up again. */
function cacheWriteRecord(string $url, bool $private = false): Video
{
    $video = new Video(['id' => basename($url), 'url' => $url, 'title' => 'Saved', 'private' => $private, 'sourceHandle' => 'cacheWriteOther']);
    $record = new VideoRecord(['videoId' => $video->id, 'videoUrl' => $url, 'data' => $video->serializeData(), 'dataVersion' => 1, 'fetchedAt' => '2026-01-01 00:00:00', 'expiresAt' => '2026-01-01 00:00:00', 'status' => 'ok']);
    expect($record->save(false))->toBeTrue();

    return $video;
}

beforeEach(function() {
    $handle = 'cacheWrite' . bin2hex(random_bytes(4));
    $this->url = 'https://youtu.be/cache' . bin2hex(random_bytes(3));
    $this->field = new VideoPickerField(['name' => 'Cache write', 'handle' => 'cacheWrite', 'uid' => StringHelper::UUID()]);
    $this->source = new CacheWriteYouTube(['name' => $handle, 'handle' => $handle, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture']);
    expect(VideoPicker::$plugin->getSources()->saveSource($this->source))->toBeTrue();
    $this->cache = Craft::$app->getCache();
    Craft::$app->set('cache', $this->losing = new CacheWriteLosesTransaction());

    $this->expectLostSave = function(string $loseOn, Closure $lookup) {
        $this->losing->loseOn = $loseOn;
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            expect($lookup)->toThrow(DbException::class, 'The database transaction ended');
        } finally {
            $transaction->rollBack();
            // The write under test is what lost it.
            expect($this->losing->lost)->toBe(1);
        }
    };
});

afterEach(function() {
    Craft::$app->set('cache', $this->cache);
    VideoRecord::deleteAll(['videoUrl' => $this->url]);
    VideoPicker::$plugin->getSources()->deleteSource($this->source);
});

it('notices a save that remembering a failed lookup lost', function() {
    ($this->expectLostSave)(':lookup-failure:', fn() => (new Videos())->getVideoByUrl($this->url));
});

it('notices a save that remembering where an alias lands lost', function() {
    ($this->expectLostSave)(':source', fn() => (new CacheWriteAliasVideos())->getVideoByUrl('https://alias.example.test/film', false, $this->field));
});

it('notices a save that backing off from a private video lost', function() {
    cacheWriteRecord($this->url, true);
    ($this->expectLostSave)(':private-backoff:', fn() => (new Videos())->getVideoByUrl($this->url, false, $this->field));
});

it('notices a save that clearing cached responses lost', function(string $lookup, string $loseOn) {
    $video = cacheWriteRecord($this->url);
    ($this->expectLostSave)($loseOn, match ($lookup) {
        'an expired video' => fn() => (new Videos())->getVideoByUrl($this->url),
        'Refresh' => fn() => (new Videos())->getVideoByUrl($this->url, true),
        'a video the field refuses' => fn() => (new Videos())->recheckVideo($video, $this->field),
    });
})->with([
    ['an expired video', ':req:'],
    ['Refresh', 'tag'],
    ['a video the field refuses', ':req:'],
]);
