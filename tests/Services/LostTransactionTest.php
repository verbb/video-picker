<?php

declare(strict_types=1);

use craft\cache\DbCache;
use craft\helpers\App;
use craft\helpers\Db;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\YouTube;
use verbb\videopicker\variables\VideoPickerVariable;
use yii\base\Event;
use yii\caching\TagDependency;
use yii\db\BaseActiveRecord;
use yii\db\Exception as DbException;

/**
 * New URLs for each test, as MySQL locks more than the row while a deleted one with the same URL is still in the index.
 */
function lostTransactionUrl(string $video, bool $renew = false): string
{
    static $urls = [];

    if ($renew || !$urls) {
        $urls = ['vimeo' => 'https://vimeo.com/' . random_int(900000000, 999999999) . '/abcdef1234'];

        foreach (['first', 'second', 'new'] as $name) {
            $urls[$name] = 'https://youtu.be/lost_' . bin2hex(random_bytes(3));
        }
    }

    return $urls[$video];
}

class LostTransactionYouTube extends YouTube
{
    public static ?Closure $onRequest = null;

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        (self::$onRequest)?->__invoke();

        return ['items' => [['id' => $options['query']['id'], 'snippet' => ['title' => 'From the provider']]]];
    }
}

class LostTransactionVimeo extends Vimeo
{
    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        (LostTransactionYouTube::$onRequest)?->__invoke();

        return [];
    }
}

function lostTransactionUpdate(string $video): void
{
    Db::update(VideoRecord::tableName(), ['lastError' => 'ours'], ['videoUrl' => lostTransactionUrl($video)]);
}

function lostTransactionCleanUp(): void
{
    VideoRecord::deleteAll(['videoUrl' => array_map(lostTransactionUrl(...), ['first', 'second', 'new', 'vimeo'])]);
}

/** Runs a lookup in a transaction that loses a deadlock, and expects an error. `$lock` is a query for the other request to run first. */
function lostTransactionDeadlock(Closure $lookup, ?string $lock = null): void
{
    $db = Craft::$app->getDb();

    if (!$db->getIsMysql() || !extension_loaded('mysqli')) {
        test()->markTestSkipped('A deadlock in one process needs MySQL and an asynchronous query.');
    }

    // The other request has changed more rows, so MySQL undoes ours.
    $config = App::dbConfig();
    preg_match('/host=([^;]+)/', $config['dsn'], $host);
    preg_match('/dbname=([^;]+)/', $config['dsn'], $name);
    preg_match('/port=(\d+)/', $config['dsn'], $port);
    $other = new mysqli($host[1], $config['username'], $config['password'], $name[1], (int)($port[1] ?? 3306));
    $table = $db->getSchema()->getRawTableName(VideoRecord::tableName());
    $other->begin_transaction();

    for ($i = 0; $i < 30; $i++) {
        $other->query("INSERT INTO `$table` (videoId, videoUrl, dateCreated, dateUpdated) VALUES ('x', 'https://example.test/lost-transaction-$i', NOW(), NOW())");
    }

    $other->query("UPDATE `$table` SET lastError = 'theirs' WHERE videoUrl = '" . lostTransactionUrl('second') . "'");

    if ($lock) {
        $other->query($lock);
    }

    // Each now has something the other waits for.
    $transaction = $db->beginTransaction();
    lostTransactionUpdate('first');
    $other->query("UPDATE `$table` SET lastError = 'theirs' WHERE videoUrl = '" . lostTransactionUrl('first') . "'", MYSQLI_ASYNC);

    try {
        expect($lookup)->toThrow(DbException::class);
    } finally {
        $transaction->rollBack();
        $other->reap_async_query();
        $other->rollback();
        $other->close();
    }
}

