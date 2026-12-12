<?php

declare(strict_types=1);

use craft\errors\MissingComponentException;
use craft\helpers\Db;
use craft\helpers\Json;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\Source;
use verbb\videopicker\controllers\PluginController;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\SproutVideo;
use verbb\videopicker\sources\YouTube;

class UtilityClearYouTube extends YouTube
{
    public static int $requests = 0;
    public static string $title = 'Old title';

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        self::$requests++;

        return ['items' => [['id' => 'abcdefghijk', 'snippet' => [
            'title' => self::$title, 'publishedAt' => '2026-09-16T00:00:00Z',
        ]]]];
    }
}

// Sprout saves a video with a security token as `id/token` under a URL without the token.
class UtilityClearSprout extends SproutVideo
{
    public static int $requests = 0;
    public static string $title = 'Old Sprout title';

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        if ($uri !== 'videos/a1b2c3d4e5') {
            return [];
        }

        self::$requests++;

        return ['id' => 'a1b2c3d4e5', 'security_token' => 'f6a7b8c9d0', 'title' => self::$title, 'privacy' => 2];
    }
}

// Embed discovery for URLs no source handles. A miss stands in for the remote fetch and
// stores its result under the real cache key, as getEmbedData() does.
class UtilityClearEmbedVideos extends Videos
{
    public static int $requests = 0;
    public static string $title = 'Old generic title';
    public static ?string $landingUrl = null;

    public function getEmbedData(string $url): array
    {
        $cacheKey = utilityClearEmbedCacheKey($url);
        $cached = Craft::$app->getCache()->get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        self::$requests++;
        $data = [
            'title' => self::$title,
            'url' => self::$landingUrl ?? $url,
            'code' => '<iframe src="https://player.example.com/embed/1" allowfullscreen></iframe>',
            'hasProviderCode' => true,
        ];
        Craft::$app->getCache()->set($cacheKey, $data);

        return $data;
    }
}

const UTILITY_CLEAR_CANONICAL = 'https://youtu.be/abcdefghijk';

function utilityClearEmbedCacheKey(string $url): string
{
    return (new ReflectionMethod(Videos::class, '_embedCacheKey'))
        ->invoke(new Videos(), $url, VideoPicker::$plugin->getSettings());
}

function utilityClearVideoCache(string $url): void
{
    $originalRequest = Craft::$app->getRequest();
    CpRequestContext::activate('actions/video-picker/plugin/clear-video-cache');
    Craft::$app->getRequest()->setBodyParams(['videoUrl' => $url]);
    $controller = new PluginController('plugin', VideoPicker::$plugin);
    $controller->enableCsrfValidation = false;

    try {
        $controller->runAction('clear-video-cache');
    } catch (MissingComponentException $e) {
        // Console tests have no session for the notice, which is set after the cache is cleared.
        expect($e->getMessage())->toContain('Session');
    } finally {
        Craft::$app->set('request', $originalRequest);
    }
}

