<?php

declare(strict_types=1);

use verbb\videopicker\models\Video;
use verbb\videopicker\sources\Wistia;

/**
 * Stubs Wistia's v1 Medias List, which has no free-text filter. Unknown query keys are
 * ignored and the same page comes back.
 */
function wistiaSearchSource(): Wistia
{
    return new class(['handle' => 'wistiaSearch' . bin2hex(random_bytes(4))]) extends Wistia {
        public array $queries = [];

        public function isConfigured(): bool { return true; }
        public function isConnected(): bool { return true; }

        public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
        {
            if ($uri === 'account.json') {
                return ['name' => 'Fixture account'];
            }

            if ($uri !== 'medias.json') {
                return [];
            }

            $this->queries[] = $options['query'] ?? [];

            return [
                ['hashed_id' => 'tour000001', 'type' => 'Video', 'name' => 'Product tour', 'duration' => 61.0],
                ['hashed_id' => 'webi000001', 'type' => 'Video', 'name' => 'Q3 webinar', 'duration' => 1800.0],
                ['hashed_id' => 'tour000002', 'type' => 'Video', 'name' => 'Équipe tour', 'duration' => 90.0],
            ];
        }
    };
}

it('filters Wistia search results by title', function(string $search, array $expected) {
    $source = wistiaSearchSource();
    $source->clearLocalCache();
    $result = $source->getVideos('search', ['q' => $search]);

    expect(array_map(fn(Video $video) => $video->title, $result['videos']))->toBe($expected)
        ->and($source->queries)->toHaveCount(1)
        ->and($source->queries[0])->not->toHaveKeys(['search', 'q']);
})->with([
    'title word' => ['tour', ['Product tour', 'Équipe tour']],
    'other case' => ['WEBINAR', ['Q3 webinar']],
    'non-ASCII case' => ['équipe', ['Équipe tour']],
    'no match' => ['zzz-no-match', []],
]);

it('keeps paging through Wistia media when a search filters the page', function() {
    $source = wistiaSearchSource();
    $source->clearLocalCache();
    $result = $source->getVideos('search', ['q' => 'webinar'], 3);

    // The page was full before filtering, so later pages may still hold matches.
    expect($result['videos'])->toHaveCount(1)
        ->and($result['nextPage'])->toBe(2);
});

it('lists Wistia media unfiltered for an empty search', function() {
    $source = wistiaSearchSource();
    $source->clearLocalCache();
    $result = $source->getVideos('search', ['q' => '  ']);

    expect($result['videos'])->toHaveCount(3);
});
