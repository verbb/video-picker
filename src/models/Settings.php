<?php
namespace verbb\videopicker\models;

use craft\base\Model;

class Settings extends Model
{
    // Static Methods
    // =========================================================================

    private static function _normalizeDomainList(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        if (is_string($value)) {
            $value = preg_split('/[\r\n,]+/', $value) ?: [];
        }

        if (!is_array($value)) {
            return [];
        }

        $domains = [];

        foreach ($value as $row) {
            if (is_string($row)) {
                $domain = trim($row);
            } elseif (is_array($row)) {
                $domain = trim((string)($row['domain'] ?? $row[0] ?? ''));
            } else {
                continue;
            }

            // CP/docs: host only — strip accidental scheme / www.
            $domain = preg_replace('#^https?://#i', '', $domain) ?? $domain;
            $domain = preg_replace('#^www\.#i', '', $domain) ?? $domain;
            $domain = strtolower(rtrim($domain, '/.'));

            if ($domain === '') {
                continue;
            }

            $domains[] = $domain;
        }

        return array_values(array_unique($domains));
    }


    // Properties
    // =========================================================================

    public string $pluginName = 'Video Picker';
    public bool $hasCpSection = true;
    public int $videosPerPage = 12;

    /** Application-cache TTL (seconds) for provider API responses. */
    public int $providerCacheDuration = 3600;

    /** Shorter TTL for search / high-cardinality provider requests. */
    public int $providerSearchCacheDuration = 900;

    /** Application-cache TTL for Twig generic embed crawls. */
    public int $embedCacheDuration = 3600;

    /**
     * Short TTL for failed Twig embed crawls (seconds). Default 60.
     * Set to 0 to disable negative caching (retry every request).
     */
    public int $embedErrorCacheDuration = 60;

    /**
     * Selected-video DB cache TTL (seconds). Minimum 3600 (1 hour); default 7 days.
     * An expired row is refreshed by the next read, which waits for it and falls back to the saved copy if it fails.
     */
    public int $videoCacheDuration = 604800;

    public bool $resolveHiResEmbedImage = false;

    /** @deprecated It has no effect, as Embed 4 has no minimum image size options. */
    public array $embedClientConfig = [];

    public array $embedClientSettings = [];
    public array $embedHeaders = [];
    public array $embedDetectorsSettings = [];

    /** Host allowlist for Twig embed helpers; empty means any public host. */
    public array $embedAllowedDomains = [];

    private ?array $_validateOnly = null;


    // Public Methods
    // =========================================================================

    /**
     * Limit `validate()` to these settings when it isn't given any, or pass null to check them all again.
     *
     * @internal
     */
    public function validateOnly(?array $attributes): void
    {
        $this->_validateOnly = $attributes;
    }

    public function validate($attributeNames = null, $clearErrors = true): bool
    {
        return parent::validate($attributeNames ?? $this->_validateOnly, $clearErrors);
    }

    public function setAttributes($values, $safeOnly = true): void
    {
        if (array_key_exists('embedAllowedDomains', $values)) {
            $values['embedAllowedDomains'] = self::_normalizeDomainList($values['embedAllowedDomains']);
        }

        parent::setAttributes($values, $safeOnly);
    }

    /** Editable-table rows for the CP settings form. */
    public function getEmbedAllowedDomainRows(): array
    {
        return array_map(
            static fn(string $domain): array => ['domain' => $domain],
            $this->embedAllowedDomains,
        );
    }

    public function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['pluginName'], 'trim'];
        $rules[] = [['pluginName', 'videosPerPage'], 'required'];
        $rules[] = [['videosPerPage'], 'number', 'integerOnly' => true, 'min' => 1, 'max' => 50];
        $rules[] = [[
            'providerCacheDuration',
            'providerSearchCacheDuration',
            'embedCacheDuration',
        ], 'number', 'integerOnly' => true, 'min' => 60];
        $rules[] = [['embedErrorCacheDuration'], 'number', 'integerOnly' => true, 'min' => 0];
        $rules[] = [['videoCacheDuration'], 'number', 'integerOnly' => true, 'min' => 3600];

        return $rules;
    }

    /** @deprecated Nothing uses this configuration. */
    public function getEmbedClientConfig(): array
    {
        $defaults = [
            'min_image_width' => 16,
            'min_image_height' => 16,
        ];

        return array_replace_recursive($defaults, $this->embedClientConfig);
    }

}