function utilityClearSource(string $suffix): UtilityClearYouTube
{
    $source = new UtilityClearYouTube(['name' => 'Utility clear ' . $suffix, 'handle' => 'utilityClear' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture']);
    expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();

    return $source;
}

function utilityClearInsert(string $videoId, string $videoUrl, string $title): void
{
    $record = new VideoRecord();
    $record->setAttributes([
        'videoId' => $videoId,
        'videoUrl' => $videoUrl,
        'data' => Json::encode(['id' => $videoId, 'url' => $videoUrl, 'title' => $title]),
        'dataVersion' => 1,
        'fetchedAt' => Db::prepareDateForDb(new DateTime()),
        'expiresAt' => Db::prepareDateForDb(new DateTime('+7 days')),
        'status' => Videos::CACHE_OK,
    ], false);
    $record->save(false);
}

function utilityClearCleanup(?Source $source, array $urls): void
{
    AdminUser::login();
    UtilityClearYouTube::$title = 'Old title';
    UtilityClearYouTube::$requests = 0;
    UtilityClearSprout::$title = 'Old Sprout title';
    UtilityClearSprout::$requests = 0;
    UtilityClearEmbedVideos::$title = 'Old generic title';
    UtilityClearEmbedVideos::$requests = 0;
    UtilityClearEmbedVideos::$landingUrl = null;

    if ($source?->id) {
        VideoPicker::$plugin->getSources()->deleteSource($source);
    }

    VideoRecord::deleteAll(['videoUrl' => $urls]);
    Craft::$app->getCache()->flush();
}

it('fetches current provider metadata after a video is cleared in Utilities', function() {
    AdminUser::login();
    $source = null;

    try {
        $source = utilityClearSource(bin2hex(random_bytes(4)));
        Craft::$app->getCache()->flush();
        expect((new Videos())->getVideoByUrl(UTILITY_CLEAR_CANONICAL)->title)->toBe('Old title');

        // The title changes at the provider, then the URL is cleared in Utilities.
        UtilityClearYouTube::$title = 'New title';
        utilityClearVideoCache(UTILITY_CLEAR_CANONICAL);
        expect(VideoRecord::findOne(['videoUrl' => UTILITY_CLEAR_CANONICAL]))->toBeNull();

        $video = (new Videos())->getVideoByUrl(UTILITY_CLEAR_CANONICAL);
        expect($video->title)->toBe('New title')
            ->and(UtilityClearYouTube::$requests)->toBe(2)
            ->and((new Videos())->getVideoByUrl(UTILITY_CLEAR_CANONICAL)->title)->toBe('New title');
    } finally {
        utilityClearCleanup($source, [UTILITY_CLEAR_CANONICAL]);
    }
});

it('clears the saved snapshot when another URL for the video is entered', function(string $url) {
    AdminUser::login();
    $source = null;

    try {
        $source = utilityClearSource(bin2hex(random_bytes(4)));
        Craft::$app->getCache()->flush();
        expect((new Videos())->getVideoByUrl(UTILITY_CLEAR_CANONICAL)->title)->toBe('Old title');

        UtilityClearYouTube::$title = 'New title';
        utilityClearVideoCache($url);
        expect(VideoRecord::findOne(['videoUrl' => UTILITY_CLEAR_CANONICAL]))->toBeNull()
            ->and((new Videos())->getVideoByUrl(UTILITY_CLEAR_CANONICAL)->title)->toBe('New title')
            ->and(UtilityClearYouTube::$requests)->toBe(2);
    } finally {
        utilityClearCleanup($source, [UTILITY_CLEAR_CANONICAL]);
    }
})->with([
    'watch URL' => ['https://www.youtube.com/watch?v=abcdefghijk'],
    'share link with tracking' => ['https://youtu.be/abcdefghijk?si=AbCdEf123'],
    'trailing space' => [UTILITY_CLEAR_CANONICAL . ' '],
    'trailing newline' => [UTILITY_CLEAR_CANONICAL . "\n"],
    'http scheme' => ['http://youtu.be/abcdefghijk'],
    'Shorts URL' => ['https://www.youtube.com/shorts/abcdefghijk'],
]);

it('only clears snapshots of the same video', function() {
    AdminUser::login();
    $source = null;
    $urls = [UTILITY_CLEAR_CANONICAL, 'https://www.youtube.com/watch?v=abcdefghijk', 'https://www.youtube.com/embed/ABCDEFGHIJK', 'https://provider.test/abcdefghijk'];

    try {
        $source = utilityClearSource(bin2hex(random_bytes(4)));
        // A row saved under another URL of the video, a video whose ID differs only in case,
        // and another provider's video with the same ID.
        utilityClearInsert('abcdefghijk', UTILITY_CLEAR_CANONICAL, 'Canonical');
        utilityClearInsert('abcdefghijk', 'https://www.youtube.com/watch?v=abcdefghijk', 'Watch');
        utilityClearInsert('ABCDEFGHIJK', 'https://www.youtube.com/embed/ABCDEFGHIJK', 'Other case');
        utilityClearInsert('abcdefghijk', 'https://provider.test/abcdefghijk', 'Other provider');

        expect(VideoPicker::$plugin->getVideos()->clearVideoCache('https://www.youtube.com/watch?v=abcdefghijk&t=42'))->toBeTrue()
            ->and(VideoRecord::find()->where(['videoUrl' => $urls])->select('videoUrl')->orderBy('videoUrl')->column())
            ->toBe(['https://provider.test/abcdefghijk', 'https://www.youtube.com/embed/ABCDEFGHIJK'])
            // The URL column ignores case, but the video it names doesn't.
            ->and(VideoPicker::$plugin->getVideos()->clearVideoCache('https://www.youtube.com/embed/abcdefghijk'))->toBeFalse();
    } finally {
        utilityClearCleanup($source, $urls);
    }
});

it('clears a Sprout video saved with its token when its embed URL is entered', function() {
    AdminUser::login();
    $source = null;
    $embedUrl = 'https://videos.sproutvideo.com/embed/a1b2c3d4e5/f6a7b8c9d0';
    $sproutUrl = 'https://sproutvideo.com/videos/a1b2c3d4e5';

    try {
        $suffix = bin2hex(random_bytes(4));
        $source = new UtilityClearSprout(['name' => 'Utility clear Sprout ' . $suffix, 'handle' => 'utilityClearSprout' . $suffix, 'enabled' => true, 'apiKey' => 'fixture']);
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue();
        Craft::$app->getCache()->flush();

        // The row's own URL parses to the ID without the token.
        expect((new Videos())->getVideoByUrl($embedUrl)->title)->toBe('Old Sprout title')
            ->and(VideoRecord::findOne(['videoUrl' => $sproutUrl])?->videoId)->toBe('a1b2c3d4e5/f6a7b8c9d0');

        UtilityClearSprout::$title = 'New Sprout title';
        utilityClearVideoCache($embedUrl);
        expect(VideoRecord::findOne(['videoUrl' => $sproutUrl]))->toBeNull()
            ->and((new Videos())->getVideoByUrl($embedUrl)->title)->toBe('New Sprout title')
            ->and(UtilityClearSprout::$requests)->toBe(2);

        // An embed URL with another token doesn't name the saved video, so its row stays.
        expect(VideoPicker::$plugin->getVideos()->clearVideoCache('https://videos.sproutvideo.com/embed/a1b2c3d4e5/0000000000'))->toBeFalse()
            ->and(VideoRecord::findOne(['videoUrl' => $sproutUrl]))->not->toBeNull();
    } finally {
        utilityClearCleanup($source, [$sproutUrl]);
    }
});

it('reports when a URL has nothing cached', function() {
    AdminUser::login();
    $source = null;

    try {
        $source = utilityClearSource(bin2hex(random_bytes(4)));
        $videos = VideoPicker::$plugin->getVideos();

        expect($videos->clearVideoCache('https://www.youtube.com/watch?v=abcdefghijk'))->toBeFalse()
            ->and($videos->clearVideoCache('https://video.example.com/not-cached'))->toBeFalse()
            ->and($videos->clearVideoCache('   '))->toBeFalse();
    } finally {
        utilityClearCleanup($source, []);
    }
});

it('fetches current embed metadata after a generic video is cleared in Utilities', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $url = 'https://video.example.com/watch/' . $suffix;
    $field = new VideoPickerField(['name' => 'Utility clear generic', 'handle' => 'utilityClearGeneric' . $suffix]);
    $plugin = VideoPicker::$plugin;
    $originalVideos = $plugin->get('videos');

    try {
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        Craft::$app->getCache()->flush();
        $plugin->set('videos', new UtilityClearEmbedVideos());
        $video = $plugin->getVideos()->getVideoByUrl($url, false, $field);
        expect($video->generic)->toBeTrue()
            ->and($video->title)->toBe('Old generic title')
            ->and(UtilityClearEmbedVideos::$requests)->toBe(1);

        // The page changes, then the URL is cleared in Utilities.
        UtilityClearEmbedVideos::$title = 'New generic title';
        utilityClearVideoCache($url . ' ');
        expect(VideoRecord::findOne(['videoUrl' => $url]))->toBeNull()
            ->and(Craft::$app->getCache()->get(utilityClearEmbedCacheKey($url)))->toBeFalse();

        $plugin->set('videos', new UtilityClearEmbedVideos());
        expect($plugin->getVideos()->getVideoByUrl($url, false, $field)->title)->toBe('New generic title')
            ->and(UtilityClearEmbedVideos::$requests)->toBe(2);

        // Discovery cached by the embed helpers alone, without a snapshot, also counts.
        VideoRecord::deleteAll(['videoUrl' => $url]);
        expect($plugin->getVideos()->clearVideoCache($url))->toBeTrue()
            ->and($plugin->getVideos()->clearVideoCache($url))->toBeFalse();
    } finally {
        $plugin->set('videos', $originalVideos);
        Craft::$app->getFields()->deleteField($field);
        utilityClearCleanup(null, [$url]);
    }
});

it('follows a short link to the source video it landed on', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $url = 'https://short.example.com/' . $suffix;
    $field = new VideoPickerField(['name' => 'Utility clear short link', 'handle' => 'utilityClearShort' . $suffix]);
    $plugin = VideoPicker::$plugin;
    $originalVideos = $plugin->get('videos');
    $source = null;

    try {
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        $source = utilityClearSource($suffix);
        Craft::$app->getCache()->flush();
        UtilityClearEmbedVideos::$landingUrl = UTILITY_CLEAR_CANONICAL;
        $plugin->set('videos', new UtilityClearEmbedVideos());

        // The field reads the short link through the YouTube source and its snapshot.
        expect($plugin->getVideos()->getVideoByUrl($url, false, $field)->title)->toBe('Old title')
            ->and(VideoRecord::findOne(['videoUrl' => UTILITY_CLEAR_CANONICAL]))->not->toBeNull();

        UtilityClearYouTube::$title = 'New title';
        utilityClearVideoCache($url);
        expect(VideoRecord::findOne(['videoUrl' => UTILITY_CLEAR_CANONICAL]))->toBeNull();

        $plugin->set('videos', new UtilityClearEmbedVideos());
        expect($plugin->getVideos()->getVideoByUrl($url, false, $field)->title)->toBe('New title');
    } finally {
        $plugin->set('videos', $originalVideos);
        Craft::$app->getFields()->deleteField($field);
        utilityClearCleanup($source, [$url, UTILITY_CLEAR_CANONICAL]);
    }
});