beforeEach(function() {
    lostTransactionUrl('first', true);
    LostTransactionYouTube::$onRequest = null;
    $sources = VideoPicker::$plugin->getSources();
    $this->sources = [];

    foreach ([LostTransactionYouTube::class, LostTransactionVimeo::class] as $class) {
        $handle = 'lostTransaction' . bin2hex(random_bytes(4));
        $this->sources[] = $source = new $class(['name' => $handle, 'handle' => $handle, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture']);
        expect($sources->saveSource($source))->toBeTrue();
    }

    foreach (['first', 'second'] as $video) {
        $url = lostTransactionUrl($video);
        (new Videos())->saveVideo(new Video(['id' => basename($url), 'url' => $url, 'title' => 'Saved']));
    }

    VideoRecord::updateAll(['expiresAt' => '2026-01-01 00:00:00'], ['videoUrl' => [lostTransactionUrl('first'), lostTransactionUrl('second')]]);
    VideoPicker::$plugin->set('videos', new Videos());
});

afterEach(function() {
    Event::off(VideoRecord::class, BaseActiveRecord::EVENT_BEFORE_UPDATE);
    LostTransactionYouTube::$onRequest = null;
    Craft::$app->getDb()->getTransaction()?->rollBack();

    foreach ($this->sources as $source) {
        $source->clearLocalCache();
        VideoPicker::$plugin->getSources()->deleteSource($source);
    }

    VideoPicker::$plugin->set('videos', new Videos());
    lostTransactionCleanUp();
});

it('lets a deadlock during a save reach Craft', function(Closure $lookup) {
    lostTransactionDeadlock($lookup);
})->with([
    'saving over an existing row' => [function() {
        $url = lostTransactionUrl('second');
        (new Videos())->saveVideo(new Video(['id' => basename($url), 'url' => $url, 'title' => 'Ours']));
    }],
    'the Twig helper refreshing an expired video' => [fn() => (new VideoPickerVariable())->getVideoByUrl(lostTransactionUrl('second'))],
    'an error something else hides during the provider request' => [function() {
        LostTransactionYouTube::$onRequest = function() {
            try {
                lostTransactionUpdate('second');
            } catch (Throwable) {
            }
        };
        VideoPicker::$plugin->getVideos()->getVideoByUrl(lostTransactionUrl('new'));
    }],
    'an error a YouTube source turns into a video error' => [function() {
        LostTransactionYouTube::$onRequest = fn() => lostTransactionUpdate('second');
        VideoPicker::$plugin->getVideos()->getVideoByUrl(lostTransactionUrl('new'));
    }],
    'an error a Vimeo source turns into a video error' => [function() {
        LostTransactionYouTube::$onRequest = fn() => lostTransactionUpdate('second');
        VideoPicker::$plugin->getVideos()->getVideoByUrl(lostTransactionUrl('vimeo'));
    }],
]);

it('lets a deadlock that Craft’s database cache hides reach Craft', function(Closure $lookup) {
    $db = Craft::$app->getDb();
    $cache = Craft::$app->getCache();
    $table = '{{%video_picker_lost_transaction}}';
    $db->createCommand()->createTable($table, ['id' => 'char(128) NOT NULL PRIMARY KEY', 'expire' => 'integer', 'data' => 'blob'])->execute();
    Craft::$app->set('cache', new DbCache(['db' => $db, 'cacheTable' => $table]));
    // Store the tag first, so that the lookup only writes the embed data.
    TagDependency::invalidate(Craft::$app->getCache(), 'video-picker-embed');

    try {
        // The other request holds the cache table, so storing the embed data is what loses the deadlock.
        lostTransactionDeadlock($lookup, 'SELECT * FROM ' . $db->quoteSql($table) . ' FOR UPDATE');
    } finally {
        Craft::$app->set('cache', $cache);
        $db->createCommand()->dropTable($table)->execute();
    }
})->with([
    // A private address is refused without a request, and that answer is cached like any other.
    'a field looking up a URL with no source' => [fn() => VideoPicker::$plugin->getVideos()->getVideoByUrl('https://127.0.0.1/lost', false, new VideoPickerField())],
    'the Twig embed helper' => [fn() => (new VideoPickerVariable())->getEmbedHtml('https://127.0.0.1/lost')],
]);

it('keeps returning null from the Twig helper for an error that leaves the transaction alone', function(bool $inTransaction) {
    $transaction = $inTransaction ? Craft::$app->getDb()->beginTransaction() : null;
    Event::on(VideoRecord::class, BaseActiveRecord::EVENT_BEFORE_UPDATE, fn() => throw new DbException('Not saved.'));

    expect((new VideoPickerVariable())->getVideoByUrl(lostTransactionUrl('first')))->toBeNull();
    $transaction?->commit();
})->with([
    'in a transaction' => [true],
    'outside a transaction' => [false],
]);

it('keeps provider errors on the video during a save', function() {
    Craft::$app->getDb()->beginTransaction();
    LostTransactionYouTube::$onRequest = fn() => throw new RuntimeException('Provider is down.');

    expect(VideoPicker::$plugin->getVideos()->getVideoByUrl(lostTransactionUrl('new'))->getFirstError('url'))->toBe('Provider is down.')
        ->and((new VideoPickerVariable())->getVideoByUrl(lostTransactionUrl('first'))->title)->toBe('Saved');
});

it('looks up videos in a migration whose transaction a schema change has committed', function() {
    $db = Craft::$app->getDb();
    $transaction = $db->beginTransaction();
    $db->pdo->exec('COMMIT');

    expect((new VideoPickerVariable())->getVideoByUrl(lostTransactionUrl('first'))->title)->toBe('From the provider');
    $transaction->commit();
});
