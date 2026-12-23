<?php
namespace verbb\videopicker\base;

use Craft;
use craft\helpers\Json;
use craft\helpers\StringHelper;

use verbb\auth\base\CredentialsProviderInterface;
use verbb\auth\base\CredentialsProviderTrait;
use verbb\videopicker\errors\ProviderException;
use verbb\videopicker\helpers\SourceSecurity;

use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Throwable;

abstract class CredentialsSource extends Source implements CredentialSourceInterface, CredentialsProviderInterface
{
    // Traits
    // =========================================================================

    use CredentialsProviderTrait {
        request as credentialsHttpRequest;
    }


    // Static Methods
    // =========================================================================

    public static function supportsConnection(): bool
    {
        return true;
    }

    public static function supportsOAuthConnection(): bool
    {
        return false;
    }

    /**
     * Fail closed for custom providers until they classify ordinary settings separately.
     */
    public function getCredentialAttributes(): array
    {
        return $this->settingsAttributes();
    }


    // Public Methods
    // =========================================================================

    public function isConnected(): bool
    {
        return $this->getConnectionCache() === self::CONNECT_SUCCESS;
    }

    public function supportsBrowse(): bool
    {
        return true;
    }

    public function getSettingsHtml(): ?string
    {
        $handle = StringHelper::toKebabCase(static::$providerHandle);

        return Craft::$app->getView()->renderTemplate(
            'video-picker/sources/credentials/_types/' . $handle,
            SourceSecurity::settingsTemplateVariables($this),
        );
    }

    public function checkConnection(bool $useCache = true): bool
    {
        if ($useCache && $this->getConnectionCache() === self::CONNECT_SUCCESS) {
            return true;
        }

        if (!$this->isConfigured()) {
            $this->setConnectionCache(self::CONNECT_FAIL);

            return false;
        }

        try {
            $success = $this->fetchConnection();
            $this->setConnectionCache($success ? self::CONNECT_SUCCESS : self::CONNECT_FAIL);

            if ($success) {
                // Successful refresh — drop stale explorer/API cache under this account.
                $this->clearExplorerCache();
            }

            return $success;
        } catch (Throwable $e) {
            $this->setConnectionCache(self::CONNECT_FAIL);

            throw $e;
        }
    }

    public function getCredentialsProvider(): Client
    {
        return Craft::createGuzzleClient($this->withDefaultTimeouts($this->getCredentialsProviderConfig()));
    }

    /**
     * Decode JSON API responses for parity with OAuth `request()` return shape.
     */
    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        // Provider API origins are fixed. A redirect is a new trust decision, so
        // never let callers or Guzzle follow one without per-hop validation.
        $options['allow_redirects'] = false;

        try {
            /** @var ResponseInterface $response */
            $response = $this->credentialsHttpRequest($method, $uri, $options);
        } catch (Throwable $e) {
            static::apiError($this, $e);
        }

        $body = (string)$response->getBody();

        if ($body === '') {
            return [];
        }

        try {
            return Json::decode($body);
        } catch (Throwable) {
            return $body;
        }
    }


    // Protected Methods
    // =========================================================================

    /**
     * Add this plugin's timeouts to a provider client's config, unless the config or `config/guzzle.php` sets its own.
     */
    protected function withDefaultTimeouts(array $config = []): array
    {
        // Saved videos refresh while the page that shows them renders, so a stalled provider API must fail within
        // seconds for the saved copy and the revalidate backoff to take over. Craft's client ignores a `guzzle.php`
        // that returns a closure, so the defaults apply then too.
        $guzzleConfig = Craft::$app->getConfig()->getConfigFromFile('guzzle');
        $chosen = array_merge(is_array($guzzleConfig) ? $guzzleConfig : [], $config);

        // `timeout` bounds connecting too, so a longer one chosen for a slow connection isn't cut short.
        $defaults = array_key_exists('timeout', $chosen) ? [] : ['timeout' => 8, 'connect_timeout' => 5];

        return array_merge(array_diff_key($defaults, $chosen), $config);
    }

    /**
     * Lightweight API ping used by CP Refresh (Formie check-connection pattern).
     */
    protected function fetchConnection(): bool
    {
        $this->pingCredentials();

        return true;
    }

    /**
     * Validate credentials against the provider API. Throw a `ProviderException` with the provider's message on
     * failure so CP Connect can show it in any mode (devMode also shows the stack trace).
     */
    protected function pingCredentials(): void
    {
    }

    /**
     * Pull a human-readable message from common provider error JSON shapes.
     */
    protected function extractApiErrorMessage(mixed $response): ?string
    {
        if (!is_array($response)) {
            return null;
        }

        if (!empty($response['error'])) {
            $error = $response['error'];

            if (is_string($error)) {
                return $error;
            }

            if (is_array($error)) {
                return $error['message']
                    ?? $error['error_description']
                    ?? $error['error']
                    ?? Json::encode($error);
            }
        }

        if (!empty($response['message']) && ($response['success'] ?? null) === false) {
            return (string)$response['message'];
        }

        if (!empty($response['errors']) && is_array($response['errors'])) {
            $first = reset($response['errors']);

            if (is_string($first)) {
                return $first;
            }

            if (is_array($first)) {
                return $first['message'] ?? Json::encode($first);
            }
        }

        return null;
    }

    /**
     * @param callable(array): bool|null $isValid Optional shape check after error extraction.
     */
    protected function assertApiResponse(mixed $response, string $providerName, ?callable $isValid = null): void
    {
        if (!is_array($response)) {
            throw new ProviderException(Craft::t('video-picker', 'Unexpected response from {provider}.', [
                'provider' => $providerName,
            ]));
        }

        if ($message = $this->extractApiErrorMessage($response)) {
            throw new ProviderException(Craft::t('video-picker', '{provider} API error: {message}', [
                'provider' => $providerName,
                'message' => $message,
            ]));
        }

        if ($isValid && !$isValid($response)) {
            throw new ProviderException(Craft::t('video-picker', 'Unable to connect to {provider}. Check your credentials.', [
                'provider' => $providerName,
            ]));
        }
    }
}
