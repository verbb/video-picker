<?php

declare(strict_types=1);

use Tests\Support\CpRequestContext;
use Tests\Support\NonAdminUser;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\SourceInterface;
use verbb\videopicker\controllers\SourcesController;
use verbb\videopicker\models\Video;
use verbb\videopicker\sources\MissingSource;
use verbb\videopicker\sources\Wistia;

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

const MISSING_SOURCE_TYPE = 'modules\\sitemodule\\GoneSource';

// A custom source type whose module no longer registers it.
class MissingSourceEditTestUnregistered extends Wistia
{
    public static function displayName(): string
    {
        return 'Unregistered provider';
    }

    public function getSettingsHtml(): ?string
    {
        return '<p>Unregistered provider settings</p>';
    }
}

/** Save a source row as an earlier deploy left it, with a token and a saved video. */
function missingSourceFixture(string $type, bool $enabled, mixed $fields = '*'): SourceInterface
{
    $handle = 'missingFixture' . bin2hex(random_bytes(4));

    Db::insert('{{%video_picker_sources}}', [
        'name' => $handle,
        'handle' => $handle,
        'enabled' => $enabled,
        'type' => $type,
        'settings' => Json::encode(['apiKey' => 'abc123', 'fields' => $fields]),
        'sortOrder' => 99,
        'uid' => StringHelper::UUID(),
    ]);
    missingSourceReload();
    $source = VideoPicker::$plugin->getSources()->getSourceByHandle($handle);

    Db::insert('{{%auth_oauth_tokens}}', [
        'ownerHandle' => 'video-picker',
        'providerType' => $type,
        'tokenType' => 'oauth2',
        'reference' => (string)$source->id,
        'accessToken' => 'fixture-token',
    ]);
    $url = "https://videos.example.test/$handle";
    Db::insert('{{%video_picker_videos}}', [
        'videoId' => $handle,
        'videoUrl' => $url,
        'data' => Json::encode(new Video(['id' => $handle, 'url' => $url, 'sourceHandle' => $handle])),
        'dataVersion' => 1,
        'status' => 'ok',
    ]);

    return $source;
}

function missingSourceReload(): void
{
    $sources = VideoPicker::$plugin->getSources();
    (new ReflectionProperty($sources, '_sources'))->setValue($sources, null);
}

function missingSourceCleanUp(SourceInterface $source): void
{
    Db::delete('{{%auth_oauth_tokens}}', ['ownerHandle' => 'video-picker', 'reference' => (string)$source->id]);
    Db::delete('{{%video_picker_videos}}', ['videoId' => $source->handle]);
    Db::delete('{{%video_picker_sources}}', ['id' => $source->id]);
    missingSourceReload();
}

/** What the source has in the database. */
function missingSourceStored(SourceInterface $source): array
{
    $row = (new Query())->from('{{%video_picker_sources}}')->where(['id' => $source->id])->one();
    $video = (new Query())->select('data')->from('{{%video_picker_videos}}')->where(['videoId' => $source->handle])->scalar();
    $settings = Json::decode($row['settings']);
    ksort($settings);

    return [
        'name' => $row['name'],
        'type' => $row['type'],
        'settings' => $settings,
        'tokens' => (int)(new Query())->from('{{%auth_oauth_tokens}}')->where(['ownerHandle' => 'video-picker', 'reference' => (string)$source->id])->count(),
        'videoSource' => Json::decode($video)['sourceHandle'],
    ];
}

