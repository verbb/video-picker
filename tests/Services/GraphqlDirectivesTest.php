<?php

declare(strict_types=1);

use craft\gql\GqlEntityRegistry;
use craft\gql\base\Directive;
use craft\gql\directives\FormatDateTime;
use craft\gql\directives\Markdown;
use craft\gql\directives\StripTags;
use craft\gql\directives\Trim;
use GraphQL\GraphQL;
use GraphQL\Language\DirectiveLocation;
use GraphQL\Type\Definition\Directive as GqlDirective;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Schema;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;
use verbb\videopicker\sources\YouTube;

/** A plugin's directive that works on any value, lists included. */
class GraphqlDirectivesFirstDirective extends Directive
{
    public static function create(): GqlDirective
    {
        return GqlEntityRegistry::getOrCreate(static::name(), fn() => new self(['name' => static::name(), 'locations' => [DirectiveLocation::FIELD]]));
    }

    public static function name(): string
    {
        return 'videoPickerTestFirst';
    }

    public static function apply(mixed $source, mixed $value, array $arguments, ResolveInfo $resolveInfo): mixed
    {
        return is_array($value) ? array_slice($value, 0, 1) : $value;
    }
}

function graphqlDirectivesResult(Video $video, string $selection, array $variables = [], string $arguments = ''): array
{
    // Each query builds its own types, as a request does.
    $handle = 'directives' . bin2hex(random_bytes(4));
    $schema = new Schema([
        'query' => new ObjectType(['name' => 'Query', 'fields' => ['video' => [
            'type' => (new VideoPickerField(['handle' => $handle]))->getContentGqlType(),
            'resolve' => fn() => $video,
        ]]]),
        'directives' => [...GraphQL::getStandardDirectives(), FormatDateTime::create(), Markdown::create(), StripTags::create(), Trim::create(), GraphqlDirectivesFirstDirective::create()],
    ]);
    $result = GraphQL::executeQuery($schema, "query$arguments { video { $selection } }", null, [], $variables)->toArray();

    expect(array_column($result['errors'] ?? [], 'message'))->toBe([]);

    return $result['data']['video'];
}

beforeEach(function() {
    $this->timeZone = Craft::$app->getTimeZone();
    Craft::$app->setTimeZone('Australia/Melbourne');
});

afterEach(function() {
    Craft::$app->setTimeZone($this->timeZone);
});

it('applies Craft’s directives to a video’s fields', function() {
    $video = new Video([
        'title' => '  Padded title  ',
        'description' => '<b>Bold</b> text',
        'date' => '2026-07-12T10:00:00Z',
        'duration' => 95,
        'thumbnails' => [['url' => 'https://example.com/a.jpg'], ['url' => 'https://example.com/b.jpg']],
    ]);

    expect(graphqlDirectivesResult($video, <<<'GQL'
        title @trim
        markdown: title @trim @markdown(inlineOnly: true)
        plain: title
        description @stripTags
        date @formatDateTime(format: $format, timezone: "UTC")
        formattedDuration @markdown
        thumbnails @videoPickerTestFirst
        skipped: title @include(if: false)
        GQL, ['format' => 'j F Y'], '($format: String)'))->toBe([
            'title' => 'Padded title',
            'markdown' => 'Padded title',
            'plain' => '  Padded title  ',
            'description' => 'Bold text',
            'date' => '12 July 2026',
            'formattedDuration' => "<p>01:35</p>\n",
            'thumbnails' => [['url' => 'https://example.com/a.jpg']],
        ]);
});

it('applies directives to a video’s embed fields', function() {
    $sources = VideoPicker::$plugin->getSources();
    $handle = 'directives' . bin2hex(random_bytes(4));
    $source = new YouTube(['name' => $handle, 'handle' => $handle, 'enabled' => false]);
    expect($sources->saveSource($source))->toBeTrue();

    try {
        $video = new Video(['id' => 'jfKfPfyJRdk', 'sourceHandle' => $handle]);
        $result = graphqlDirectivesResult($video, 'embedUrl embedHtml text: embedHtml @stripTags url: embedUrl @markdown(inlineOnly: true)');

        expect($result['embedUrl'])->toBe($video->getEmbedUrl())->toContain('jfKfPfyJRdk')
            ->and($result['embedHtml'])->toBe($video->getEmbedHtml())->toContain('<iframe')
            ->and($result['text'])->toBe('')
            ->and($result['url'])->toContain('jfKfPfyJRdk');
    } finally {
        $sources->deleteSource($source);
    }
});

it('formats the date of a newly fetched video the same as a saved one', function(string $date) {
    // Providers send `Z` or an offset. A saved video's date is read back in the site's time zone.
    $fetched = new Video();
    $fetched->date = new DateTime($date);
    $timeZone = $fetched->date->getTimezone()->getName();
    $saved = new Video(json_decode($fetched->serializeData(), true));
    $selection = 'date short: date @formatDateTime(format: "j F Y H:i") utc: date @formatDateTime(format: "j F Y H:i", timezone: "UTC")';

    expect(graphqlDirectivesResult($fetched, $selection))->toBe([
        'date' => '2026-07-13T06:30:00+10:00',
        'short' => '13 July 2026 06:30',
        'utc' => '12 July 2026 20:30',
    ])
        ->and(graphqlDirectivesResult($saved, $selection))->toBe(graphqlDirectivesResult($fetched, $selection))
        ->and($fetched->date->getTimezone()->getName())->toBe($timeZone);
})->with([
    'Z' => ['2026-07-12T20:30:00Z'],
    'offset' => ['2026-07-12T16:30:00-04:00'],
    'timestamp' => ['@1783888200'],
]);

it('returns missing values as null, with and without directives', function() {
    $fields = ['id', 'url', 'sourceHandle', 'date', 'duration', 'plays', 'authorName', 'authorUrl', 'authorUsername', 'title', 'description', 'width', 'height', 'embedHtml', 'embedUrl'];

    expect(graphqlDirectivesResult(new Video(), implode(' ', $fields) . ' formattedDuration thumbnails private formatted: date @formatDateTime(format: "Y")'))
        ->toBe(array_fill_keys($fields, null) + ['formattedDuration' => '', 'thumbnails' => [], 'private' => false, 'formatted' => null]);
});
