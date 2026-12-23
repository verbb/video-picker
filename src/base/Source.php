<?php
namespace verbb\videopicker\base;

use verbb\videopicker\VideoPicker;
use verbb\videopicker\errors\ProviderException;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Source as SourceRecord;

use Craft;
use craft\base\Field;
use craft\base\SavableComponent;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\validators\HandleValidator;

use verbb\auth\helpers\Provider as ProviderHelper;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\helpers\SourceSecurity;
use verbb\videopicker\helpers\Transaction;

use DateTime;
use Throwable;

use yii\caching\TagDependency;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;

abstract class Source extends SavableComponent implements SourceInterface
{
    // Constants
    // =========================================================================

    public const TYPE_CREDENTIALS = 'credentials';
    public const TYPE_OAUTH = 'oauth';

    public const CONNECT_SUCCESS = 'success';
    public const CONNECT_FAIL = 'fail';


    // Static Methods
    // =========================================================================

    public static function supportsConnection(): bool
    {
        return false;
    }

    public static function supportsOAuthConnection(): bool
    {
        return false;
    }

    public static function apiError($source, $exception, $throwError = true): void
    {
        $messageText = $exception->getMessage();

        // Check for Guzzle errors, which are truncated in the exception `getMessage()`.
        if ($exception instanceof RequestException && $exception->getResponse()) {
            $response = $exception->getResponse();

            // An empty response, such as a gateway's 502, still has a status to report.
            $messageText = (string)$response->getBody() ?: trim($response->getStatusCode() . ' ' . $response->getReasonPhrase());
        }

        $message = Craft::t('video-picker', 'API error: “{message}” {file}:{line}', [
            'message' => $messageText,
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ]);

        VideoPicker::error($source->name . ': ' . $message);

        if ($throwError) {
            // The CP can show the provider's own response outside devMode, but not the file path in `$message`. A
            // failure with no response, such as a timeout, describes the request instead, so it gets a general reason.
            // A `ProviderException` already holds a reason that's safe to show, such as a failed Dailymotion token
            // request inside a credentials request, so wrapping it again keeps that reason.
            if ($exception instanceof ProviderException) {
                $reason = $exception->getReason();
            } else {
                $reason = $exception instanceof RequestException && $exception->getResponse()
                    ? Craft::t('video-picker', '{provider} API error: {message}', [
                        'provider' => $source::displayName(),
                        'message' => $messageText,
                    ])
                    : Craft::t('video-picker', 'Unable to connect to the provider.');
            }

            // Keep the original exception so callers can still read the HTTP status.
            throw new ProviderException($message, $reason, $exception);
        }
    }


    // Properties
    // =========================================================================

    public ?string $name = null;
    public ?string $handle = null;
    public ?bool $enabled = null;
    public ?int $sortOrder = null;
    public array $cache = [];
    public ?string $uid = null;

    /**
     * Fields this source is available on.
     * `*` / null = all Video Picker fields; `[]` = none; otherwise field UIDs.
     */
    public mixed $fields = '*';

    /** Request-local page size override from a field setting (D02 / S-F02). */
    private ?int $_videosPerPageOverride = null;

    /** Request-local flag so provider requests made for a search use the search cache duration. */
    private bool $_searchRequest = false;

    /**
     * While a video is being refreshed, the cache keys of the responses fetched for it, so older ones aren't used.
     * `null` the rest of the time.
     */
    private ?array $_refreshedKeys = null;


    // Public Methods
    // =========================================================================

    public function settingsAttributes(): array
    {
        $attributes = parent::settingsAttributes();
        $attributes[] = 'fields';

        return $attributes;
    }

