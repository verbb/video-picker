<?php
namespace verbb\videopicker\helpers;

use verbb\videopicker\base\CredentialSourceInterface;
use verbb\videopicker\base\OAuthSource;
use verbb\videopicker\base\SourceInterface;
use verbb\videopicker\VideoPicker;

use Craft;
use craft\helpers\App;

class SourceSecurity
{
    // Static Methods
    // =========================================================================

    /**
     * Build provider-template variables without exposing protected settings to
     * users who can edit a source but cannot manage its credentials.
     */
    public static function settingsTemplateVariables(SourceInterface $source): array
    {
        $canManageSourceCredentials = Craft::$app->getUser()->checkPermission(VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION);

        return [
            'source' => $canManageSourceCredentials
                ? self::_sourceWithoutResolvedConfigurationCredentials($source)
                : self::redactedSource($source),
            'canManageSourceCredentials' => $canManageSourceCredentials,
        ];
    }

    /**
     * Return a detached source model with credentials and indirect configuration
     * references replaced by neutral values.
     */
    public static function redactedSource(SourceInterface $source): SourceInterface
    {
        $redacted = clone $source;
        $settings = $source->getSettings();

        // Cloning drops validation errors. Keep them so a refused save can say why.
        $redacted->addErrors($source->getErrors());

        foreach (self::_protectedAttributes($source) as $attribute) {
            if (array_key_exists($attribute, $settings)) {
                $redacted->{$attribute} = self::_redactedValue($settings[$attribute]);
            }
        }

        return $redacted;
    }

    /**
     * Restore protected values omitted by the redacted delegated-manager form.
     * Explicit non-empty changes remain in place so validation still rejects them.
     */
    public static function prepareDelegatedSource(SourceInterface $source, SourceInterface $original): SourceInterface
    {
        $prepared = clone $source;
        $settings = $source->getSettings();
        $originalSettings = $original->getSettings();

        foreach (self::_protectedAttributes($original) as $attribute) {
            // Another provider may not have this setting. The provider change itself is refused in
            // `validateDelegatedChange()`, which can only say so if restoring the settings doesn't throw first.
            if (!array_key_exists($attribute, $settings) || !self::_isEmptySubmission($settings[$attribute])) {
                continue;
            }

            if (array_key_exists($attribute, $originalSettings)) {
                $prepared->{$attribute} = $originalSettings[$attribute];
            }
        }

        return $prepared;
    }

    /**
     * Keep credentials and indirect configuration references behind the dedicated
     * permission while allowing delegated managers to update ordinary settings.
     */
    public static function validateDelegatedChange(SourceInterface $source, ?SourceInterface $original = null): bool
    {
        $settings = $source->getSettings();
        $originalSettings = $original?->getSettings() ?? [];
        $credentialAttributes = $source instanceof CredentialSourceInterface ? $source->getCredentialAttributes() : [];
        $valid = true;

        if ($original && get_class($source) !== get_class($original)) {
            $source->addError('type', Craft::t('video-picker', 'You do not have permission to change a source’s provider type.'));
            $valid = false;
        }

        foreach ($credentialAttributes as $attribute) {
            if (self::_valuesDiffer($settings[$attribute] ?? null, $originalSettings[$attribute] ?? null)) {
                $source->addError($attribute, Craft::t('video-picker', 'You do not have permission to add or change source credentials.'));
                $valid = false;
            }
        }

        foreach ($settings as $attribute => $value) {
            if (in_array($attribute, $credentialAttributes, true)) {
                continue;
            }

            if (self::_containsReference($value) && ($original === null || ($originalSettings[$attribute] ?? null) !== $value)) {
                $source->addError($attribute, Craft::t('video-picker', 'You do not have permission to add or change environment-variable and alias references.'));
                $valid = false;
            }
        }

        return $valid;
    }

