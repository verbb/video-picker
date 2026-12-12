<?php

declare(strict_types=1);

use verbb\videopicker\sources\Dailymotion;
use verbb\videopicker\sources\SproutVideo;

class TitleSearchSprout extends SproutVideo
{
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        return $uri === 'videos' ? ['total' => 3, 'videos' => [
            ['id' => 'a1', 'title' => 'Été en Provence'],
            ['id' => 'b2', 'title' => 'Summer'],
            ['id' => 'c3', 'title' => 'Über uns'],
        ]] : [];
    }
}

class TitleSearchDailymotion extends Dailymotion
{
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        if ($uri === 'me') {
            return ['profiles' => [['profile_id' => 'xprofile', 'name' => 'Fixture']]];
        }

        return str_starts_with($uri, 'profiles/') ? ['data' => [
            ['video_id' => 'x1', 'title' => 'Été en Provence'],
            ['video_id' => 'x2', 'title' => 'Summer'],
            ['video_id' => 'x3', 'title' => 'Über uns'],
        ], 'pagination' => []] : [];
    }
}

it('ignores case for accented letters when searching titles', function(string $sourceClass, string $search, array $expected) {
    // Neither provider can search by keyword, so the source filters the fetched page by title.
    $source = new $sourceClass(['handle' => 'titleSearch' . bin2hex(random_bytes(4)), 'apiKey' => 'fixture']);
    $result = $source->getVideos('search', ['q' => $search]);

    expect(array_column($result['videos'], 'title'))->toBe($expected);
})->with([
    'Sprout Video, lowercase accent' => [TitleSearchSprout::class, 'été', ['Été en Provence']],
    'Sprout Video, uppercase accent' => [TitleSearchSprout::class, 'ÉTÉ', ['Été en Provence']],
    'Sprout Video, umlaut' => [TitleSearchSprout::class, 'über', ['Über uns']],
    'Sprout Video, ASCII' => [TitleSearchSprout::class, 'SUMMER', ['Summer']],
    'Dailymotion, lowercase accent' => [TitleSearchDailymotion::class, 'été', ['Été en Provence']],
    'Dailymotion, umlaut' => [TitleSearchDailymotion::class, 'über', ['Über uns']],
    'Dailymotion, ASCII' => [TitleSearchDailymotion::class, 'summer', ['Summer']],
]);
