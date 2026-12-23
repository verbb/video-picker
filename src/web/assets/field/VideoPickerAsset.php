<?php
namespace verbb\videopicker\web\assets\field;

use craft\web\AssetBundle;
use craft\web\View;
use craft\web\assets\cp\CpAsset;

use verbb\base\web\assets\cp\CpAsset as VerbbCpAsset;

class VideoPickerAsset extends AssetBundle
{
    // Public Methods
    // =========================================================================

    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist/';

        $this->depends = [
            VerbbCpAsset::class,
            CpAsset::class,
        ];

        parent::init();
    }

    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);

        // Register these with the scripts, not in the field's template. Craft throws away any JavaScript a read-only field
        // registers, such as on a revision, but keeps its asset bundles.
        if ($view instanceof View) {
            $view->registerTranslations('video-picker', [
                'No matching videos',
                'Nothing on {source} matches “{query}”. Try other words, or clear the search to browse.',
                'Clear search',
                'No videos here yet',
                '{collection} on {source} has no videos this field can use.',
                '{source} has no videos this field can use.',
                'None of the videos loaded so far match “{query}”. Load more to keep looking.',
                'None of the videos loaded so far can be used in this field. Load more to keep looking.',
                '{num, number} {num, plural, =1{year} other{years}} ago',
                '{num, number} {num, plural, =1{month} other{months}} ago',
                '{num, number} {num, plural, =1{day} other{days}} ago',
                '{num, number} {num, plural, =1{hour} other{hours}} ago',
                '{num, number} {num, plural, =1{minute} other{minutes}} ago',
                '{num, number} {num, plural, =1{second} other{seconds}} ago',
                'just now',
                'Search {source} videos…',
                'Load More',
                'Refresh',
                'Select',
                'Enter a video URL',
                'Browse videos…',
                'Browse videos to select…',
                'Use the selected video (or press Enter on a selected card)',
                'No collections are available for this source. Configure the source or choose another provider.',
                '{count, number} {count, plural, =1{video} other{videos}} loaded.',
                '{added, number} more {added, plural, =1{video} other{videos}} loaded. {total, number} total.',
                '{num} play',
                '{num} plays',
                '{num}K plays',
                '{num}M plays',
                '{num}B plays',
                'Duration {duration}',
                'Video thumbnail',
                'Private',
                'Selected',
                'Source',
                'Open video',
                'Open on {provider}',
                '{label} (opens in a new tab)',
                'Metadata may be out of date. Showing the last saved snapshot.',
                'This video may be unavailable. Showing the last saved metadata.',
                'Remove',
                'Videos',
                'Video',
                'Play preview',
                'Video preview',
                'Video found: {title}',
                'Loading…',
                'Loading sources…',
                'Loading videos…',
                'Loading more videos…',
            ]);
        }
    }
}