/** The provider the edit page's Provider select posts, which is the first option when none is selected. */
function missingSourceEditType(SourceInterface $source): string
{
    CpRequestContext::activate("video-picker/sources/$source->handle", 'GET');
    Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
    $controller = new SourcesController('sources', VideoPicker::$plugin);
    $variables = $controller->actionEdit($source->handle)->getBehavior(TemplateResponseBehavior::NAME)->variables;

    // The full page needs a session, which console tests don't have, so render just the sidebar, with the macros its
    // template imports at the top. The date meta needs a web user, so leave it out.
    $variables['source'] = clone $variables['source'];
    $variables['source']->id = null;
    $twig = Craft::$app->getView()->getTwig();
    $page = $twig->load('video-picker/sources/_edit');
    (new ReflectionProperty($page->unwrap(), 'macros'))->setValue($page->unwrap(), [
        'forms' => $twig->load('_includes/forms')->unwrap(),
        "\u{035C}macros" => $twig->load('verbb-base/_macros')->unwrap(),
    ]);
    $document = new DOMDocument();
    @$document->loadHTML($page->renderBlock('details', $variables + ['canManageSourceCredentials' => false]));
    $xpath = new DOMXPath($document);
    $options = '//select[@name="type"]/option';

    return ($xpath->query($options . '[@selected]')->item(0) ?? $xpath->query($options)->item(0))->getAttribute('value');
}

function missingSourcePost(SourceInterface $source, string $type, array $params): array
{
    CpRequestContext::activate('actions/video-picker/sources/save');
    $request = Craft::$app->getRequest();
    $request->getHeaders()->set('Accept', 'application/json');
    $request->setBodyParams($params + [
        'sourceId' => $source->id,
        'type' => $type,
        'name' => $source->name,
        'handle' => $source->handle,
        'enabled' => $source->enabled,
        'fields' => $source->fields,
    ]);

    return (new SourcesController('sources', VideoPicker::$plugin))->actionSave()->data;
}

dataset('missing source managers', [
    'credential manager' => [['videoPicker-sources', VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION]],
    'delegated manager' => [['videoPicker-sources']],
]);

it('keeps a missing provider, its settings, token and videos when the source is saved', function(array $permissions, bool $enabled) {
    $source = missingSourceFixture(MISSING_SOURCE_TYPE, $enabled);
    NonAdminUser::loginWithPermissions($permissions);

    try {
        expect($source)->toBeInstanceOf(MissingSource::class);
        $data = missingSourcePost($source, missingSourceEditType($source), ['name' => "Renamed $source->handle"]);

        expect($data['errors'] ?? [])->toBe([])
            ->and(missingSourceStored($source))->toBe([
                'name' => "Renamed $source->handle",
                'type' => MISSING_SOURCE_TYPE,
                'settings' => ['apiKey' => 'abc123', 'fields' => '*'],
                'tokens' => 1,
                'videoSource' => $source->handle,
            ])
            // The form doesn't show the stored settings, so the response can't either.
            ->and(Json::encode($data))->not->toContain('abc123');
    } finally {
        missingSourceCleanUp($source);
    }
})->with('missing source managers')->with(['enabled' => true, 'disabled' => false]);

it('shows and saves the Available Fields of a missing source', function() {
    $source = missingSourceFixture(MISSING_SOURCE_TYPE, false, ['field-a', 'field-b']);
    NonAdminUser::loginWithPermissions(['videoPicker-sources']);

    try {
        expect($source->fields)->toBe(['field-a', 'field-b']);
        missingSourcePost($source, MISSING_SOURCE_TYPE, ['fields' => ['field-a']]);

        expect(missingSourceStored($source))
            ->type->toBe(MISSING_SOURCE_TYPE)
            ->settings->toBe(['apiKey' => 'abc123', 'fields' => ['field-a']]);
    } finally {
        missingSourceCleanUp($source);
    }
});

it('says why a missing source can’t show its settings', function() {
    $source = missingSourceFixture(MISSING_SOURCE_TYPE, false);
    NonAdminUser::loginWithPermissions(['videoPicker-sources']);
    Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);

    try {
        expect($source->getSettingsHtml())->toContain('Unable to find component class')
            ->and($source->getSettingsHtml())->not->toContain('abc123');
    } finally {
        missingSourceCleanUp($source);
    }
});

// Saving a missing source could store the stand-in as the provider, with or without the provider it stood in for.
dataset('sources stored as missing', [
    'provider unknown' => [['fields' => '*']],
    'provider in the settings' => [['errorMessage' => 'Gone', 'expectedType' => MISSING_SOURCE_TYPE, 'fields' => '*', 'settings' => ['apiKey' => 'abc123']]],
]);

