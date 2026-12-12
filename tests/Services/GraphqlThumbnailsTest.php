<?php

declare(strict_types=1);

use craft\elements\GlobalSet;
use craft\fieldlayoutelements\CustomField;
use craft\gql\GqlEntityRegistry;
use craft\gql\TypeLoader;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use GraphQL\Type\Definition\ScalarType;
use Tests\Support\AdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\gql\types\ArrayType;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Videos;

class GraphqlThumbnailsVideos extends Videos
{
    public static array $payload = [];

    public function getEmbedData(string $url): array
    {
        return self::$payload;
    }
}

// Another plugin's JSON scalar registered under the `ArrayType` key, which serializes to a JSON string as Vizy's does.
class GraphqlThumbnailsOtherArrayType extends ScalarType
{
    public $name = 'ArrayType';

    public static function getType(): mixed
    {
        return GqlEntityRegistry::getEntity('ArrayType') ?: GqlEntityRegistry::createEntity('ArrayType', new self());
    }

    public function serialize($value): string
    {
        return Json::encode($value);
    }

    public function parseValue($value)
    {
        return $value;
    }

    public function parseLiteral($valueNode, ?array $variables = null)
    {
        return $valueNode;
    }
}

it('returns thumbnails as structured data, with and without lazy GraphQL types', function(bool $lazy, bool $otherScalar) {
    AdminUser::login();
    $suffix = strtolower(StringHelper::randomString(6));
    $url = 'https://media.example.com/watch/' . $suffix;
    $general = Craft::$app->getConfig()->getGeneral();
    $originalLazy = $general->lazyGqlTypes;
    $originalCaching = $general->enableGraphqlCaching;
    $plugin = VideoPicker::$plugin;
    $originalVideos = $plugin->get('videos');
    $plugin->set('videos', new GraphqlThumbnailsVideos());
    GraphqlThumbnailsVideos::$payload = [
        'title' => 'Fixture video',
        'url' => $url,
        'code' => '<iframe src="https://player.example.com/embed/1" allowfullscreen></iframe>',
        'hasProviderCode' => true,
        'providerName' => 'Fixture Video',
        'image' => 'https://media.example.com/a.jpg',
    ];

    $field = new VideoPickerField(['name' => 'GraphQL video', 'handle' => 'gqlVideo' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => GlobalSet::class]);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)]])]);
    expect(Craft::$app->getFields()->saveLayout($layout))->toBeTrue();
    $set = new GlobalSet(['name' => 'GraphQL ' . $suffix, 'handle' => 'gqlSet' . $suffix, 'fieldLayoutId' => $layout->id]);
    $set->setFieldLayout($layout);

    try {
        expect(Craft::$app->getGlobals()->saveSet($set))->toBeTrue();
        $set->setScenario(GlobalSet::SCENARIO_LIVE);
        $set->setFieldValue($field->handle, $url);
        expect(Craft::$app->getElements()->saveElement($set))->toBeTrue();
        $set = Craft::$app->getGlobals()->getSetById($set->id);

        $schema = new GqlSchema(['name' => 'Thumbnails ' . $suffix, 'uid' => StringHelper::UUID(), 'scope' => ['globalsets.' . $set->uid . ':read']]);
        $query = '{ globalSet(handle: "' . $set->handle . '") { ... on ' . $set->handle . '_GlobalSet { ' . $field->handle . ' { title thumbnails } } } }';

        $general->enableGraphqlCaching = false;
        $general->lazyGqlTypes = $lazy;
        Craft::$app->getGql()->flushCaches();

        if ($otherScalar) {
            GraphqlThumbnailsOtherArrayType::getType();
        }

        $result = Craft::$app->getGql()->executeQuery($schema, $query, null, null, true);

        expect(array_map(fn(array $error) => $error['debugMessage'] ?? $error['message'], $result['errors'] ?? []))->toBe([]);
        $video = $result['data']['globalSet'][$field->handle];
        expect($video['title'])->toBe('Fixture video')
            ->and($video['thumbnails'])->toBe([['url' => 'https://media.example.com/a.jpg']]);
    } finally {
        $general->lazyGqlTypes = $originalLazy;
        $general->enableGraphqlCaching = $originalCaching;
        Craft::$app->getGql()->flushCaches();
        $plugin->set('videos', $originalVideos);
        GraphqlThumbnailsVideos::$payload = [];

        if ($set->id) {
            Craft::$app->getGlobals()->deleteSet($set);
        }

        Craft::$app->getFields()->deleteField($field);
        VideoRecord::deleteAll(['videoUrl' => $url]);
    }
})->with([
    'prebuilt types' => [false, false],
    'lazy types' => [true, false],
    'prebuilt types with another ArrayType scalar' => [false, true],
    'lazy types with another ArrayType scalar' => [true, true],
]);

it('keeps its JSON scalar separate from another plugin’s ArrayType, whichever registers first', function(bool $videoPickerFirst) {
    Craft::$app->getGql()->flushCaches();

    try {
        if ($videoPickerFirst) {
            $videoPicker = ArrayType::getType();
            $other = GraphqlThumbnailsOtherArrayType::getType();
        } else {
            $other = GraphqlThumbnailsOtherArrayType::getType();
            $videoPicker = ArrayType::getType();
        }

        expect($videoPicker)->toBeInstanceOf(ArrayType::class)
            ->and($other)->toBeInstanceOf(GraphqlThumbnailsOtherArrayType::class);
        // Lazy schemas look each type up by its own name, so that name must be the one it's registered under.
        expect($videoPicker->name)->toBe(ArrayType::getName())
            ->and(TypeLoader::loadType($videoPicker->name))->toBe($videoPicker)
            ->and(TypeLoader::loadType($other->name))->toBe($other)
            ->and($videoPicker->serialize([['url' => 'https://media.example.com/a.jpg']]))->toBe([['url' => 'https://media.example.com/a.jpg']]);
    } finally {
        Craft::$app->getGql()->flushCaches();
    }
})->with([
    'Video Picker first' => [true],
    'other plugin first' => [false],
]);
