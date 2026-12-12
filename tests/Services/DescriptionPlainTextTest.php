<?php

declare(strict_types=1);

use verbb\videopicker\sources\SproutVideo;
use verbb\videopicker\sources\Wistia;

/**
 * A Wistia or Sprout Video source whose video lookup returns the given HTML description.
 */
function descriptionSource(string $provider, string $description): Wistia|SproutVideo
{
    $handle = 'description' . bin2hex(random_bytes(4));

    if ($provider === 'wistia') {
        $source = new class(['handle' => $handle]) extends Wistia {
            public string $description = '';

            public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
            {
                if ($uri === 'account.json') {
                    return ['name' => 'Fixture account'];
                }

                return ['hashed_id' => 'abc1234567', 'name' => 'Demo', 'type' => 'Video', 'description' => $this->description];
            }
        };
    } else {
        $source = new class(['handle' => $handle]) extends SproutVideo {
            public string $description = '';

            public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
            {
                if (str_starts_with($uri, 'videos/')) {
                    return ['id' => 'd39fd4b51e1ae3c1', 'title' => 'Demo', 'privacy' => 2, 'description' => $this->description];
                }

                return [];
            }
        };
    }

    $source->description = $description;
    $source->clearLocalCache();

    return $source;
}

it('keeps words apart across block tags in HTML descriptions', function(string $provider, string $html, ?string $expected) {
    $id = $provider === 'wistia' ? 'abc1234567' : 'd39fd4b51e1ae3c1';

    expect(descriptionSource($provider, $html)->getVideoById($id)->description)->toBe($expected);
})->with(['wistia', 'sprout'])->with([
    'paragraphs' => ['<p>First paragraph.</p><p>Second paragraph.</p>', 'First paragraph. Second paragraph.'],
    'line break' => ['<p>Line one<br>Line two<br/>Line three<br />Line four</p>', 'Line one Line two Line three Line four'],
    'list items' => ['<ul><li>Intro</li><li>Demo</li></ul><ol><li>One</li><li>Two</li></ol>', 'Intro Demo One Two'],
    'headings and divs' => ['<h2>Title</h2><div>Body</div><blockquote>Quote</blockquote>', 'Title Body Quote'],
    'inline tags stay joined' => ['<p>A <strong>bold</strong> claim, un<em>believ</em>able and <a href="https://example.com/">linked</a>.</p>', 'A bold claim, unbelievable and linked.'],
    'newlines between blocks' => ["<p>One</p>\n<p>Two</p>", 'One Two'],
    'entities' => ['<p>Fish &amp; chips</p><p>&quot;Quoted&quot;</p>', 'Fish & chips "Quoted"'],
    'plain text' => ["Line one\nLine two", 'Line one Line two'],
    'only tags' => ['<p><br></p>', null],
    'quoted attribute with >' => ['<p title="a>b">Text</p><p>Two</p>', 'Text Two'],
    'single-quoted attribute with >' => ["<p data-x='1>2'>Text</p><div class=\"x\">More</div>", 'Text More'],
]);
