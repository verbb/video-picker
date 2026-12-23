<?php

declare(strict_types=1);

use craft\helpers\StringHelper;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Wistia;

class AutomaticRefreshWistia extends Wistia
{
    public static array $requests = [];
    public static ?string $title = 'First';

    public function isConfigured(): bool
    {
        return true;
    }
    public function isConnected(): bool
    {
        return true;
    }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        self::$requests[] = $uri;

        if ($uri === 'account.json') {
            return ['name' => 'Acme', 'url' => 'https://acme.wistia.com'];
        }

        if (self::$title === null) {
            throw new RuntimeException('Provider is down.');
        }

        $media = ['id' => 1, 'hashed_id' => 'refresh001', 'type' => 'Video', 'name' => self::$title, 'duration' => 20];

        return $uri === 'medias.json' ? [$media] : $media;
    }

    /** What a new request to the site would ask the provider for. */
    public static function ask(Closure $work): array
    {
        self::$requests = [];
        $work();

        return self::$requests;
    }
}

const AUTOMATIC_REFRESH_URL = 'https://home.wistia.com/medias/refresh001';

beforeEach(function() {
    $handle = 'autoRefresh' . bin2hex(random_bytes(4));
    AutomaticRefreshWistia::$title = 'First';
    $this->field = new VideoPickerField(['name' => 'Automatic refresh', 'handle' => 'autoRefresh', 'uid' => StringHelper::UUID()]);
    $this->source = new AutomaticRefreshWistia(['name' => $handle, 'handle' => $handle, 'enabled' => true, 'accessToken' => 'fixture']);
    expect(VideoPicker::$plugin->getSources()->saveSource($this->source))->toBeTrue();

    $this->read = fn(bool $refresh = false): ?Video => (new Videos())->getVideoByUrl(AUTOMATIC_REFRESH_URL, $refresh, $this->field);
    // The source's own list and account, as Browse videos and other videos load them.
    $this->shared = function() {
        $this->source->getVideos('medias');
        $this->source->cachedRequest('GET', 'account.json');
    };
    $this->expire = fn() => VideoRecord::updateAll(['expiresAt' => '2026-01-01 00:00:00'], ['videoId' => 'refresh001']);

    ($this->read)();
    ($this->shared)();
    expect(AutomaticRefreshWistia::ask($this->shared))->toBe([]);
});

afterEach(function() {
    $this->source->clearLocalCache();
    VideoRecord::deleteAll(['videoId' => 'refresh001']);
    VideoPicker::$plugin->getSources()->deleteSource($this->source);
});

it('only asks for the video when an expired copy is refreshed', function() {
    ($this->expire)();
    AutomaticRefreshWistia::$title = 'Second';

    expect(AutomaticRefreshWistia::ask(fn() => expect(($this->read)()->title)->toBe('Second')))->toBe(['medias/refresh001.json'])
        ->and(AutomaticRefreshWistia::ask($this->shared))->toBe([])
        // Its new response is cached for other lookups.
        ->and(AutomaticRefreshWistia::ask(fn() => expect($this->source->getVideoById('refresh001')->title)->toBe('Second')))->toBe([]);
});

it('doesn’t keep the old response when a refresh fails', function() {
    ($this->expire)();
    AutomaticRefreshWistia::$title = null;
    expect(($this->read)()->title)->toBe('First');

    AutomaticRefreshWistia::$title = 'Second';
    expect(AutomaticRefreshWistia::ask(fn() => expect($this->source->getVideoById('refresh001')->title)->toBe('Second')))->toBe(['medias/refresh001.json']);
});

it('only asks for the video when a refused one is checked again', function() {
    VideoRecord::updateAll(['fetchedAt' => '2026-01-01 00:00:00'], ['videoId' => 'refresh001']);
    $video = ($this->read)();

    expect(AutomaticRefreshWistia::ask(fn() => (new Videos())->recheckVideo($video, $this->field)))->toBe(['medias/refresh001.json'])
        ->and(AutomaticRefreshWistia::ask($this->shared))->toBe([]);
});

it('asks once for each response a refresh needs, and not for shared ones', function() {
    $source = new class (['handle' => 'refreshRequests']) extends Wistia {
        public static array $requests = [];
        public static bool $down = false;

        public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
        {
            self::$requests[] = $uri;

            return self::$down ? throw new RuntimeException('Provider is down.') : ['uri' => $uri];
        }

        public function getVideoByUrl(string $url): ?Video
        {
            $this->cachedSharedRequest('GET', 'account');
            $this->cachedRequest('GET', 'video');
            $this->cachedRequest('GET', 'video');

            return null;
        }
    };

    try {
        $source->getVideoByUrl('');
        expect($source::$requests)->toBe(['account', 'video']);
        $source::$requests = [];
        $source->refreshVideoByUrl('');
        expect($source::$requests)->toBe(['video']);

        // It's back to using the cache afterwards.
        $source->getVideoByUrl('');
        expect($source::$requests)->toBe(['video']);

        // A cache that can't be written to, such as a locked database, doesn't hide the provider's error.
        $source::$down = true;
        $cache = Craft::$app->getCache();
        Craft::$app->set('cache', new class () extends yii\caching\ArrayCache {
            public function delete($key)
            {
                throw new RuntimeException('Cache is locked.');
            }
        });

        try {
            expect(fn() => $source->refreshVideoByUrl(''))->toThrow(RuntimeException::class, 'Provider is down.');
        } finally {
            Craft::$app->set('cache', $cache);
        }
    } finally {
        $source->clearLocalCache();
    }
});

it('still clears everything the source has cached for Refresh', function() {
    ($this->read)(true);

    expect(AutomaticRefreshWistia::ask($this->shared))->toContain('medias.json');
});
