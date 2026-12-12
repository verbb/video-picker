<?php

declare(strict_types=1);

use craft\events\RegisterComponentTypesEvent;
use craft\helpers\App;
use craft\helpers\Db;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\CredentialsSource;
use verbb\videopicker\base\Source;
use verbb\videopicker\models\Video;
use verbb\videopicker\services\Sources;
use yii\base\Event;

// A source that needs no settings, built as docs/developers/custom-sources.md describes.
class CustomSourceConfiguredTestPlain extends Source
{
    public static string $providerHandle = 'customPlainProvider';

    public static function displayName(): string
    {
        return 'Custom Plain Provider';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function getEmbedUrlFormat(): string
    {
        return 'https://plain-provider.test/embed/{id}';
    }

    public function getVideoIdFromUrl(string $url): ?string
    {
        return preg_match('#^https://plain-provider\.test/(\w+)$#', $url, $matches) ? $matches[1] : null;
    }

    public function getVideoById(string $id): ?Video
    {
        return new Video([
            'id' => $id,
            'url' => 'https://plain-provider.test/' . $id,
            'title' => 'Plain video ' . $id,
            'sourceHandle' => $this->handle,
        ]);
    }
}

// An API-key source, with the guide's `isConfigured()` example.
class CustomSourceConfiguredTestKey extends CredentialsSource
{
    public static string $providerHandle = 'customKeyProvider';
    public static int $pings = 0;

    public ?string $apiKey = null;

    public static function displayName(): string
    {
        return 'Custom Key Provider';
    }

    public function settingsAttributes(): array
    {
        $attributes = parent::settingsAttributes();
        $attributes[] = 'apiKey';

        return $attributes;
    }

    public function isConfigured(): bool
    {
        return (bool)App::parseEnv($this->apiKey);
    }

    protected function pingCredentials(): void
    {
        self::$pings++;
    }
}

it('makes custom Source and CredentialsSource classes usable once they implement isConfigured()', function() {
    $listener = function(RegisterComponentTypesEvent $event) {
        $event->types[] = CustomSourceConfiguredTestPlain::class;
        $event->types[] = CustomSourceConfiguredTestKey::class;
    };
    Event::on(Sources::class, Sources::EVENT_REGISTER_SOURCE_TYPES, $listener);

    $suffix = bin2hex(random_bytes(4));
    $sources = VideoPicker::$plugin->getSources();
    $plain = new CustomSourceConfiguredTestPlain(['name' => 'Plain ' . $suffix, 'handle' => 'customPlain' . $suffix, 'enabled' => true]);
    $key = new CustomSourceConfiguredTestKey(['name' => 'Key ' . $suffix, 'handle' => 'customKey' . $suffix, 'enabled' => true, 'apiKey' => 'fixture-key']);
    $empty = new CustomSourceConfiguredTestKey(['name' => 'Empty ' . $suffix, 'handle' => 'customEmpty' . $suffix, 'enabled' => true]);
    $videoUrl = 'https://plain-provider.test/v' . $suffix;
    CustomSourceConfiguredTestKey::$pings = 0;

    try {
        expect($sources->saveSource($plain))->toBeTrue()
            ->and($sources->saveSource($key))->toBeTrue()
            ->and($sources->saveSource($empty))->toBeTrue();

        // A source with no settings is usable straight away and resolves its URLs.
        $fieldSources = array_map(fn($source) => $source->handle, $sources->getSourcesForField(null));

        expect($sources->getSourceByHandle($plain->handle)->isUsable())->toBeTrue()
            ->and($fieldSources)->toContain($plain->handle)
            ->and(VideoPicker::$plugin->getVideos()->getVideoByUrl($videoUrl, true)?->title)->toBe('Plain video v' . $suffix);

        // An API-key source needs Connect, which pings the provider before it becomes usable.
        $savedKey = $sources->getSourceByHandle($key->handle);

        expect($savedKey->isUsable())->toBeFalse()
            ->and($savedKey->checkConnection(false))->toBeTrue()
            ->and(CustomSourceConfiguredTestKey::$pings)->toBe(1)
            ->and($savedKey->isUsable())->toBeTrue()
            ->and($savedKey->getConnectionStatus())->toBe('connected');

        // Without its key, it stays unconfigured and Connect doesn't call the provider.
        $savedEmpty = $sources->getSourceByHandle($empty->handle);

        expect($savedEmpty->checkConnection(false))->toBeFalse()
            ->and(CustomSourceConfiguredTestKey::$pings)->toBe(1)
            ->and($savedEmpty->isUsable())->toBeFalse();
    } finally {
        Db::delete('{{%video_picker_videos}}', ['videoUrl' => $videoUrl]);

        foreach ([$plain, $key, $empty] as $source) {
            if ($source->id) {
                $sources->deleteSource($source);
            }
        }

        Event::off(Sources::class, Sources::EVENT_REGISTER_SOURCE_TYPES, $listener);
    }
});
