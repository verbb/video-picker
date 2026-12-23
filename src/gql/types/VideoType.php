<?php
namespace verbb\videopicker\gql\types;

use verbb\videopicker\models\Video;

use Craft;
use craft\gql\base\ObjectType;

use DateTime;
use DateTimeZone;

use GraphQL\Type\Definition\ResolveInfo;

/**
 * The object type for a Video Picker field's video. Each field has its own, named from its handle.
 * Craft only applies directives such as `@formatDateTime` to types that extend its own `ObjectType`, and only to fields
 * without a `resolve` function, so any value that needs more than a property goes in `resolve()`.
 */
class VideoType extends ObjectType
{
    // Protected Methods
    // =========================================================================

    protected function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        /** @var Video $source */
        return match ($resolveInfo->fieldName) {
            'date' => $this->_getDate($source),
            'embedHtml' => $source->getEmbedHtml(),
            'embedUrl' => $source->getEmbedUrl(),
            default => $source->{$resolveInfo->fieldName},
        };
    }


    // Private Methods
    // =========================================================================

    private function _getDate(Video $video): ?DateTime
    {
        if (!$video->date) {
            return null;
        }

        // A saved video's date is in the site's time zone, but one just fetched has the provider's, often as `Z` or an
        // offset. `@formatDateTime` can't use those, and the same video would show a different day once it's saved.
        return (clone $video->date)->setTimezone(new DateTimeZone(Craft::$app->getTimeZone()));
    }
}