    public function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['name', 'handle'], 'required'];
        $rules[] = [['name', 'handle'], 'unique',
            'targetClass' => SourceRecord::class,
            'filter' => fn($query) => $query->andWhere(['not', ['id' => $this->id]]),
        ];
        $rules[] = [['id'], 'number', 'integerOnly' => true];

        $rules[] = [
            ['handle'],
            HandleValidator::class,
            'reservedWords' => [
                'dateCreated',
                'dateUpdated',
                'edit',
                'id',
                'title',
                'uid',
            ],
        ];

        $rules[] = [['handle'], function(string $attribute) {
            // `video-picker/sources/new` is the create route, and CP routes are case-sensitive, so only `new` itself would hide the edit page.
            if ($this->$attribute === 'new') {
                $this->addError($attribute, Craft::t('app', '“{handle}” is a reserved word.', ['handle' => $this->$attribute]));
            }
        }];

        return $rules;
    }

    /**
     * Whether this source may be used by the given Video Picker field.
     */
    public function isAvailableForField(?Field $field): bool
    {
        if (!$field instanceof VideoPickerField) {
            return true;
        }

        $fields = $this->fields;

        if ($fields === null || $fields === '*') {
            return true;
        }

        if ($fields === '' || $fields === []) {
            return false;
        }

        if (!is_array($fields) || !$field->uid) {
            return true;
        }

        return in_array($field->uid, $fields, true);
    }

    public function getProviderName(): string
    {
        return static::displayName();
    }

    public function getProviderHandle(): string
    {
        return static::$providerHandle;
    }

    public function getProviderDocsHandle(): string
    {
        return StringHelper::toKebabCase(static::$providerHandle);
    }

    public function getPrimaryColor(): ?string
    {
        return ProviderHelper::getPrimaryColor(static::$providerHandle);
    }

    public function getIcon(): ?string
    {
        return ProviderHelper::getIcon(static::$providerHandle);
    }

    public function getCpEditUrl(): ?string
    {
        return UrlHelper::cpUrl('video-picker/sources/' . $this->handle);
    }

    public function supportsBrowse(): bool
    {
        return false;
    }

    public function supportsSearch(): bool
    {
        return false;
    }

    public function isConnected(): bool
    {
        return false;
    }

    /**
     * Non-OAuth / missing sources default to not configured so CP templates stay safe.
     */
    public function isConfigured(): bool
    {
        return false;
    }

    public function isUsable(): bool
    {
        return $this->isConfigured() && (!$this->supportsConnection() || $this->isConnected());
    }

    public function checkConnection(bool $useCache = true): bool
    {
        return false;
    }

    /**
     * CP sidebar status: connected, disconnected, or error (credentials check failed).
     */
    public function getConnectionStatus(): string
    {
        if (!$this->supportsConnection()) {
            return $this->isConnected() ? 'connected' : 'disconnected';
        }

        if ($this::supportsOAuthConnection()) {
            return $this->isConnected() ? 'connected' : 'disconnected';
        }

        if (!$this->isConfigured()) {
            return 'disconnected';
        }

        $cached = $this->getConnectionCache();

        if ($cached === self::CONNECT_SUCCESS) {
            return 'connected';
        }

        if ($cached === self::CONNECT_FAIL) {
            return 'error';
        }

        return 'disconnected';
    }

    public function getSettingsHtml(): ?string
    {
        $handle = StringHelper::toKebabCase(static::$providerHandle);

        return Craft::$app->getView()->renderTemplate(
            'video-picker/sources/_types/' . $handle . '/settings',
            SourceSecurity::settingsTemplateVariables($this),
        );
    }

    /**
     * @param bool $includeSections When true, may hit the provider to refresh collections.
     *                            When false, return the persisted explorer cache only (no provider I/O).
     */
    public function getExplorerData(bool $clearCache = false, bool $includeSections = true): array
    {
        $explorerSections = $includeSections
            ? $this->getExplorerSections($clearCache)
            : $this->_getExplorerCache();

        return [
            'name' => $this->name,
            'handle' => $this->handle,
            'supportsBrowse' => $this->supportsBrowse(),
            'supportsSearch' => $this->supportsSearch(),
            // Lazy explorer: skip provider collection discovery unless this source is hydrated.
            'sections' => $this->_translateExplorerSections($explorerSections),
        ];
    }

    public function getExplorerSections(bool $clearCache = false): array
    {
        if ($clearCache) {
            // Clear the data cache for locally cached items, but keep the saved sections until the provider has returned
            // new ones. Every editor browses from them, so a failed refresh must not lose them.
            $this->clearLocalCache();
        } elseif ($explorerCache = $this->_getExplorerCache()) {
            // Use the cache of explorer data, if available
            return $explorerCache;
        }

        $this->_setExplorerCache($this->fetchExplorerSections());
        $this->_persistSourceCache();

        return $this->_getExplorerCache();
    }

    public function getVideos(string $method, array $options = [], ?int $videosPerPage = null): array
    {
        // Explorer AJAX can send arbitrary option bags — only keep known keys, then
        // providers still force page size after merge (D02).
        $options = $this->filterVideoRequestOptions($options);
        $previousOverride = $this->_videosPerPageOverride;
        $previousSearchRequest = $this->_searchRequest;

        if ($videosPerPage !== null) {
            $this->_videosPerPageOverride = max(1, min(50, $videosPerPage));
        }

        // Providers send search terms under their own parameter names, often to their
        // ordinary list endpoints, so the request shape alone can’t tell a search apart.
        if (strcasecmp($method, 'search') === 0) {
            $this->_searchRequest = true;
        }

        try {
            $methodName = 'fetchVideos' . ucwords($method);

            if (method_exists($this, $methodName)) {
                return $this->{$methodName}($options);
            }

            return [];
        } finally {
            $this->_videosPerPageOverride = $previousOverride;
            $this->_searchRequest = $previousSearchRequest;
        }
    }

    /**
     * Keys clients may pass into get-videos (collection id, search, pagination).
     * Provider-specific API knobs (maxResults, part, etc.) are never client-set.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    protected function filterVideoRequestOptions(array $options): array
    {
        $allowed = array_flip(['id', 'q', 'nextPage']);

        return array_intersect_key($options, $allowed);
    }

    public function getVideoById(string $id): ?Video
    {
        return null;
    }

    public function getVideoByUrl(string $url): ?Video
    {
        try {
            if ($videoId = $this->getVideoIdFromUrl($url)) {
                return $this->getVideoById($videoId);
            }
        } catch (Throwable $e) {
            $video = new Video();
            $video->url = $url;
            $video->addError('url', $this->getVideoLookupError($e));

            return $video;
        }

        return null;
    }

    /**
     * Look a video up without using the provider's cached response for it. The rest of the source's cache, such as the
     * pages editors browse, stays as it is. Use {@see clearLocalCache()} first to refresh everything.
     */
    public function refreshVideoByUrl(string $url): ?Video
    {
        $previousKeys = $this->_refreshedKeys;
        $this->_refreshedKeys = [];

        try {
            return $this->getVideoByUrl($url);
        } finally {
            $this->_refreshedKeys = $previousKeys;
        }
    }

    public function getVideoIdFromUrl(string $url): ?string
    {
        return null;
    }

    public function getVideosPerPage(): int
    {
        if ($this->_videosPerPageOverride !== null) {
            return $this->_videosPerPageOverride;
        }

        // Clamp so callers / settings cannot mint oversized provider pages.
        return max(1, min(50, (int)VideoPicker::$plugin->getSettings()->videosPerPage));
    }

    public function getEmbedUrlFormat(): string
    {
        return '';
    }

    /**
     * Embed URL for a video id.
     *
     * `$options` may mix:
     * - **Intent** — `autoplay`, `muted`/`mute`, `loop`, `controls`, `start` (mapped per provider)
     * - **Iframe attrs** — `title`, `class`, `width`, `height`, `allow`, `loading`, …
     * - **Query passthrough** — anything else (e.g. `rel`, `theme`) appended as query params
     *
     * Provider-unsupported intent keys are ignored by `mapEmbedQueryParams()`.
     */
    public function getEmbedUrl(string $videoId, array $options = []): string
    {
        [$intent, $queryExtra] = $this->partitionEmbedOptions($options);

        return $this->buildEmbedUrl(
            $videoId,
            array_merge($this->mapEmbedQueryParams($videoId, $intent), $queryExtra)
        );
    }

    /** Provider options derived from video metadata, beneath field and call-site options. */
    public function getVideoEmbedOptions(Video $video): array
    {
        return [];
    }

    /** The ID the provider's player needs, for providers where it can differ from the video's own ID. */
    public function getEmbedVideoId(Video $video): ?string
    {
        return $video->id;
    }

    /**
     * Iframe HTML for a video id. Intent/query options shape `src`; iframe keys become attributes.
     */
    public function getEmbedHtml(string $videoId, array $options = []): string
    {
        [$intent, $queryExtra, $attrs] = $this->partitionEmbedOptions($options);

        $attributes = array_merge([
            'src' => $this->buildEmbedUrl(
                $videoId,
                array_merge($this->mapEmbedQueryParams($videoId, $intent), $queryExtra)
            ),
            'title' => 'External video from ' . $this->handle,
            'frameborder' => '0',
            'allowfullscreen' => 'true',
            'allow' => 'autoplay; encrypted-media',
        ], $attrs);

        return Html::tag('iframe', '', $attributes);
    }

    /**
     * Map neutral embed intent → provider query params. Override per source; ignore unsupported keys.
     *
     * @param array{autoplay?: mixed, muted?: mixed, mute?: mixed, loop?: mixed, controls?: mixed, start?: mixed} $intent
     */
    protected function mapEmbedQueryParams(string $videoId, array $intent): array
    {
        $params = [];

        if ($this->isEmbedTruthy($intent['autoplay'] ?? null)) {
            $params['autoplay'] = 1;
        }

        if ($this->isEmbedTruthy($intent['muted'] ?? $intent['mute'] ?? null)) {
            $params['muted'] = 1;
        }

        if ($this->isEmbedTruthy($intent['loop'] ?? null)) {
            $params['loop'] = 1;
        }

        // Only emit controls when explicitly off — providers default to on.
        if (array_key_exists('controls', $intent) && !$this->isEmbedTruthy($intent['controls'])) {
            $params['controls'] = 0;
        }

        if (isset($intent['start']) && $intent['start'] !== '' && $intent['start'] !== null) {
            $params['start'] = (int)$intent['start'];
        }

        return $params;
    }

    /**
     * @return array{0: array, 1: array, 2: array} intent, query passthrough, iframe attributes
     */
    protected function partitionEmbedOptions(array $options): array
    {
        $intentKeys = ['autoplay', 'muted', 'mute', 'loop', 'controls', 'start'];
        $attrKeys = [
            'title', 'class', 'id', 'width', 'height', 'style', 'allow', 'loading',
            'frameborder', 'allowfullscreen', 'referrerpolicy', 'sandbox', 'name',
        ];

        $intent = [];
        $queryExtra = [];
        $attrs = [];

        foreach ($options as $key => $value) {
            if (in_array($key, $intentKeys, true)) {
                $intent[$key] = $value;
            } elseif (in_array($key, $attrKeys, true)) {
                $attrs[$key] = $value;
            } else {
                // Legacy Twig: unknown keys were query params (and wrongly iframe attrs too).
                $queryExtra[$key] = $value;
            }
        }

        return [$intent, $queryExtra, $attrs];
    }

    protected function buildEmbedUrl(string $videoId, array $queryParams): string
    {
        // Format without translating. The URL isn't a message, and `translationDebugOutput` would wrap it in `@`.
        $url = Craft::$app->getI18n()->format($this->getEmbedUrlFormat(), ['id' => $videoId], Craft::$app->language);

        if ($queryParams) {
            $url = UrlHelper::urlWithParams($url, $queryParams);
        }

        return $url;
    }

    protected function isEmbedTruthy(mixed $value): bool
    {
        if ($value === true || $value === 1 || $value === '1') {
            return true;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['true', 'yes', 'on'], true);
        }

        return false;
    }

    public function cachedRequest(string $method = 'GET', string $uri = '', array $options = [])
    {
        // Preserve URI/options case — only normalize the HTTP method (avoids search/ID collisions).
        $method = strtoupper($method);
        $cacheKey = $this->_buildLocalCacheKey($method, $uri, $options);

        // While refreshing, only use what this refresh has already asked for.
        $refreshing = $this->_refreshedKeys !== null && !isset($this->_refreshedKeys[$cacheKey]);

        if (!$refreshing) {
            // `false` is a miss; empty arrays are valid cached payloads.
            $cachedData = $this->_getLocalCache($cacheKey);

            if ($cachedData !== false) {
                return $cachedData;
            }
        }

        try {
            $data = $this->request($method, $uri, $options);
        } catch (Throwable $e) {
            if ($refreshing) {
                $this->_deleteLocalCache($cacheKey);
            }

            throw $e;
        }

        if ($refreshing) {
            $this->_refreshedKeys[$cacheKey] = true;
        }

        $this->_setLocalCache($cacheKey, $data, $this->_cacheDurationForRequest($uri, $options));

        return $data;
    }

    public function clearLocalCache(): void
    {
        $inTransaction = Transaction::isOpen();
        TagDependency::invalidate(Craft::$app->getCache(), $this->_getLocalCacheTag());

        // Craft only logs a failed cache write, and the cache can be in this database.
        Transaction::assertStillOpen($inTransaction);
    }

    /**
     * The tag on this source's cached provider responses. Other cached data that came from them,
     * such as a remembered failed lookup, can use it so {@see clearLocalCache()} clears it too.
     */
    public function getLocalCacheTag(): string
    {
        return $this->_getLocalCacheTag();
    }

    /**
     * Drop persisted explorer sections + tagged provider application cache.
     * Call when credentials / account identity change so stale playlists don’t linger.
     */
    public function clearExplorerCache(): void
    {
        $this->_setExplorerCache([]);
        $this->_persistSourceCache();
        $this->clearLocalCache();
    }

    /**
     * Drop persisted credential connection status (Formie `cache.connection` pattern).
     */
    public function clearConnectionCache(): void
    {
        $this->_setConnectionCache(null);
        $this->_persistSourceCache();
        $this->_deleteLegacyConnectionCache();
    }

    /**
     * Carry the connection status over from the source as stored before a save. Ordinary
     * settings, such as Dailymotion's Channel Username, don't change what a connection check
     * verifies, so only a change to the credentials or provider drops the status.
     */
    public function keepConnectionCache(self $previousSource): void
    {
        if ($previousSource->_connectionCacheGeneration() !== $this->_connectionCacheGeneration()) {
            $this->clearConnectionCache();

            return;
        }

        // Read through the previous settings, so a status saved by an earlier version under
        // the account fingerprint still counts, then store it under the connection fingerprint.
        $this->_setConnectionCache($previousSource->_getConnectionCache());
        $this->_persistSourceCache();
    }


    // Protected Methods
    // =========================================================================

    protected function fetchExplorerSections(): array
    {
        return [];
    }

    /**
     * A {@see cachedRequest()} for a single video, where the provider’s 404 means the video
     * doesn’t exist (or was deleted). Returns `null` for that, so `getVideoById()` can return
     * `null` as documented. Any other failure still throws.
     */
    protected function cachedVideoRequest(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        try {
            return $this->cachedRequest($method, $uri, $options);
        } catch (Throwable $e) {
            // Credentials requests rethrow through `apiError()`, so check the whole chain.
            for ($error = $e; $error; $error = $error->getPrevious()) {
                if ($error instanceof RequestException && $error->getResponse()?->getStatusCode() === 404) {
                    return null;
                }
            }

            throw $e;
        }
    }

    /**
     * A {@see cachedRequest()} for something many videos share, such as the account's or a folder's name. Refreshing one
     * video keeps using its cached response, rather than asking the provider for it with every video.
     */
    protected function cachedSharedRequest(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        $previousKeys = $this->_refreshedKeys;
        $this->_refreshedKeys = null;

        try {
            return $this->cachedRequest($method, $uri, $options);
        } finally {
            $this->_refreshedKeys = $previousKeys;
        }
    }

    /**
     * The error a failed video lookup shows editors, in the field and as the entry's save error. It shouldn't be the
     * log message from `apiError()`, which includes a file path, or Guzzle's message, which OAuth requests pass on
     * as is and which includes the request URL and a cut-off response.
     */
    protected function getVideoLookupError(Throwable $e): string
    {
        // Dailymotion asks for an access token inside its API request, so a refused token arrives wrapped in a second
        // `ProviderException` with a general reason. The first one has Dailymotion's own.
        while ($e instanceof ProviderException && $e->getPrevious() instanceof ProviderException) {
            $e = $e->getPrevious();
        }

        if ($e instanceof ProviderException) {
            return $e->getReason();
        }

        if ($e instanceof TransferException) {
            // Send it through `apiError()` as credentials requests are, which logs the details and gives the same
            // reason, or a general one when there was no response.
            try {
                static::apiError($this, $e);
            } catch (ProviderException $providerException) {
                return $providerException->getReason();
            }
        }

        return $e->getMessage();
    }

    protected function getConnectionCache(): ?string
    {
        return $this->_getConnectionCache();
    }

    protected function setConnectionCache(string $status): void
    {
        $this->_setConnectionCache($status);
        $this->_persistSourceCache();
    }


    // Private Methods
    // =========================================================================

    private function _buildLocalCacheKey(string $method, string $uri, array $options): string
    {
        // Include source identity so reconnecting the same handle to another account
        // cannot reuse the previous account’s cached private collections/videos.
        $identity = [
            $this->uid ?: $this->handle,
            (string)$this->id,
            $this->_accountCacheGeneration(),
            $method,
            $uri,
            $options,
        ];

        return 'video-picker:req:' . md5(Json::encode($identity));
    }

    /**
     * Non-secret fingerprint of OAuth/config so credential changes bust the key.
     */
    private function _accountCacheGeneration(): string
    {
        $settings = $this->getSettings();
        unset($settings['fields']);

        foreach ($settings as $name => $value) {
            if (is_string($value)) {
                $settings[$name] = App::parseEnv($value);
            }
        }

        $identity = [get_class($this), $settings];

        if (method_exists($this, 'getToken') && ($token = $this->getToken())) {
            $identity[] = [$token->id, $token->resourceOwnerId];
        }

        return hash('sha256', Json::encode($identity));
    }

    /**
     * Fingerprint of what a connection check verifies, the credentials and any token, without
     * ordinary settings such as Dailymotion's Channel Username. Request and explorer caches
     * keep the account fingerprint, as those settings change what the provider returns.
     */
    private function _connectionCacheGeneration(): string
    {
        if (!$this instanceof CredentialSourceInterface) {
            return $this->_accountCacheGeneration();
        }

        $credentials = [];

        // Unclassified providers list every setting as a credential. Available Fields never
        // affected the connection, so it stays out as it does for the account fingerprint.
        foreach (array_diff($this->getCredentialAttributes(), ['fields']) as $attribute) {
            $value = $this->$attribute ?? null;
            $credentials[$attribute] = is_string($value) ? App::parseEnv($value) : $value;
        }

        $identity = [get_class($this), $credentials];

        if (method_exists($this, 'getToken') && ($token = $this->getToken())) {
            $identity[] = [$token->id, $token->resourceOwnerId];
        }

        return hash('sha256', Json::encode($identity));
    }

    private function _cacheDurationForRequest(string $uri, array $options): int
    {
        $settings = VideoPicker::$plugin->getSettings();
        $isSearch = $this->_searchRequest
            || isset($options['query']['q'])
            || isset($options['q'])
            || str_contains(strtolower($uri), 'search');

        return $isSearch
            ? max(60, (int)$settings->providerSearchCacheDuration)
            : max(60, (int)$settings->providerCacheDuration);
    }

    private function _getLocalCache(string $cacheKey): mixed
    {
        return Craft::$app->getCache()->get($cacheKey);
    }

    /** Drop a response the provider no longer gives, so the next lookup asks again. */
    private function _deleteLocalCache(string $cacheKey): void
    {
        try {
            Craft::$app->getCache()->delete($cacheKey);
        } catch (Throwable $e) {
            // Unlike a write, Craft's database cache throws when this fails. The provider's own error matters more.
            VideoPicker::error('Unable to clear a cached response: ' . $e->getMessage());
        }
    }

    private function _setLocalCache(string $cacheKey, mixed $data, int $duration): void
    {
        Craft::$app->getCache()->set($cacheKey, $data, $duration, new TagDependency(['tags' => $this->_getLocalCacheTag()]));
    }

    private function _getLocalCacheTag(): string
    {
        // Prefer UID so renaming a handle doesn’t orphan the tag namespace.
        $id = $this->uid ?: $this->handle;

        return implode('__', ['video-picker', $id]);
    }

    private function _getConnectionCacheKey(): string
    {
        return 'video-picker:connection:' . ($this->uid ?: $this->handle);
    }

    /**
     * Normalize the persisted `cache` column (legacy explorer list → structured bag).
     */
    private function _normalizeSourceCache(): void
    {
        if (is_string($this->cache)) {
            $this->cache = Json::decode($this->cache) ?: [];
        }

        if (!is_array($this->cache)) {
            $this->cache = [];
        }

        // Legacy installs stored explorer sections as a root-level list.
        if ($this->cache !== [] && array_is_list($this->cache)) {
            $this->cache = [
                'explorer' => $this->cache,
                'connection' => null,
            ];
        }

        if (!array_key_exists('explorer', $this->cache) || !is_array($this->cache['explorer'])) {
            $this->cache['explorer'] = [];
        }

        if (!array_key_exists('connection', $this->cache)) {
            $this->cache['connection'] = null;
        }
    }

    /**
     * Translate section names, and the names of the plugin's own collections, for the current user. The cache is shared
     * by every user, so it keeps the untranslated names.
     */
    private function _translateExplorerSections(array $sections): array
    {
        // Sections are models when they've just been fetched, and arrays when they come from the saved cache.
        $sections = ArrayHelper::toArray($sections);

        foreach ($sections as &$section) {
            $section['name'] = $this->_translateExplorerName($section['name'] ?? null);

            foreach ($section['collections'] ?? [] as $key => $collection) {
                $section['collections'][$key]['name'] = $this->_translateExplorerName($collection['name'] ?? null, $collection['options'] ?? []);
            }
        }

        return $sections;
    }

    private function _translateExplorerName(?string $name, array $options = []): ?string
    {
        if (!$options) {
            return $name ? Craft::t('video-picker', $name) : $name;
        }

        $id = $options['id'] ?? '';

        // A collection with options is one of the provider's, such as a playlist, and keeps the name it has there. One
        // without a name got one of these instead.
        return match ($name) {
            'Collection ' . $id => Craft::t('video-picker', 'Collection {id}', ['id' => $id]),
            'Folder ' . $id => Craft::t('video-picker', 'Folder {id}', ['id' => $id]),
            'Project ' . $id => Craft::t('video-picker', 'Project {id}', ['id' => $id]),
            default => $name,
        };
    }

    private function _getExplorerCache(): array
    {
        $this->_normalizeSourceCache();

        return ($this->cache['explorerIdentity'] ?? null) === $this->_accountCacheGeneration()
            ? $this->cache['explorer']
            : [];
    }

    private function _setExplorerCache(array $sections): void
    {
        $this->_normalizeSourceCache();
        $this->cache['explorer'] = $sections;
        $this->cache['explorerIdentity'] = $this->_accountCacheGeneration();
    }

    private function _getConnectionCache(): ?string
    {
        $this->_normalizeSourceCache();
        $connection = $this->cache['connection'] ?? null;
        $identity = $this->cache['connectionIdentity'] ?? null;

        // Statuses saved before the connection fingerprint existed used the account one, which
        // also covers the credentials, so they still count until any setting changes.
        return is_string($connection) && in_array($identity, [$this->_connectionCacheGeneration(), $this->_accountCacheGeneration()], true)
            ? $connection
            : null;
    }

    private function _setConnectionCache(?string $status): void
    {
        $this->_normalizeSourceCache();
        $this->cache['connection'] = $status;
        $this->cache['connectionIdentity'] = $this->_connectionCacheGeneration();
    }

    private function _persistSourceCache(): void
    {
        if (!$this->id) {
            return;
        }

        $this->_normalizeSourceCache();

        // Escape Unicode, as video snapshots do. An emoji in a playlist name can't be saved as is in a utf8mb3 table, which
        // MySQL sites upgraded from Craft 4 can still have.
        Db::update('{{%video_picker_sources}}', ['cache' => Json::encode($this->cache, 0)], ['id' => $this->id]);
    }

    private function _deleteLegacyConnectionCache(): void
    {
        Craft::$app->getCache()->delete($this->_getConnectionCacheKey());
    }
}
