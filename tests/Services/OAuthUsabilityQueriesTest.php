<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use verbb\auth\Auth;
use verbb\auth\models\Token;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;
use verbb\videopicker\services\Sources;
use verbb\videopicker\services\Videos;
use verbb\videopicker\sources\Vimeo;
use verbb\videopicker\sources\YouTube;

// Only request() is stubbed, so connection checks use the real token lookup.
class UsabilityQueriesVimeo extends Vimeo
{
    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        throw new RuntimeException('Provider requests are not expected.');
    }
}

class UsabilityQueriesYouTube extends YouTube
{
    public function request(string $method = 'GET', string $uri = '', array $options = [])
    {
        throw new RuntimeException('Provider requests are not expected.');
    }
}

function usabilityQueriesToken(object $source): Token
{
    $token = new Token([
        'ownerHandle' => 'video-picker', 'reference' => (string)$source->id, 'providerType' => get_class($source),
        'tokenType' => 'oauth2', 'accessToken' => 'fixture',
    ]);
    expect(Auth::getInstance()->getTokens()->saveToken($token))->toBeTrue();

    return $token;
}

function usabilityQueriesCount(callable $callback): int
{
    Craft::$app->getDb()->enableProfiling = true;
    Yii::getLogger()->flushInterval = 0;
    Yii::getLogger()->messages = [];
    $callback();

    $rows = Yii::getLogger()->getProfiling(['yii\db\Command::query']);

    return count(array_filter($rows, static fn(array $row) => str_contains($row['info'], 'auth_oauth_tokens')));
}

function usabilityQueriesHandles(VideoPickerField $field): array
{
    return array_map(static fn($source) => $source->handle, VideoPicker::$plugin->getSources()->getSourcesForField($field));
}

it('looks up each OAuth source token once per request, however many videos load', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Usability queries', 'handle' => 'usabilityQueries' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $vimeo = new UsabilityQueriesVimeo(['name' => 'Usability V ' . $suffix, 'handle' => 'usabilityV' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => '*']);
    $youtube = new UsabilityQueriesYouTube(['name' => 'Usability Y ' . $suffix, 'handle' => 'usabilityY' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => '*']);
    $sources = VideoPicker::$plugin->getSources();
    $urls = [];

    try {
        foreach ([$vimeo, $youtube] as $source) {
            expect($sources->saveSource($source))->toBeTrue();
            usabilityQueriesToken($source);
        }

        // Fresh public snapshots, so values load without provider requests.
        for ($i = 0; $i < 10; $i++) {
            $id = (string)(7100000000 + $i);
            $urls[] = $url = 'https://vimeo.com/' . $id;
            $record = new VideoRecord();
            $record->setAttributes([
                'videoId' => $id, 'videoUrl' => $url, 'dataVersion' => 1, 'status' => Videos::CACHE_OK,
                'data' => (new Video(['id' => $id, 'url' => $url, 'sourceHandle' => $vimeo->handle, 'title' => 'Video ' . $i]))->serializeData(),
                'fetchedAt' => new DateTime(), 'expiresAt' => new DateTime('+7 days'),
            ], false);
            expect($record->save(false))->toBeTrue();
        }

        // A fresh request loads every value through new services.
        VideoPicker::$plugin->set('sources', Sources::class);
        $videos = new Videos();
        $titles = [];
        $tokenQueries = usabilityQueriesCount(function() use ($videos, $urls, $field, &$titles) {
            foreach ($urls as $url) {
                $titles[] = $videos->getVideoByUrl($url, false, $field)?->title;
            }
        });

        expect(array_filter($titles))->toHaveCount(10)
            ->and($tokenQueries)->toBe(2);
    } finally {
        foreach ([$vimeo, $youtube] as $source) {
            if ($source->id) {
                VideoPicker::$plugin->getSources()->deleteSource($source);
            }
        }

        VideoRecord::deleteAll(['videoUrl' => $urls]);
        Craft::$app->getFields()->deleteField($field);
        VideoPicker::$plugin->set('sources', Sources::class);
    }
});

it('notices OAuth sources connecting and disconnecting within a request', function() {
    AdminUser::login();
    $suffix = bin2hex(random_bytes(4));
    $field = new VideoPickerField(['name' => 'Usability changes', 'handle' => 'usabilityChanges' . $suffix]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $source = new UsabilityQueriesVimeo(['name' => 'Usability C ' . $suffix, 'handle' => 'usabilityC' . $suffix, 'enabled' => true, 'clientId' => 'fixture', 'clientSecret' => 'fixture', 'fields' => [$field->uid]]);
    $tokens = Auth::getInstance()->getTokens();

    try {
        VideoPicker::$plugin->set('sources', Sources::class);
        expect(VideoPicker::$plugin->getSources()->saveSource($source))->toBeTrue()
            ->and(usabilityQueriesHandles($field))->toBe([]);

        // Connecting, as the OAuth callback does.
        usabilityQueriesToken($source);
        expect(usabilityQueriesHandles($field))->toBe([$source->handle]);

        // Disconnecting, as the Disconnect action does.
        $tokens->deleteTokenByOwnerReference('video-picker', (string)$source->id);
        expect(usabilityQueriesHandles($field))->toBe([]);

        // Reconnecting with upsertToken, then clearing credentials on save.
        $token = new Token([
            'ownerHandle' => 'video-picker', 'reference' => (string)$source->id, 'providerType' => get_class($source),
            'tokenType' => 'oauth2', 'accessToken' => 'fixture',
        ]);
        expect($tokens->upsertToken($token))->toBeTrue()
            ->and(usabilityQueriesHandles($field))->toBe([$source->handle]);

        $source->clientSecret = '';
        expect(VideoPicker::$plugin->getSources()->saveSource($source, false))->toBeTrue()
            ->and(usabilityQueriesHandles($field))->toBe([]);
    } finally {
        if ($source->id) {
            VideoPicker::$plugin->getSources()->deleteSource($source);
        }

        Craft::$app->getFields()->deleteField($field);
        VideoPicker::$plugin->set('sources', Sources::class);
    }
});
