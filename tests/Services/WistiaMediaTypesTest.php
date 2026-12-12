<?php

declare(strict_types=1);

use verbb\videopicker\sources\Wistia;

function wistiaMediaTypesSource(): Wistia
{
    return new class(['handle' => 'wistia']) extends Wistia {
        public array $queries = [];

        public static function medias(): array
        {
            return [
                ['hashed_id' => 'vid0000001', 'type' => 'Video', 'name' => 'Promo', 'duration' => 61.2],
                ['hashed_id' => 'img0000001', 'type' => 'Image', 'name' => 'Logo.png'],
                ['hashed_id' => 'pdf0000001', 'type' => 'PdfDocument', 'name' => 'Brochure.pdf'],
                ['hashed_id' => 'doc0000001', 'type' => 'MicrosoftOfficeDocument', 'name' => 'Notes.docx'],
                ['hashed_id' => 'aud0000001', 'type' => 'Audio', 'name' => 'Podcast.mp3', 'duration' => 1800.0],
                ['hashed_id' => 'old0000001', 'name' => 'No type'],
            ];
        }

        public function cachedRequest(string $method = 'GET', string $uri = '', array $options = [])
        {
            if (preg_match('#^medias/(\w+)\.json$#', $uri, $matches)) {
                foreach (self::medias() as $media) {
                    if ($media['hashed_id'] === $matches[1]) {
                        return $media;
                    }
                }

                return [];
            }

            $this->queries[] = $options['query'] ?? [];

            return ($options['query']['page'] ?? 1) === 1 ? self::medias() : [];
        }
    };
}

it('lists only playable Wistia media in the explorer', function() {
    $source = wistiaMediaTypesSource();

    // Every fixture title contains "o", so the search keeps all media whether or not it also filters by title.
    foreach (['medias' => [], 'search' => ['q' => 'o'], 'project' => ['id' => 123]] as $method => $options) {
        $response = $source->getVideos($method, $options, 6);

        expect(array_map(fn($video) => $video->id, $response['videos']))->toBe(['vid0000001', 'aud0000001', 'old0000001']);

        // Skipped media still count towards a full page, so they can't hide later pages.
        expect($response['nextPage'])->toBe(2);
    }
});

it('rejects non-playable Wistia media selected by URL', function() {
    $source = wistiaMediaTypesSource();

    expect($source->getVideoById('vid0000001')?->title)->toBe('Promo')
        ->and($source->getVideoById('aud0000001')?->title)->toBe('Podcast.mp3')
        ->and($source->getVideoById('old0000001')?->title)->toBe('No type')
        ->and($source->getVideoById('img0000001'))->toBeNull()
        ->and($source->getVideoById('pdf0000001'))->toBeNull()
        ->and($source->getVideoById('doc0000001'))->toBeNull();
});
