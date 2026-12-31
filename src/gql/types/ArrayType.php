<?php
namespace verbb\videopicker\gql\types;

use craft\gql\GqlEntityRegistry;

use GraphQL\Type\Definition\ScalarType;
use GraphQL\Language\AST\Node;

/**
 * Returns video thumbnails as structured data.
 * It's named `VideoPickerArrayType` in the schema, so it can't clash with another plugin's `ArrayType` scalar.
 */
class ArrayType extends ScalarType
{
    // Static Methods
    // =========================================================================

    public static function getType()
    {
        return GqlEntityRegistry::getOrCreate(self::getName(), fn() => new self(['name' => self::getName()]));
    }

    public static function getName(): string
    {
        return 'VideoPickerArrayType';
    }


    // Public Methods
    // =========================================================================

    public function serialize($value)
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_object($value) && method_exists($value, 'toArray')) {
            return $value->toArray();
        }

        return null;
    }

    public function parseValue($value)
    {
        return $value;
    }

    public function parseLiteral($valueNode, ?array $variables = null)
    {
        return $valueNode;
    }
}
