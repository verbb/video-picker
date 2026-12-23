<?php

declare(strict_types=1);

use verbb\videopicker\sources\BunnyStream;
use verbb\videopicker\sources\CloudflareStream;
use verbb\videopicker\sources\Dailymotion;
use verbb\videopicker\sources\Mux;
use verbb\videopicker\sources\SproutVideo;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\Wistia;
use verbb\videopicker\sources\YouTube;

use yii\i18n\MessageSource;

/** Two collections from each provider, one named like a string of the plugin's and one without a name. */
trait ExplorerTranslationsResponses
{
    public function cachedRequest(string $method = 'GET', string $uri = '', array $options = [])
    {
        $type = str_contains($uri, 'folders') ? 'projects' : basename($uri);
        $items = [
            ['id' => 'a1', 'guid' => 'a1', 'uri' => "/users/fixture/$type/a1", 'name' => 'Library', 'snippet' => ['title' => 'Library']],
            ['id' => 'b2', 'guid' => 'b2'],
        ];

        return match (true) {
            $this instanceof YouTube => ['items' => array_slice($items, 0, 1)],
            $this instanceof Vimeo => ['data' => array_slice($items, 0, 1)],
            $this instanceof BunnyStream => ['items' => $items, 'totalItems' => 2],
            $this instanceof SproutVideo => ['folders' => $items],
            default => $items,
        };
    }
}

/** Mark every plugin message as translated for the callback, by putting it in brackets. */
function withExplorerTranslations(Closure $callback): mixed
{
    $i18n = Craft::$app->getI18n();
    $original = $i18n->translations['video-picker'];
    $messages = require dirname((new ReflectionClass(verbb\videopicker\VideoPicker::class))->getFileName()) . '/translations/en/video-picker.php';
    $i18n->translations['video-picker'] = new class(array_map(fn(string $message) => "[$message]", $messages)) extends MessageSource {
        public $forceTranslation = true;

        public function __construct(private readonly array $messages)
        {
            parent::__construct();
        }

        protected function loadMessages($category, $language): array
        {
            return $this->messages;
        }
    };

    try {
        return $callback();
    } finally {
        $i18n->translations['video-picker'] = $original;
    }
}

/** The names in the explorer's sidebar, as section => collections. */
function explorerNames(array $data): array
{
    return array_map(fn(array $section) => array_column($section['collections'], 'name'), array_column($data['sections'], null, 'name'));
}

it('translates the plugin’s own names in the explorer, and leaves the provider’s alone', function(Closure $factory, array $expected) {
    $source = $factory();
    $untranslated = $source->getExplorerData();
    $read = fn() => json_decode(json_encode($source->getExplorerData()), true);

    expect(explorerNames(withExplorerTranslations($read)))->toBe($expected);

    // The saved sections are shared by users with different languages, so they have to stay untranslated.
    $source->cache = json_decode(json_encode($source->cache), true);

    expect(explorerNames(withExplorerTranslations($read)))->toBe($expected)
        ->and($read())->toBe(json_decode(json_encode($untranslated), true));
})->with([
    'YouTube' => [
        fn() => new class extends YouTube { use ExplorerTranslationsResponses; },
        ['[Library]' => ['[Uploads]', '[Likes]'], '[Playlists]' => ['Library']],
    ],
    'Vimeo' => [
        fn() => new class extends Vimeo { use ExplorerTranslationsResponses; },
        ['[Library]' => ['[Uploads]', '[Likes]'], '[Folders]' => ['Library'], '[Showcases]' => ['Library'], '[Channels]' => ['Library']],
    ],
    'Wistia' => [
        fn() => new class extends Wistia { use ExplorerTranslationsResponses; },
        ['[Library]' => ['[All Medias]'], '[Projects]' => ['Library', '[Project b2]']],
    ],
    'Bunny Stream' => [
        fn() => new class extends BunnyStream { use ExplorerTranslationsResponses; },
        ['[Library]' => ['[All Videos]'], '[Collections]' => ['Library', '[Collection b2]']],
    ],
    'Sprout Video' => [
        fn() => new class extends SproutVideo { use ExplorerTranslationsResponses; },
        ['[Library]' => ['[All Videos]'], '[Folders]' => ['Library', '[Folder b2]']],
    ],
    'Dailymotion' => [
        fn() => new Dailymotion(['channelUser' => 'fixture']),
        ['[Library]' => ['[Channel Uploads]']],
    ],
    'Mux' => [
        fn() => new Mux(),
        ['[Library]' => ['[Assets]']],
    ],
    'Cloudflare Stream' => [
        fn() => new CloudflareStream(),
        ['[Library]' => ['[Videos]']],
    ],
]);
