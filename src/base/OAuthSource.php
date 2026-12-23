<?php
namespace verbb\videopicker\base;

use verbb\videopicker\VideoPicker;
use verbb\videopicker\models\Video;

use Craft;
use craft\helpers\UrlHelper;

use verbb\auth\Auth;
use verbb\auth\base\OAuthProviderInterface;
use verbb\auth\base\OAuthProviderTrait;
use verbb\auth\exceptions\OAuthTokenRefreshException;
use verbb\auth\models\Token;

use Throwable;

abstract class OAuthSource extends Source implements CredentialSourceInterface, OAuthProviderInterface
{
    // Traits
    // =========================================================================

    use OAuthProviderTrait {
        getOAuthProviderConfig as authOAuthProviderConfig;
    }


    // Static Methods
    // =========================================================================

    public static function supportsConnection(): bool
    {
        return true;
    }

    public static function supportsOAuthConnection(): bool
    {
        return true;
    }

    /**
     * Required by Auth {@see OAuthProviderTrait} — not part of the base Source contract.
     */
    abstract public static function getOAuthProviderClass(): string;


    // Properties
    // =========================================================================

    // Set via config files
    public array $authorizationOptions = [];
    public array $scopes = [];

    /** Whether the provider has refused the stored token, which makes Auth delete it. */
    private bool $_tokenRefused = false;


    // Public Methods
    // =========================================================================

    public function settingsAttributes(): array
    {
        // These won't be picked up in a Trait
        $attributes = parent::settingsAttributes();
        $attributes[] = 'clientId';
        $attributes[] = 'clientSecret';
        $attributes[] = 'scopes';

        return $attributes;
    }

    public function getCredentialAttributes(): array
    {
        return ['clientId', 'clientSecret'];
    }

    public function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [
            ['clientId', 'clientSecret'], 'required', 'when' => function($model) {
                return $model->enabled;
            },
        ];

        return $rules;
    }

    public function isConfigured(): bool
    {
        return $this->getClientId() && $this->getClientSecret();
    }

    public function isUsable(): bool
    {
        // The client ID and secret can point to environment variables that aren't set, such as on a local copy of a site.
        // Fields there keep showing their saved videos, though connecting again needs both.
        return parent::isUsable() || ($this->_hasUnresolvedCredentials() && (!$this->supportsConnection() || $this->isConnected()));
    }

    public function isConnected(): bool
    {
        return (bool)$this->getToken();
    }

    public function supportsBrowse(): bool
    {
        return true;
    }

    public function supportsSearch(): bool
    {
        return true;
    }

    public function getOAuthProviderConfig(): array
    {
        // Saved videos refresh while the page that shows them renders, so a stalled provider API must fail within
        // seconds for the saved copy and the revalidate backoff to take over. League's client only accepts `timeout`,
        // which also bounds connecting. A timeout in `config/guzzle.php` or the source's own `config` still applies.
        // Auth's client ignores a file that returns a closure, so the default applies then too.
        $guzzleConfig = Craft::$app->getConfig()->getConfigFromFile('guzzle');
        $timeout = is_array($guzzleConfig) ? ($guzzleConfig['timeout'] ?? 8) : 8;

        return array_merge(['timeout' => $timeout], $this->authOAuthProviderConfig());
    }

    public function getRedirectUri(): ?string
    {
        // Check for Headless Mode and use the Action URL, or when `cpTrigger` is empty to signify split front/back-end
        if (Craft::$app->getConfig()->getGeneral()->headlessMode || !Craft::$app->getConfig()->getGeneral()->cpTrigger) {
            // Craft adds the site selected in the control panel to CP URLs on multi-site installs, which depends on the
            // viewing user's site permissions. Providers need the one exact URI that was registered with them.
            return UrlHelper::removeParam(UrlHelper::cpUrl('video-picker/auth/callback'), 'site');
        }

        $siteId = Craft::$app->getSites()->getCurrentSite()->id ?? Craft::$app->getSites()->getPrimarySite()->id;

        return UrlHelper::siteUrl('video-picker/auth/callback', null, null, $siteId);
    }

    public function getDefaultScopes(): array
    {
        return [];
    }

    public function getAuthorizationUrlOptions(): array
    {
        // Use any auth options defined in config files
        $options = $this->authorizationOptions;

        // Combine default scopes at the provider level, with account level ones, and any in the config.
        $defaultScopes = $this->getOAuthProvider()->defaultScopes();
        $options['scope'] = array_values(array_unique(array_merge($defaultScopes, $this->getDefaultScopes(), $this->scopes)));

        return $options;
    }

    public function getToken(): ?Token
    {
        if ($this->id) {
            $token = Auth::getInstance()->getTokens()->getTokenByOwnerReference('video-picker', $this->id);

            // Also reject stale associations saved before provider changes cleared tokens.
            return $token && $token->providerType === static::class ? $token : null;
        }

        return null;
    }

    public function checkConnection(bool $useCache = true): bool
    {
        return $this->isConnected();
    }

    public function getVideos(string $method, array $options = [], ?int $videosPerPage = null): array
    {
        try {
            return parent::getVideos($method, $options, $videosPerPage);
        } catch (Throwable $e) {
            // A refused token only shows up here, after a template has checked `isUsable()`. Every other failure throws.
            if ($this->_isTokenRefusal($e)) {
                return [];
            }

            throw $e;
        }
    }

    public function getVideoByUrl(string $url): ?Video
    {
        return parent::getVideoByUrl($url) ?? $this->refusedTokenVideo($url);
    }


    // Protected Methods
    // =========================================================================

    /**
     * Returns `null` when the provider refuses the stored token, as for a video it can't find, so `getVideoById()`
     * doesn't fail a page that checked `isUsable()` first. Every other failure still throws.
     */
    protected function cachedVideoRequest(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        try {
            return parent::cachedVideoRequest($method, $uri, $options);
        } catch (Throwable $e) {
            if ($this->_isTokenRefusal($e)) {
                return null;
            }

            throw $e;
        }
    }

    /** The result for a URL whose lookup the provider refused the token for, so it isn't reported as a missing video. */
    protected function refusedTokenVideo(string $url): ?Video
    {
        if (!$this->_tokenRefused || $this->getToken() || !$this->getVideoIdFromUrl($url)) {
            return null;
        }

        $video = new Video();
        $video->url = $url;
        $video->addError('url', VideoPicker::$plugin->getSources()->getNotConnectedError($this));

        return $video;
    }

    protected function getVideoLookupError(Throwable $e): string
    {
        // A custom source can make the request itself, without `cachedVideoRequest()`. Another request can also have
        // deleted the token since this one checked for it.
        if ($this->_isTokenRefusal($e) || ($this->supportsConnection() && !$this->isConnected())) {
            return VideoPicker::$plugin->getSources()->getNotConnectedError($this);
        }

        return parent::getVideoLookupError($e);
    }


    // Private Methods
    // =========================================================================

    /** Auth deletes a refused token, so any more requests for the same page fail without one, for the same reason. */
    private function _isTokenRefusal(Throwable $e): bool
    {
        if ($e instanceof OAuthTokenRefreshException) {
            $this->_tokenRefused = true;

            return true;
        }

        return $this->_tokenRefused && !$this->getToken();
    }

    private function _hasUnresolvedCredentials(): bool
    {
        return $this->clientId && $this->clientSecret && !($this->getClientId() && $this->getClientSecret());
    }
}
