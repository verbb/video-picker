<?php

declare(strict_types=1);

use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Video;

it('sorts titles alphabetically with accented and non-Latin initials', function(array $titles, array $expected) {
    $field = new VideoPickerField(['name' => 'Title sort', 'handle' => 'titleSort', 'videoSort' => 'titleAsc']);
    $videos = array_map(fn(string $title) => new Video(['title' => $title, 'url' => 'https://example.test/' . md5($title)]), $titles);
    $sorted = array_map(fn(Video $video) => $video->title, $field->applyExplorerVideoPolicy($videos));

    expect($sorted)->toBe($expected);
})->with([
    'accented Latin' => [
        ['Zebra crossing', 'Über uns', 'apple harvest', 'Éclair recipe', 'Österreich tour', 'banana', 'Ärger', 'Mountain'],
        ['apple harvest', 'Ärger', 'banana', 'Éclair recipe', 'Mountain', 'Österreich tour', 'Über uns', 'Zebra crossing'],
    ],
    'Cyrillic with mixed case' => [
        ['яблоко', 'Борщ', 'арбуз', 'Вода', 'Ёлка', 'груша'],
        ['арбуз', 'Борщ', 'Вода', 'груша', 'Ёлка', 'яблоко'],
    ],
]);
