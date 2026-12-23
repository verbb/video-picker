<?php
namespace verbb\videopicker\sources;

use verbb\videopicker\base\Source;

use Craft;
use craft\base\MissingComponentInterface;
use craft\base\MissingComponentTrait;

class MissingSource extends Source implements MissingComponentInterface
{
    // Traits
    // =========================================================================

    use MissingComponentTrait;


    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('video-picker', 'Missing Source');
    }


    // Properties
    // =========================================================================

    public static string $providerHandle = 'missingSource';


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        // A source stored as a missing source has no record of the provider it stood in for.
        $this->expectedType ??= static::class;
    }

    public function getSettingsHtml(): ?string
    {
        return $this->getPlaceholderHtml();
    }
}