function missingSourceStoredAsMissing(array $settings): SourceInterface
{
    $source = missingSourceFixture(MISSING_SOURCE_TYPE, false);
    Db::update('{{%video_picker_sources}}', ['type' => MissingSource::class, 'settings' => Json::encode($settings)], ['id' => $source->id]);
    missingSourceReload();

    return VideoPicker::$plugin->getSources()->getSourceByHandle($source->handle);
}

it('opens the edit page of a source stored as a missing source', function(array $settings) {
    $source = missingSourceStoredAsMissing($settings);
    NonAdminUser::loginWithPermissions(['videoPicker-sources', VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION]);

    try {
        expect(missingSourceEditType($source))->not->toBeEmpty();
    } finally {
        missingSourceCleanUp($source);
    }
})->with('sources stored as missing');

it('keeps a source stored as a missing source when it’s saved', function(array $permissions, array $settings) {
    $source = missingSourceStoredAsMissing($settings);
    NonAdminUser::loginWithPermissions($permissions);

    try {
        $data = missingSourcePost($source, missingSourceEditType($source), ['name' => "Renamed $source->handle"]);

        expect($data['errors'] ?? [])->toBe([])
            ->and(missingSourceStored($source))->toBe([
                'name' => "Renamed $source->handle",
                'type' => MissingSource::class,
                'settings' => $settings,
                'tokens' => 1,
                'videoSource' => $source->handle,
            ]);
        expect($source->getSettingsHtml())->not->toContain('abc123');
    } finally {
        missingSourceCleanUp($source);
    }
})->with('missing source managers')->with('sources stored as missing');

it('keeps the provider and settings when its class goes missing while the edit page is open', function(array $permissions) {
    $source = missingSourceFixture(MISSING_SOURCE_TYPE, false);
    NonAdminUser::loginWithPermissions($permissions);

    try {
        // The page was opened while the class still loaded, so it posts the provider's settings.
        missingSourcePost($source, MISSING_SOURCE_TYPE, ['types' => [MISSING_SOURCE_TYPE => ['apiKey' => 'abc123']]]);

        expect(missingSourceStored($source))
            ->type->toBe(MISSING_SOURCE_TYPE)
            ->settings->toBe(['apiKey' => 'abc123', 'fields' => '*']);
    } finally {
        missingSourceCleanUp($source);
    }
})->with('missing source managers');

it('still lets a credential manager choose another provider for a missing source', function() {
    $source = missingSourceFixture(MISSING_SOURCE_TYPE, false);
    NonAdminUser::loginWithPermissions(['videoPicker-sources', VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION]);

    try {
        missingSourcePost($source, Wistia::class, ['types' => [Wistia::class => ['accessToken' => 'new-token']]]);

        expect(missingSourceStored($source))
            ->type->toBe(Wistia::class)
            ->settings->toBe(['accessToken' => 'new-token', 'fields' => '*'])
            ->tokens->toBe(0)
            ->videoSource->toBeNull();
    } finally {
        missingSourceCleanUp($source);
    }
});

it('doesn’t let a delegated manager choose another provider for a missing source', function() {
    $source = missingSourceFixture(MISSING_SOURCE_TYPE, false);
    NonAdminUser::loginWithPermissions(['videoPicker-sources']);
    $before = missingSourceStored($source);

    try {
        $data = missingSourcePost($source, Wistia::class, ['name' => 'Refused rename']);

        expect($data['errors'])->toHaveKey('type')
            ->and(missingSourceStored($source))->toBe($before);
    } finally {
        missingSourceCleanUp($source);
    }
});

it('selects the provider of a source whose type is no longer registered', function() {
    $source = missingSourceFixture(MISSING_SOURCE_TYPE, false);
    Db::update('{{%video_picker_sources}}', ['type' => MissingSourceEditTestUnregistered::class, 'settings' => '{"fields":"*"}'], ['id' => $source->id]);
    missingSourceReload();
    NonAdminUser::loginWithPermissions(['videoPicker-sources', VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION]);

    try {
        expect(missingSourceEditType($source))->toBe(MissingSourceEditTestUnregistered::class);
    } finally {
        missingSourceCleanUp($source);
    }
});