    /**
     * Preserve protected database values when config overrides mask them on the
     * runtime source used for validation.
     */
    public static function settingsForPersistence(SourceInterface $source, SourceInterface $storedSource): array
    {
        $settings = $source->getSettings();
        $storedSettings = $storedSource->getSettings();

        foreach (self::_protectedAttributes($storedSource) as $attribute) {
            if (array_key_exists($attribute, $storedSettings)) {
                $settings[$attribute] = $storedSettings[$attribute];
            } else {
                unset($settings[$attribute]);
            }
        }

        return $settings;
    }

    /**
     * Whether a source connects differently from the saved one, because its provider, handle, credentials or
     * redirect URI differ.
     */
    public static function connectionDiffers(SourceInterface $source, SourceInterface $savedSource): bool
    {
        if (get_class($source) !== get_class($savedSource) || $source->handle !== $savedSource->handle) {
            return true;
        }

        // Settings that aren't credentials can change the address the provider sends people back to.
        if ($source instanceof OAuthSource && $source->getRedirectUri() !== $savedSource->getRedirectUri()) {
            return true;
        }

        $settings = $source->getSettings();
        $savedSettings = $savedSource->getSettings();
        $credentialAttributes = $source instanceof CredentialSourceInterface ? $source->getCredentialAttributes() : [];

        // Config overrides are the same for both, but aren't applied to a posted source whose form had no settings.
        $overrides = VideoPicker::$plugin->getSources()->getSourceOverrides((string)$source->handle);

        // Unclassified providers list every setting as a credential, but Available Fields never affects the connection.
        foreach (array_diff($credentialAttributes, ['fields'], array_keys($overrides)) as $attribute) {
            if (self::_valuesDiffer($settings[$attribute] ?? null, $savedSettings[$attribute] ?? null)) {
                return true;
            }
        }

        return false;
    }


    // Private Methods
    // =========================================================================

    private static function _sourceWithoutResolvedConfigurationCredentials(SourceInterface $source): SourceInterface
    {
        if (!$source instanceof CredentialSourceInterface || !$source->handle) {
            return $source;
        }

        $overrides = VideoPicker::$plugin->getSources()->getSourceOverrides($source->handle);
        $displaySource = $source;

        foreach ($source->getCredentialAttributes() as $attribute) {
            if (!array_key_exists($attribute, $overrides) || self::_containsReference($overrides[$attribute])) {
                continue;
            }

            if ($displaySource === $source) {
                $displaySource = clone $source;

                // Cloning drops validation errors. Keep them so the provider's settings can show them.
                $displaySource->addErrors($source->getErrors());
            }

            $displaySource->{$attribute} = self::_redactedValue($overrides[$attribute]);
        }

        return $displaySource;
    }

    private static function _redactedValue(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => '',
            is_array($value) => [],
            is_bool($value) => false,
            is_int($value) => 0,
            is_float($value) => 0.0,
            default => null,
        };
    }

    private static function _isEmptySubmission(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    private static function _protectedAttributes(SourceInterface $source): array
    {
        $settings = $source->getSettings();
        $attributes = $source instanceof CredentialSourceInterface ? $source->getCredentialAttributes() : [];

        foreach ($settings as $attribute => $value) {
            if (self::_containsReference($value)) {
                $attributes[] = $attribute;
            }
        }

        return array_values(array_unique($attributes));
    }

    private static function _valuesDiffer(mixed $value, mixed $originalValue): bool
    {
        if (($value === null || $value === '') && ($originalValue === null || $originalValue === '')) {
            return false;
        }

        return $value !== $originalValue;
    }

    private static function _containsReference(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::_containsReference($item)) {
                    return true;
                }
            }

            return false;
        }

        if (!is_string($value)) {
            return false;
        }

        return str_starts_with($value, '@')
            || preg_match('/^\$\w+$/', $value) === 1
            || preg_match('/\$\{\w+}/', $value) === 1
            || preg_match('/(?<=^|\/)\$\w+(?=$|\/)/', $value) === 1
            || (version_compare(Craft::$app->getVersion(), '5.11.0', '<') && preg_match('/(?<=^|\/)\$\w+(?=$|\/)?/', $value) === 1)
            || (preg_match('/\$(?:\{\w+}|\w+)/', $value) === 1 && App::parseEnv($value) !== $value);
    }
}
