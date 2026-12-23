<?php
namespace verbb\videopicker\services;

use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\CredentialsSource;
use verbb\videopicker\base\SourceInterface;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\helpers\EmbedImagesExtractor;
use verbb\videopicker\helpers\EmbedUrl;
use verbb\videopicker\helpers\PinnedHttpClient;
use verbb\videopicker\helpers\Transaction;
use verbb\videopicker\models\Settings;
use verbb\videopicker\models\Video;
use verbb\videopicker\records\Video as VideoRecord;

use Craft;
use craft\base\Component;
use craft\base\Field;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;

use yii\caching\TagDependency;

use DateInterval;
use DateTime;
use DOMDocument;
use DOMElement;
use Throwable;

use Embed\Http\Crawler;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Client\ClientInterface;

class Videos extends Component
{
    // Constants
    // =========================================================================

    public const CACHE_OK = 'ok';
    public const CACHE_STALE = 'stale';
    public const CACHE_UNAVAILABLE = 'unavailable';

    private const EMBED_IFRAME_ATTRIBUTES = [
        'allow',
        'allowfullscreen',
        'frameborder',
        'height',
        'loading',
        'referrerpolicy',
        'sandbox',
        'scrolling',
        'title',
        'width',
    ];

    /** Seconds before a refused video is looked up again, so one that was only just fetched isn't fetched twice. */
    private const RECHECK_DELAY = 10;

    /** Soft backoff after a failed revalidate so CP loads don’t hammer the API. */
    private const REVALIDATE_BACKOFF = 'PT15M';

    /**
     * How long a failed lookup with no snapshot is remembered. It leaves the video unavailable rather
     * than serving an older copy, so it's as short as the default for failed generic embeds.
     */
    private const LOOKUP_FAILURE_BACKOFF = 'PT1M';

    /** Most lookups the video memo keeps, so long console runs don't hold every video they load. */
    private const MEMO_LIMIT = 100;


    // Properties
    // =========================================================================

    /** Memo of recent lookups for normalization and repeated reads. */
    private array $_videosByUrl = [];

    /** Request-local results of the player host check, which looks the host up in DNS. */
    private array $_allowedPlayerHosts = [];

    /** Request-local results of looking refused videos up again, as an element is validated once for each site. */
    private array $_recheckedVideos = [];

    /** Snapshots this request couldn't refresh, by the sources it asked, so it doesn't ask the same ones again. */
    private array $_failedRevalidations = [];

    /** URLs of videos this request has fetched, which can be longer ago than `RECHECK_DELAY` with a slow provider. */
    private array $_fetchedUrls = [];


    // Public Methods
    // =========================================================================

    /**
     * The error for a URL that a field has no video for. When every source that could load it is disconnected, the video
     * may well exist, so name the source to connect.
     */
    public function getMissingVideoError(string $videoUrl, VideoPickerField $field): string
    {
        $videoUrl = EmbedUrl::addMissingScheme($videoUrl);
        $sources = VideoPicker::$plugin->getSources();

        if (!$this->_compatibleSourcesForUrl($sources->getSourcesForField($field), $videoUrl)) {
            $disconnected = array_values(array_filter(
                $this->_compatibleSourcesForUrl($sources->getSourcesForField($field, false), $videoUrl),
                static fn(SourceInterface $source) => $source::supportsConnection(),
            ));

            if (count($disconnected) > 1) {
                // Only the source that saved the video is sure to find it again, such as a private one.
                $record = $this->_findRecordByUrl($videoUrl) ?? $this->_findAliasRecord($videoUrl, $disconnected);
                $savedHandle = $record ? $this->_videoFromRecord($record)->sourceHandle : null;

                foreach ($disconnected as $source) {
                    if ($source->handle === $savedHandle) {
                        return $sources->getNotConnectedError($source);
                    }
                }
            }

            if ($disconnected) {
                return $sources->getNotConnectedError($disconnected[0]);
            }
        }

        return Craft::t('video-picker', 'Unable to find the video.');
    }

    /** When given a Video Picker field, only match sources that allow that field. */
    public function getVideoByUrl(string $videoUrl, bool $clearCache = false, ?Field $field = null): ?Video
    {
        // Source patterns allow a missing scheme, but generic discovery and Vimeo's unlisted hash need a full URL.
        $videoUrl = EmbedUrl::addMissingScheme($videoUrl);
        $memoKey = $videoUrl . "\0" . ($field instanceof VideoPickerField ? (string)$field->id : '*');

        if (!$clearCache && array_key_exists($memoKey, $this->_videosByUrl)) {
            return $this->_videosByUrl[$memoKey];
        }

        // One process can load thousands of videos, as `resave/entries` does. Elements keep their own values,
        // so the memo only needs recent lookups, and dropping the oldest keeps every video from staying in memory.
        if (count($this->_videosByUrl) >= self::MEMO_LIMIT) {
            unset($this->_videosByUrl[array_key_first($this->_videosByUrl)]);
        }

        $allowedSources = VideoPicker::$plugin->getSources()->getSourcesForField($field);

        if ($field instanceof VideoPickerField && !$this->_compatibleSourcesForUrl($allowedSources, $videoUrl)) {
            // A provider with an enabled source stays restricted to that source. Only URLs
            // that no source handles at all fall back to a public generic embed.
            if ($this->_isUnhandledUrl($videoUrl)) {
                return $this->_videosByUrl[$memoKey] = $this->_getGenericVideoByUrl($videoUrl, $clearCache, $field);
            }

            return $this->_videosByUrl[$memoKey] = $clearCache ? null : $this->_getLapsedSourceVideo($videoUrl, $field);
        }

        // Aliases may have no exact snapshot row, but Refresh must bypass provider caches.
        if ($clearCache) {
            foreach ($allowedSources as $source) {
                if ($source->getVideoIdFromUrl($videoUrl)) {
                    $source->clearLocalCache();
                }
            }
        }

        // Fetch the video data from our saved database store of videos
        $record = $this->_findRecordByUrl($videoUrl);

        // Generic snapshots only serve the field fallback above. Template lookups, and
        // URLs a source has since been added for, resolve through configured sources.
        if ($record && $this->_videoFromRecord($record)->generic) {
            $record = null;
        }

        // Sources save snapshots under their own URL for a video, such as youtu.be for a
        // watch URL. Other URLs for that video use the same row, under the same rules below.
        $keepUrl = false;
        $record ??= $this->_findAliasRecord(
            $videoUrl,
            $field instanceof VideoPickerField ? $allowedSources : VideoPicker::$plugin->getSources()->getAllEnabledSources(),
            $keepUrl,
        );

        if ($record) {
            if ($clearCache) {
                // Explicit refresh: fetch first, then replace. Keep last-known-good if
                // the provider fails (DATA-04) — never delete the row up front.
                // Exception: field-scoped private snapshots must not leak across accounts.
                $compatible = $field instanceof VideoPickerField
                    ? $this->_compatibleSourcesForUrl($allowedSources, $videoUrl)
                    : $allowedSources;
                $revalidateSources = $compatible ?: $allowedSources;
                $fresh = $this->_fetchLiveVideo($videoUrl, $revalidateSources);
                $previous = $this->_videoFromRecord($record);

                if ($fresh && !$fresh->hasErrors()) {
                    $this->saveVideo($fresh);
                    $this->_deleteReplacedRecord($record, $fresh);

                    if ($field instanceof VideoPickerField) {
                        // A successful refresh ends this field's private revalidate backoff.
                        if ($previous->private) {
                            Craft::$app->getCache()->delete($this->_privateBackoffKey($record, $revalidateSources));
                        }

                        $fresh->sourceHandle = $this->_preferredSourceHandle(
                            $this->_compatibleSourcesForUrl($allowedSources, $videoUrl) ?: $allowedSources,
                            $fresh->sourceHandle,
                        );
                    }

                    $fresh->cacheStatus = self::CACHE_OK;

                    return $this->_videosByUrl[$memoKey] = $fresh;
                }

                $status = ($fresh && $fresh->hasErrors())
                    ? self::CACHE_UNAVAILABLE
                    : self::CACHE_STALE;
                $error = $fresh && $fresh->hasErrors()
                    ? implode(' ', $fresh->getFirstErrors())
                    : Craft::t('video-picker', 'Unable to refresh video metadata.');

                // A failure from a field that can't use the row says nothing about it for fields that can.
                if (!$field instanceof VideoPickerField || $this->_canFieldUseSnapshot($previous, $videoUrl, $field)) {
                    $this->_markRevalidateFailure($record, $status, $error);
                }

                // Private rows are account-sensitive — do not hand another source's
                // snapshot to this field when live revalidate failed.
                if ($field instanceof VideoPickerField && $previous->private) {
                    return $this->_videosByUrl[$memoKey] = $this->_privateCacheMiss($videoUrl, $error, $status);
                }

                // Keep an embed identity the URL adds to a public snapshot, such as a Vimeo hash.
                if ($keepUrl) {
                    $previous->url = $videoUrl;
                }

                $previous->cacheStatus = $status;
                $previous->cacheError = $error;

                if ($field instanceof VideoPickerField) {
                    $previous->sourceHandle = $this->_preferredSourceHandle(
                        $compatible ?: $allowedSources,
                        $previous->sourceHandle,
                    );
                } else {
                    $this->_rebindTemplateSnapshot($previous, $allowedSources, $videoUrl);
                }

                return $this->_videosByUrl[$memoKey] = $previous;
            }

            $compatible = $field instanceof VideoPickerField
                ? $this->_compatibleSourcesForUrl($allowedSources, $videoUrl)
                : $allowedSources;

            // Field scoped: wrong provider for this field — fall through to live fetch.
            if ($field instanceof VideoPickerField && !$compatible) {
                // Leave the shared URL row alone; try a live resolve for this field.
            } else {
                $video = $this->_videoFromRecord($record);

                if ($keepUrl) {
                    $video->url = $videoUrl;
                }

                // Check before the snapshot is given the handle of a source this field can use.
                $fieldScopedPrivate = $field instanceof VideoPickerField && !$this->_canFieldUseSnapshot($video, $videoUrl, $field);

                if ($field instanceof VideoPickerField) {
                    $video->sourceHandle = $this->_preferredSourceHandle($compatible, $video->sourceHandle);
                } else {
                    $this->_rebindTemplateSnapshot($video, $allowedSources, $videoUrl);
                }

                // Fresh: shared URL cache is fine. A private snapshot that may belong to an account
                // this field can't use always revalidates with this field's sources (account trust boundary).
                if (!$this->_recordIsExpired($record) && !$fieldScopedPrivate) {
                    return $this->_videosByUrl[$memoKey] = $video;
                }

                // Expired (or private field-scoped) — sync revalidate.
                $revalidateSources = $compatible ?: $allowedSources;

                // A private failure backs off like public rows do, but per row and source set,
                // so another field's account can't block this one. During the backoff the field
                // gets the same URL-only miss, never the snapshot.
                $privateBackoffKey = $fieldScopedPrivate ? $this->_privateBackoffKey($record, $revalidateSources) : null;
                $privateBackoff = $privateBackoffKey ? Craft::$app->getCache()->get($privateBackoffKey) : false;

                if (is_array($privateBackoff)) {
                    return $this->_videosByUrl[$memoKey] = $this->_privateCacheMiss(
                        $videoUrl,
                        (string)($privateBackoff['error'] ?? ''),
                        (string)($privateBackoff['status'] ?? self::CACHE_UNAVAILABLE),
                    );
                }

                // Skip the provider cache for this video only. Editors browse from the rest of it.
                $fresh = $this->_fetchLiveVideo($videoUrl, $revalidateSources, true);

                if ($fresh && !$fresh->hasErrors()) {
                    $this->saveVideo($fresh);
                    $this->_deleteReplacedRecord($record, $fresh);

                    if ($field instanceof VideoPickerField) {
                        $fresh->sourceHandle = $this->_preferredSourceHandle(
                            $this->_compatibleSourcesForUrl($allowedSources, $videoUrl) ?: $allowedSources,
                            $fresh->sourceHandle,
                        );
                    }

                    $fresh->cacheStatus = self::CACHE_OK;

                    return $this->_videosByUrl[$memoKey] = $fresh;
                }

                $status = ($fresh && $fresh->hasErrors())
                    ? self::CACHE_UNAVAILABLE
                    : self::CACHE_STALE;
                $error = $fresh && $fresh->hasErrors()
                    ? implode(' ', $fresh->getFirstErrors())
                    : Craft::t('video-picker', 'Unable to refresh video metadata.');

                if ($fieldScopedPrivate) {
                    $inTransaction = Transaction::isOpen();

                    Craft::$app->getCache()->set(
                        $privateBackoffKey,
                        ['status' => $status, 'error' => $error],
                        DateTimeHelper::intervalToSeconds(new DateInterval(self::REVALIDATE_BACKOFF)),
                    );

                    // Craft only logs a failed cache write, and the cache can be in this database.
                    Transaction::assertStillOpen($inTransaction);

                    return $this->_videosByUrl[$memoKey] = $this->_privateCacheMiss($videoUrl, $error, $status);
                }

                $this->_markRevalidateFailure($record, $status, $error);
                $this->_failedRevalidations[$this->_privateBackoffKey($record, $revalidateSources)] = true;

                $video->cacheStatus = $status;
                $video->cacheError = $error;

                return $this->_videosByUrl[$memoKey] = $video;
            }
        }

        // Miss / cleared / incompatible cached provider — live fetch. A failed lookup saves no snapshot,
        // so it's remembered briefly instead, or a dead URL would ask the provider on every page view.
        // The CP always asks, so an editor who fixes the video at the provider can select it straight away.
        $failureKey = $this->_lookupFailureKey($videoUrl, $allowedSources);
        $serveFailure = $failureKey && !$clearCache && !Craft::$app->getRequest()->getIsCpRequest();
        $failure = $serveFailure ? Craft::$app->getCache()->get($failureKey) : false;

        if (is_array($failure)) {
            return $this->_videosByUrl[$memoKey] = $this->_lookupFailureVideo($videoUrl, $failure);
        }

        $video = $this->_fetchLiveVideo($videoUrl, $allowedSources);

        if ($video && !$video->hasErrors()) {
            $this->saveVideo($video);
            $video->cacheStatus = self::CACHE_OK;

            if ($failureKey) {
                Craft::$app->getCache()->delete($failureKey);
            }

            return $this->_videosByUrl[$memoKey] = $video;
        }

        if ($failureKey) {
            $this->_rememberLookupFailure($failureKey, $video, $this->_compatibleSourcesForUrl($allowedSources, $videoUrl));
        }

        return $this->_videosByUrl[$memoKey] = $video;
    }

    public function saveVideo(Video $video, bool $replaceExisting = true): void
    {
        // Generic embeds have no provider id, so their URL identifies the snapshot.
        if ((!$video->id && !$video->generic) || !$video->url || $video->hasErrors()) {
            return;
        }

        // Upsert by unique videoUrl. Retry once if another request gets in the way (DATA-04).
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $record = VideoRecord::findOne([
                'videoUrl' => $video->url,
            ]) ?? new VideoRecord();

            if (!$replaceExisting && !$record->getIsNewRecord()) {
                return;
            }

            // A URL that adds an embed identity to a public snapshot, such as a Vimeo hash, is served from that row.
            // Seeding a copy under the URL would keep the snapshot past the row's own expiry.
            if (!$replaceExisting && !$video->generic) {
                $this->_findAliasRecord($video->url, VideoPicker::$plugin->getSources()->getAllEnabledSources(), $keepUrl);

                if ($keepUrl) {
                    return;
                }
            }

            $now = new DateTime();
            $expires = (clone $now)->add(new DateInterval('PT' . $this->_getCacheDuration() . 'S'));

            $record->setAttributes([
                'videoId' => $video->id ?? $video->url,
                'videoUrl' => $video->url,
                'data' => $video->serializeData(),
                'dataVersion' => 1,
                'fetchedAt' => $now,
                'expiresAt' => $expires,
                'status' => self::CACHE_OK,
                'lastError' => null,
            ], false);

            try {
                if ($record->getIsNewRecord()) {
                    // Another request may have added the row since, and a MySQL transaction can't see it. Insert or overwrite in
                    // one statement, as a failed insert would also abort a PostgreSQL transaction.
                    Db::upsert(VideoRecord::tableName(), $record->getDirtyAttributes(), $replaceExisting);
                } else {
                    $record->save();
                }

                // Other URL aliases and field contexts may have memoized this snapshot.
                $this->_videosByUrl = [];

                return;
            } catch (Throwable $e) {
                // Leave a transaction to its caller. A deadlock undoes all of it, so a retry would keep this row and
                // silently lose everything written before it.
                if ($attempt === 0 && !Craft::$app->getDb()->getTransaction()) {
                    continue;
                }

                throw $e;
            }
        }
    }

    /**
     * Look up a video again that a field's rules refuse, as its snapshot can be older than the change that makes it
     * allowed. Returns null when there's nothing newer to go by. The field still has to check the result.
     */
    public function recheckVideo(Video $video, VideoPickerField $field): ?Video
    {
        $memoKey = $video->url . "\0" . $field->id;

        if (array_key_exists($memoKey, $this->_recheckedVideos)) {
            return $this->_recheckedVideos[$memoKey];
        }

        $this->_recheckedVideos[$memoKey] = null;

        if (!$video->url || $video->generic) {
            return null;
        }

        // Only ask the sources this field could look the video up with in the first place.
        $sources = $this->_compatibleSourcesForUrl(VideoPicker::$plugin->getSources()->getSourcesForField($field), $video->url);
        $record = $sources
            ? $this->_findRecordByUrl($video->url) ?? $this->_findAliasRecord($video->url, $sources)
            : null;
        $fetchedAt = $record ? DateTimeHelper::toDateTime($record->fetchedAt) : false;

        if (!$fetchedAt) {
            return null;
        }

        // The provider has only just been asked, which can be for another field, after this one read its value. Reading
        // the snapshot again also checks that this field can use it, if the video is private.
        if (isset($this->_fetchedUrls[$record->videoUrl]) || $fetchedAt->getTimestamp() > time() - self::RECHECK_DELAY) {
            $saved = $this->getVideoByUrl($video->url, false, $field);

            return $this->_recheckedVideos[$memoKey] = $saved && !$saved->hasErrors() ? $saved : null;
        }

        // An expired snapshot is looked up when the video is read. If that failed, asking the same sources again would
        // double the wait. Another field's sources can fail where this field's find the video, so those don't count.
        $failureKey = $this->_privateBackoffKey($record, $sources);

        if (isset($this->_failedRevalidations[$failureKey])) {
            return null;
        }

        $fresh = $this->_fetchLiveVideo($video->url, $sources, true);

        // The video stays refused, so leave the snapshot and its expiry alone. Other fields can still be using it.
        if (!$fresh || $fresh->hasErrors()) {
            $this->_failedRevalidations[$failureKey] = true;

            return null;
        }

        $this->saveVideo($fresh);
        $fresh->sourceHandle = $this->_preferredSourceHandle($sources, $fresh->sourceHandle);
        $fresh->cacheStatus = self::CACHE_OK;

        return $this->_recheckedVideos[$memoKey] = $fresh;
    }

    /**
     * Clear what's cached for a video URL, as the Video Cache utility does, and return whether
     * anything was. Sources save snapshots under their own URL for a video, such as youtu.be
     * for a watch URL, so other URLs a source recognises clear that source's snapshot too.
     */
    public function clearVideoCache(string $videoUrl): bool
    {
        $videoUrl = EmbedUrl::addMissingScheme(trim($videoUrl));

        if ($videoUrl === '') {
            return false;
        }

        // URLs compare case-sensitively too, as video IDs in them do.
        $recordIds = array_keys(array_filter(
            VideoRecord::find()->select(['videoUrl', 'id'])->where(['videoUrl' => $videoUrl])->indexBy('id')->column(),
            static fn($url) => $url === $videoUrl,
        ));

        foreach (VideoPicker::$plugin->getSources()->getAllEnabledSources() as $source) {
            $videoId = $source->getVideoIdFromUrl($videoUrl);

            if (!$videoId) {
                continue;
            }

            // Like Refresh, drop cached provider responses, or the next read re-saves the old metadata.
            $source->clearLocalCache();

            foreach (VideoRecord::find()->where($this->_videoIdCondition($videoId))->all() as $record) {
                if ($this->_recordHasVideoId($record, $videoId, $source)) {
                    $recordIds[] = $record->id;
                }
            }
        }

        // Generic embeds also cache their discovery data by URL. Refresh bypasses it the same way.
        $cache = Craft::$app->getCache();
        $embedCacheKey = $this->_embedCacheKey($videoUrl, VideoPicker::$plugin->getSettings());
        $embedData = $cache->get($embedCacheKey);
        $cleared = $recordIds !== [] || $embedData !== false || $cache->get($embedCacheKey . ':source') !== false;
        $cache->delete($embedCacheKey);
        $cache->delete($embedCacheKey . ':source');

        if ($recordIds) {
            VideoRecord::deleteAll(['id' => array_unique($recordIds)]);
        }

        $this->_videosByUrl = [];

        // A URL no source recognises, such as a short link, can land on a source's video.
        // Reads follow it through the cached discovery data, so clearing follows it too.
        if (is_array($embedData) && !isset($embedData['error']) && $this->_isUnhandledUrl($videoUrl)) {
            $sourceUrl = $this->_embedSourceUrl($embedData, $this->_playableEmbedAttributes($embedData));

            if ($sourceUrl !== null) {
                $cleared = $this->clearVideoCache($sourceUrl) || $cleared;
            }
        }

        return $cleared;
    }

    /**
     * Craft caches GraphQL results and `{% cache %}` output for a day by default, and can't tell a video that couldn't be
     * loaded from an empty one. Let a result without its video expire as soon as a failed refresh is tried again.
     */
    public function limitCachingWithoutVideo(string $videoUrl, ?Video $video): void
    {
        // Policy errors are added to loaded videos, which always have an ID unless they're generic.
        if ($video && ($video->id || $video->generic)) {
            return;
        }

        // A URL that no source recognises has no video to wait for.
        if (!$video && $this->_isUnhandledUrl($videoUrl)) {
            return;
        }

        $elements = Craft::$app->getElements();

        // Craft ignores the expiry date of a `{% cache %}` block that hasn't collected any tags.
        $elements->collectCacheTags(['video-picker-unavailable']);
        $elements->setCacheExpiryDate((new DateTime())->add(new DateInterval(self::REVALIDATE_BACKOFF)));
    }

    public function getEmbedUrl(string $url, array $params = []): ?string
    {
        $html = $this->getEmbedHtml($url, $params);

        // Extract the embed URL from the iframe (single- or double-quoted src).
        if (!preg_match('/src=(["\'])([^"\']+)\1/', $html, $matches)) {
            return null;
        }

        $embedUrl = html_entity_decode($matches[2] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // A non-iframe provider widget is isolated in a sandboxed data document
        // by getEmbedHtml(). Returning that URL alone would drop the sandbox and
        // let callers accidentally execute the provider's markup.
        if ($embedUrl && !str_starts_with(strtolower(trim($embedUrl)), 'data:')) {
            return UrlHelper::urlWithParams($embedUrl, $params);
        }

        return null;
    }

    /**
     * Update source references without treating a rename as a metadata refresh. A null handle leaves the snapshots
     * without a source, for a source that has changed to another provider. `$privateOnly` skips public videos.
     */
    public function renameSourceHandle(string $previousHandle, ?string $handle, bool $privateOnly = false): void
    {
        // Batch snapshots to keep source edits bounded even for a large library. Read only the matching IDs up front,
        // because `batch()` on a buffered MySQL connection still loads every matching row's `data` at once, and an
        // unbuffered connection wouldn't see the source save's earlier changes in this transaction.
        $ids = VideoRecord::find()
            ->select(['id'])
            ->where(['like', 'data', $previousHandle])
            ->column();

        foreach (array_chunk($ids, 100) as $chunk) {
            $rows = VideoRecord::find()
                ->select(['id', 'data'])
                ->where(['id' => $chunk])
                ->asArray()
                ->all();

            foreach ($rows as $row) {
                $data = Json::decode($row['data']);

                if (($data['sourceHandle'] ?? null) !== $previousHandle || ($privateOnly && !($data['private'] ?? false))) {
                    continue;
                }

                $data['sourceHandle'] = $handle;

                // Do not replace metadata that a concurrent provider refresh wrote.
                Craft::$app->getDb()->createCommand()->update(
                    VideoRecord::tableName(),
                    ['data' => Json::encode($data, 0)],
                    ['id' => $row['id'], 'data' => $row['data']],
                )->execute();
            }
        }

        $this->_videosByUrl = [];
    }

    public function getEmbedHtml(string $url, array $params = []): string
    {
        $data = $this->getEmbedData($url);
        $baseUrl = (string)($data['url'] ?? $url);

        // getEmbedData() has already reduced remote markup to one safe iframe.
        return $this->_canonicalizeEmbedCode((string)($data['code'] ?? ''), $baseUrl, $params, true);
    }

    public function getEmbedData(string $url): array
    {
        /* @var Settings $settings */
        $settings = VideoPicker::$plugin->getSettings();

        $cacheKey = $this->_embedCacheKey($url, $settings);
        $cached = Craft::$app->getCache()->get($cacheKey);

        // Success and short-lived error payloads share this key.
        if ($cached !== false && is_array($cached)) {
            if (isset($cached['code'])) {
                // Old cache entries may predate canonicalization. Sanitize every
                // read so a stale payload cannot bypass the current boundary.
                $cached['code'] = $this->_canonicalizeEmbedCode(
                    (string)$cached['code'],
                    (string)($cached['url'] ?? $url),
                    [],
                    true,
                );
            }

            return $cached;
        }

        $inTransaction = Transaction::isOpen();

        try {
            EmbedUrl::assertAllowed($url, $settings->embedAllowedDomains);

            if (class_exists(Crawler::class)) {
                // Handle Embed v4 support
                $clientSettings = array_merge([
                    'timeout' => 8,
                    'connect_timeout' => 5,
                    'max_redirs' => 3,
                ], $settings->embedClientSettings);
                // Force hop-by-hop validation — do not let client settings re-enable auto-follow.
                $clientSettings['follow_location'] = false;
                // This client only lasts for this lookup, so a later one always asks the provider again.
                $clientSettings['reuse_responses'] = true;
                $client = $this->createEmbedClient($settings->embedAllowedDomains, $clientSettings);

                $crawler = $this->_createEmbedCrawler($client);
                $crawler->addDefaultHeaders($settings->embedHeaders);

                $embed = new \Embed\Embed($crawler);
                $embed->setSettings($settings->embedDetectorsSettings);

                // Image metadata as an array, restoring Embed v3 behaviour.
                $embed->getExtractorFactory()->addDetector(EmbedImagesExtractor::NAME, EmbedImagesExtractor::class);

                $info = $embed->get($url);

                // Re-check final URI after redirects against the same policy.
                if (isset($info->url) && (string)$info->url !== '') {
                    EmbedUrl::assertAllowed((string)$info->url, $settings->embedAllowedDomains);
                }

                $image = $info->{EmbedImagesExtractor::NAME} ?? [];

                $data = Json::decode(Json::encode([
                    'title' => $info->title,
                    'description' => $info->description,
                    'url' => $info->url,
                    'code' => (string)($info->code ?: ''),
                    'authorName' => $info->authorName,
                    'authorUrl' => $info->authorUrl,
                    'providerName' => $info->providerName,
                    'providerUrl' => $info->providerUrl,
                    'icon' => $info->icon,
                    'favicon' => $info->favicon,
                    'publishedTime' => $info->publishedTime instanceof DateTime ? $info->publishedTime->format('c') : $info->publishedTime,
                    'license' => $info->license,
                    'feeds' => $info->feeds,

                    // Images will always be an array to handle if we are fetching image metadata
                    ...$image,
                ]));

                // Field fallbacks only accept player markup the provider supplied.
                $data['hasProviderCode'] = trim($data['code']) !== '';

                // If no embed code, create it
                if (!trim($data['code'])) {
                    $data['code'] = '<iframe src="' . $info->url . '"></iframe>';
                }

                $data['code'] = $this->_canonicalizeEmbedCode(
                    (string)$data['code'],
                    (string)($data['url'] ?? $url),
                );

                // The client returns error responses rather than throwing, and Embed reads them like any page. With no
                // player, that's an outage, a rate limit or a missing page, so look again as soon as after a failure.
                $isErrorPage = $info->getResponse()->getStatusCode() >= 400 && !$data['hasProviderCode'];
                $duration = $isErrorPage
                    ? max(0, (int)$settings->embedErrorCacheDuration)
                    : max(60, (int)$settings->embedCacheDuration);

                // A zero duration would cache it forever.
                if ($duration > 0) {
                    $this->_storeEmbedCache($cacheKey, $data, $duration);
                }

                return $data;
            }

            throw new \RuntimeException('Secure generic embeds require Embed 4.');
        } catch (Throwable $e) {
            $error = Craft::t('video-picker', 'Unable to fetch embed data for “{url}”: “{message}” {file}:{line}', [
                'url' => $url,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            VideoPicker::error($error);

            $payload = ['error' => Craft::t('video-picker', 'Unable to fetch embed data for “{url}”: “{message}”', [
                'url' => $url,
                'message' => $e->getMessage(),
            ])];

            // Short negative TTL — avoids hammering dead URLs every Twig render (D06).
            $errorTtl = max(0, (int)$settings->embedErrorCacheDuration);

            if ($errorTtl > 0) {
                $this->_storeEmbedCache($cacheKey, $payload, $errorTtl);
            }

            return $payload;
        } finally {
            // Craft only logs a failed cache write, and the cache can be in this database.
            Transaction::assertStillOpen($inTransaction);
        }
    }

    /**
     * Player markup for a field video resolved through the generic embed path. `$params`
     * accepts iframe attributes only, since provider playback options have no mapping.
     */
    public function getGenericVideoEmbedHtml(Video $video, array $params = []): ?string
    {
        $attributes = $this->_genericVideoEmbedAttributes($video);

        if (!$attributes) {
            return null;
        }

        return Html::tag('iframe', '', array_merge($attributes, $this->_embedIframeAttributes($params)));
    }

    /** Player URL for a generic field video, with `$params` appended as query parameters. */
    public function getGenericVideoEmbedUrl(Video $video, array $params = []): ?string
    {
        $src = $this->_genericVideoEmbedAttributes($video)['src'] ?? null;

        return $src ? UrlHelper::urlWithParams($src, $params) : null;
    }


    // Protected Methods
    // =========================================================================

    protected function assertPlayerUrlAllowed(string $url): void
    {
        EmbedUrl::assertAllowed($url);
    }

    /** The client that sends a generic embed's page and oEmbed requests, always pinned to the addresses it checked. */
    protected function createEmbedClient(array $allowedDomains, array $clientSettings): PinnedHttpClient
    {
        return new PinnedHttpClient($allowedDomains, $clientSettings);
    }


    // Private Methods
    // =========================================================================

    /**
     * Embed picks its PSR-17 factories by discovery, which prefers Laminas Diactoros whenever another package installs
     * it. Laminas URIs aren't `JsonSerializable`, so the JSON round trip in `getEmbedData()` would turn every URL into
     * an empty array. Guzzle's factories always come with Craft, and their URIs encode as strings.
     */
    private function _createEmbedCrawler(ClientInterface $client): Crawler
    {
        $factory = new HttpFactory();

        return new Crawler($client, $factory, $factory);
    }

    /** Reduce remote embed markup to one reconstructed iframe. */
    private function _canonicalizeEmbedCode(
        string $html,
        string $baseUrl,
        array $params = [],
        bool $allowSanitizedDataUrl = false,
    ): string {
        if (trim($html) === '') {
            return '';
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            // Without a declared charset, libxml reads the markup as ISO-8859-1 and garbles non-ASCII attributes.
            $document->loadHTML(
                '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $iframe = $document->getElementsByTagName('iframe')->item(0);

        if (!$iframe instanceof DOMElement) {
            // Preserve non-iframe provider widgets in an opaque, script-disabled
            // document rather than inserting their markup into the parent page.
            return Html::tag('iframe', '', array_merge([
                'src' => 'data:text/html;charset=utf-8,' . rawurlencode($html),
                'height' => 200,
                'sandbox' => '',
            ], $this->_embedIframeAttributes($params)));
        }

        $src = html_entity_decode(trim($iframe->getAttribute('src')), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (
            $allowSanitizedDataUrl
            && str_starts_with($src, 'data:text/html;charset=utf-8,')
            && $iframe->hasAttribute('sandbox')
        ) {
            $attributes = ['src' => $src, 'sandbox' => ''];
        } else {
            $src = $this->_resolveEmbedIframeUrl($src, $baseUrl);

            if ($src === null) {
                return '';
            }

            $attributes = ['src' => $src];
        }

        foreach (self::EMBED_IFRAME_ATTRIBUTES as $attribute) {
            if ($attribute === 'sandbox' && isset($attributes['sandbox'])) {
                continue;
            }

            if (!$iframe->hasAttribute($attribute)) {
                continue;
            }

            $attributes[$attribute] = $attribute === 'allowfullscreen'
                ? true
                : $iframe->getAttribute($attribute);
        }

        return Html::tag('iframe', '', array_merge(
            $attributes,
            $this->_embedIframeAttributes($params),
        ));
    }

    /** Keep only iframe presentation attributes; src and executable attributes are never caller-overridable. */
    private function _embedIframeAttributes(array $attributes): array
    {
        $safe = [];

        foreach ($attributes as $name => $value) {
            if (!is_string($name) || !is_scalar($value)) {
                continue;
            }

            $name = strtolower($name);
            $isPresentationAttribute = in_array($name, ['class', 'id', 'name', 'style'], true)
                || str_starts_with($name, 'data-')
                || str_starts_with($name, 'aria-');

            if (
                $name === 'sandbox'
                || (!in_array($name, self::EMBED_IFRAME_ATTRIBUTES, true) && !$isPresentationAttribute)
            ) {
                continue;
            }

            $safe[$name] = $value;
        }

        return $safe;
    }

    private function _resolveEmbedIframeUrl(string $url, string $baseUrl): ?string
    {
        if ($url === '') {
            return null;
        }

        try {
            $uri = new Uri($url);

            if ($uri->getScheme() === '') {
                $uri = UriResolver::resolve(new Uri($baseUrl), $uri);
            }

            $resolved = (string)$uri;

            return $this->_isPlayerHostAllowed($resolved) ? $resolved : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The result only depends on the scheme and host, and a page can read many cached embeds from one player host.
     * This is only for iframe URLs. Requests to a host always check it again and pin the addresses it resolved to.
     */
    private function _isPlayerHostAllowed(string $url): bool
    {
        $key = strtolower(parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST));

        if (!array_key_exists($key, $this->_allowedPlayerHosts)) {
            try {
                $this->assertPlayerUrlAllowed($url);
                $this->_allowedPlayerHosts[$key] = true;
            } catch (Throwable) {
                $this->_allowedPlayerHosts[$key] = false;
            }
        }

        return $this->_allowedPlayerHosts[$key];
    }

    private function _embedCacheKey(string $url, Settings $settings): string
    {
        return 'video-picker:embed:' . md5(Json::encode([
            $url,
            $settings->embedAllowedDomains,
            $settings->embedClientSettings,
            $settings->embedDetectorsSettings,
            $settings->resolveHiResEmbedImage,
        ]));
    }

    private function _storeEmbedCache(string $cacheKey, array $data, int $duration): void
    {
        Craft::$app->getCache()->set(
            $cacheKey,
            $data,
            $duration,
            new TagDependency(['tags' => ['video-picker-embed']]),
        );
    }

    /** Set `$refresh` to ask the provider even when its response for this video is cached. */
    private function _fetchLiveVideo(string $videoUrl, array $sources, bool $refresh = false): ?Video
    {
        $firstError = null;
        $inTransaction = Transaction::isOpen();

        foreach ($sources as $source) {
            $video = $refresh ? $source->refreshVideoByUrl($videoUrl) : $source->getVideoByUrl($videoUrl);

            // Craft only logs a failed cache write, and the cache can be in this database.
            Transaction::assertStillOpen($inTransaction);

            if ($video) {
                // A matching URL may belong to a later allowed account. Keep the
                // first error for recovery only if none of those accounts can resolve it.
                if ($video->hasErrors()) {
                    $firstError ??= $video;

                    continue;
                }

                $this->_fetchedUrls[(string)$video->url] = true;

                return $video;
            }
        }

        return $firstError;
    }

    /**
     * The snapshot saved under a URL. URLs compare case-sensitively whatever the collation, as Craft's
     * `db/convert-charset` command makes the column case-insensitive again and `FilmA` would then find `Filma`. The
     * unique index follows the collation, so {@see saveVideo()} replaces the other video's row instead of adding one.
     */
    private function _findRecordByUrl(string $videoUrl): ?VideoRecord
    {
        $record = VideoRecord::findOne(['videoUrl' => $videoUrl]);

        return $record && (string)$record->videoUrl === $videoUrl ? $record : null;
    }

    /**
     * The snapshot a source saved under its own URL for the video another URL identifies.
     * The row's URL must belong to the same source, so a matching ID from another provider
     * or Bunny library never matches, and IDs compare case-sensitively whatever the collation.
     * The URL must also carry the row's embed identity, such as a Vimeo unlisted hash, so a
     * URL without it never gets a snapshot that only the full URL would get. A public row with
     * no embed identity matches any URL for the video. When the URL adds one, `$keepUrl` is
     * set, and the video served from the row keeps the URL so its player keeps the hash.
     */
    private function _findAliasRecord(string $videoUrl, array $sources, ?bool &$keepUrl = null): ?VideoRecord
    {
        $keepUrl = false;

        // Sources of the same provider parse the same ID, so query each ID only once.
        $recordsById = [];

        foreach ($sources as $source) {
            $videoId = $source->getVideoIdFromUrl($videoUrl);

            if (!$videoId) {
                continue;
            }

            // A video's canonical URL can change, so prefer the newest row.
            $recordsById[$videoId] ??= VideoRecord::find()
                ->where($this->_videoIdCondition($videoId))
                ->orderBy(['id' => SORT_DESC])
                ->all();

            $embedOptions = $source->getVideoEmbedOptions(new Video(['id' => $videoId, 'url' => $videoUrl]));

            foreach ($recordsById[$videoId] as $record) {
                if (!$this->_recordHasVideoId($record, $videoId, $source)) {
                    continue;
                }

                $snapshot = $this->_videoFromRecord($record);

                if ($snapshot->generic) {
                    continue;
                }

                $snapshotOptions = $source->getVideoEmbedOptions($snapshot);

                if ($snapshotOptions === $embedOptions) {
                    return $record;
                }

                // A public snapshot has no embed identity to match, so a URL that adds one can use it,
                // such as a Vimeo player URL that carries a hash for a public video.
                if (!$snapshotOptions && !$snapshot->private) {
                    $keepUrl = true;

                    return $record;
                }
            }
        }

        return null;
    }

    /** Rows that could be for the video ID in a URL, including IDs saved with a token after it. */
    private function _videoIdCondition(string $videoId): array
    {
        return ['or', ['videoId' => $videoId], ['like', 'videoId', Db::escapeForLike($videoId) . '/%', false]];
    }

    /**
     * Whether a row is for the video ID in a URL. The row's URL must belong to the source, so a matching ID from another
     * provider never matches, and IDs compare case-sensitively whatever the collation. A URL can hold less than the
     * saved ID, as Sprout saves a video's token in its ID but not in its URL, so the ID in the row's own URL matches too.
     */
    private function _recordHasVideoId(VideoRecord $record, string $videoId, SourceInterface $source): bool
    {
        $recordUrlId = $source->getVideoIdFromUrl((string)$record->videoUrl);

        return $recordUrlId && ((string)$record->videoId === $videoId || $recordUrlId === $videoId);
    }

    private function _videoFromRecord(VideoRecord $record): Video
    {
        $video = new Video((int)$record->dataVersion === 0 ? $this->_convertRecordData($record) : Json::decode($record->data));
        $video->cacheStatus = $record->status ?: self::CACHE_OK;
        $video->cacheError = $record->lastError;

        return $video;
    }

    /**
     * Snapshots from before 2.1.0 hold emoji as shortcodes, which are slow to convert. Convert one the first time it's
     * read and keep the result, because a video the provider no longer has is never saved again.
     */
    private function _convertRecordData(VideoRecord $record): array
    {
        $previous = $record->data;
        $data = Json::decode(StringHelper::shortcodesToEmoji($previous));

        // This is only to save time later, so don't risk the changes someone is saving for it.
        if (Transaction::isOpen()) {
            return $data;
        }

        try {
            // Escape Unicode, as new snapshots do. The table can still be utf8mb3, which has no emoji.
            $values = ['data' => Json::encode($data, 0), 'dataVersion' => 1];
            Db::update(VideoRecord::tableName(), $values, ['id' => $record->id, 'dataVersion' => 0, 'data' => $previous], [], false);

            // Mark them as saved, so saving a failed refresh's status on this record doesn't also write them, over a
            // newer snapshot from another request.
            $record->setAttributes($values, false);
            $record->setOldAttributes(array_merge($record->getOldAttributes(), $values));
        } catch (Throwable $e) {
            VideoPicker::error('Unable to convert the saved copy of “' . $record->videoUrl . '”: ' . $e->getMessage());
        }

        return $data;
    }

    /**
     * Whether a field can use a saved snapshot without asking the provider. Rows are shared by URL, so a private one
     * can hold metadata from an account this field has no access to. It's only safe when a source the field can use
     * saved it, and no source that could supply the video is kept from the field.
     */
    private function _canFieldUseSnapshot(Video $snapshot, string $videoUrl, VideoPickerField $field): bool
    {
        if (!$snapshot->private) {
            return true;
        }

        $sources = VideoPicker::$plugin->getSources();
        $getHandles = static fn(array $sources) => array_map(static fn(SourceInterface $source) => $source->handle, $sources);
        $allowed = $getHandles($this->_compatibleSourcesForUrl($sources->getSourcesForField($field, false), $videoUrl));
        $enabled = $getHandles($this->_compatibleSourcesForUrl($sources->getAllEnabledSources(), $videoUrl));

        return in_array($snapshot->sourceHandle, $allowed, true) && !array_diff($enabled, $allowed);
    }

    /**
     * The unexpired snapshot for a video whose credentials source has lost its connected status, such as after an API
     * key is rotated. Browsing, refreshing and new lookups still need the source connected again.
     */
    private function _getLapsedSourceVideo(string $videoUrl, VideoPickerField $field): ?Video
    {
        $sources = array_values(array_filter(
            $this->_compatibleSourcesForUrl(VideoPicker::$plugin->getSources()->getSourcesForField($field, false), $videoUrl),
            static fn(SourceInterface $source) => $source instanceof CredentialsSource,
        ));

        if (!$sources) {
            return null;
        }

        $record = $this->_findRecordByUrl($videoUrl);

        if ($record && $this->_videoFromRecord($record)->generic) {
            $record = null;
        }

        $keepUrl = false;
        $record ??= $this->_findAliasRecord($videoUrl, $sources, $keepUrl);

        // Go by when the video was last fetched, as a failed refresh shortens `expiresAt` to retry sooner.
        $fetchedAt = $record ? DateTimeHelper::toDateTime($record->fetchedAt) : false;

        if (!$fetchedAt || $fetchedAt->getTimestamp() + $this->_getCacheDuration() <= time()) {
            return null;
        }

        $video = $this->_videoFromRecord($record);

        if ($keepUrl) {
            $video->url = $videoUrl;
        }

        if (!$this->_canFieldUseSnapshot($video, $videoUrl, $field)) {
            return null;
        }

        $video->sourceHandle = $this->_preferredSourceHandle($sources, $video->sourceHandle);

        return $video;
    }

    /**
     * Field-scoped miss for a private shared-cache row — URL only, no foreign metadata.
     */
    private function _privateCacheMiss(string $videoUrl, string $error, string $status): Video
    {
        $video = new Video(['url' => $videoUrl]);
        $video->addError('url', $error !== ''
            ? $error
            : Craft::t('video-picker', 'Unable to verify this private video for the current field’s sources.'));
        $video->cacheStatus = $status;
        $video->cacheError = $error;

        return $video;
    }

    /**
     * Cache key for a field's private revalidate backoff. The row ID changes when the row is
     * cleared, and the source handles keep one account's failure from blocking another's.
     */
    private function _privateBackoffKey(VideoRecord $record, array $sources): string
    {
        $handles = array_map(static fn(SourceInterface $source) => $source->handle, $sources);
        sort($handles);

        return 'video-picker:private-backoff:' . md5(Json::encode([$record->id, $handles]));
    }

    /**
     * Cache key for a failed live lookup, or null when no source recognises the URL, as no provider
     * was asked. The source handles keep a failure with one field's sources from blocking another's.
     */
    private function _lookupFailureKey(string $videoUrl, array $sources): ?string
    {
        $handles = array_map(
            static fn(SourceInterface $source) => $source->handle,
            $this->_compatibleSourcesForUrl($sources, $videoUrl),
        );

        if (!$handles) {
            return null;
        }

        sort($handles);

        return 'video-picker:lookup-failure:' . md5(Json::encode([$videoUrl, $handles]));
    }

    /**
     * Remember a lookup that found no video, or failed. It's tied to the sources' cached responses, so
     * Refresh, Clear Video Cache and credential changes, which all clear those, ask the provider again.
     */
    private function _rememberLookupFailure(string $key, ?Video $video, array $sources): void
    {
        $inTransaction = Transaction::isOpen();

        Craft::$app->getCache()->set(
            $key,
            ['errors' => $video?->getErrors() ?? []],
            DateTimeHelper::intervalToSeconds(new DateInterval(self::LOOKUP_FAILURE_BACKOFF)),
            new TagDependency(['tags' => array_map(static fn(SourceInterface $source) => $source->getLocalCacheTag(), $sources)]),
        );

        // Craft only logs a failed cache write, and the cache can be in this database.
        Transaction::assertStillOpen($inTransaction);
    }

    /** The result of a remembered failed lookup: no video, or one with the lookup's errors. */
    private function _lookupFailureVideo(string $videoUrl, array $failure): ?Video
    {
        if (empty($failure['errors'])) {
            return null;
        }

        $video = new Video(['url' => $videoUrl]);
        $video->addErrors($failure['errors']);

        return $video;
    }

    private function _getCacheDuration(): int
    {
        return max(3600, (int)VideoPicker::$plugin->getSettings()->videoCacheDuration);
    }

    private function _recordIsExpired(VideoRecord $record): bool
    {
        if (!$record->expiresAt) {
            return true;
        }

        $expires = DateTimeHelper::toDateTime($record->expiresAt);

        if (!$expires) {
            return true;
        }

        return $expires <= new DateTime();
    }

    /**
     * A refresh can find the video under a new URL, such as a Vimeo video made unlisted or public, and saves it there.
     * The row it refreshed would stay expired and be refreshed on every read, so remove it. URLs it served then find
     * the new row under the usual rules for other URLs of a video.
     */
    private function _deleteReplacedRecord(VideoRecord $record, Video $fresh): void
    {
        if (!$fresh->id || !$fresh->url || (string)$record->videoUrl === $fresh->url) {
            return;
        }

        // `saveVideo()` finds its row through the database's collation, so only delete when it saved a different row.
        $savedId = VideoRecord::find()->select(['id'])->where(['videoUrl' => $fresh->url])->scalar();

        if ($savedId !== false && (int)$savedId !== (int)$record->id) {
            $record->delete();
        }
    }

    private function _markRevalidateFailure(VideoRecord $record, string $status, string $error): void
    {
        $record->status = $status;
        $record->lastError = StringHelper::truncate($error, 1000);
        // Short backoff — stay expired relative to full TTL, but avoid per-request refetch.
        $record->expiresAt = (new DateTime())->add(new DateInterval(self::REVALIDATE_BACKOFF));
        $record->save(false);
    }

    /** True when no enabled source, connected or not, recognises the URL's provider. */
    private function _isUnhandledUrl(string $videoUrl): bool
    {
        return !$this->_compatibleSourcesForUrl(
            VideoPicker::$plugin->getSources()->getAllEnabledSources(),
            $videoUrl,
        );
    }

    /**
     * Resolve a URL no source handles through the generic embed path, keeping the
     * snapshot in the shared video cache with the same expiry as provider videos.
     */
    private function _getGenericVideoByUrl(string $videoUrl, bool $clearCache, VideoPickerField $field): Video
    {
        // The video cache keys rows by URL in a 255-character column.
        if (mb_strlen($videoUrl) > 255) {
            $video = new Video(['url' => $videoUrl]);
            $video->addError('url', Craft::t('video-picker', 'Unable to find the video.'));

            return $video;
        }

        $record = $this->_findRecordByUrl($videoUrl);

        $previous = $record ? $this->_videoFromRecord($record) : null;

        // A row from a removed or disabled source may hold another account's private
        // metadata. Only generic rows are safe to serve without that source.
        if ($previous && !$previous->generic) {
            $previous = null;
        }

        if ($previous && !$clearCache && !$this->_recordIsExpired($record)) {
            return $previous;
        }

        $fresh = $this->_fetchGenericVideo($videoUrl, $clearCache || $previous !== null, $sourceUrl);

        // Aliases such as custom Vimeo URLs and short links resolve through the source for
        // the URL they land on, so that source's field restrictions still apply. The result
        // is cached under the source's own URL, which is also what the field stores.
        if ($sourceUrl !== null) {
            $video = $this->getVideoByUrl($sourceUrl, $clearCache, $field);

            // A generic copy saved before a source handled the URL would make every later read skip the cached page
            // lookup to refresh it. Remove it once the source has supplied the video, so a failed lookup keeps it (DATA-04).
            if ($previous && $video && !$video->hasErrors()) {
                $record->delete();
            }

            if (!$video) {
                $fresh->clearErrors('url');
                $fresh->addError('url', $this->getMissingVideoError($sourceUrl, $field));
            }

            return $video ?? $fresh;
        }

        if (!$fresh->hasErrors()) {
            $this->saveVideo($fresh);
            $fresh->cacheStatus = self::CACHE_OK;

            return $fresh;
        }

        if (!$previous) {
            return $fresh;
        }

        // Keep the last good snapshot so a provider outage doesn't block saving content.
        $error = (string)$fresh->getFirstError('url');
        $this->_markRevalidateFailure($record, self::CACHE_UNAVAILABLE, $error);
        $previous->cacheStatus = self::CACHE_UNAVAILABLE;
        $previous->cacheError = $error;

        return $previous;
    }

    /**
     * When the URL lands on a provider with an enabled source, `$sourceUrl` receives the URL
     * that source handles and the returned video carries an error instead of a generic embed.
     */
    private function _fetchGenericVideo(string $videoUrl, bool $bypassCache, ?string &$sourceUrl = null): Video
    {
        $sourceUrl = null;

        /* @var Settings $settings */
        $settings = VideoPicker::$plugin->getSettings();
        $cacheKey = $this->_embedCacheKey($videoUrl, $settings);

        if ($bypassCache) {
            Craft::$app->getCache()->delete($cacheKey);
        }

        // getEmbedData() applies the host policy, pinned client and iframe canonicalization.
        $data = $this->getEmbedData($videoUrl);

        // Payloads cached before the provider-markup flag existed can't be judged. Fetch once.
        if (!isset($data['error']) && !array_key_exists('hasProviderCode', $data)) {
            Craft::$app->getCache()->delete($cacheKey);
            $data = $this->getEmbedData($videoUrl);
        }

        $embedAttributes = isset($data['error']) ? null : $this->_playableEmbedAttributes($data);

        // Short links, aliases and redirects that land on a provider with an enabled
        // source must go through that source and its field restrictions instead.
        $sourceUrl = $this->_rememberEmbedSourceUrl($cacheKey, $embedAttributes, $this->_embedSourceUrl($data, $embedAttributes));

        if (!$embedAttributes || $sourceUrl !== null) {
            $video = new Video(['url' => $videoUrl]);
            $video->addError('url', Craft::t('video-picker', 'Unable to find the video.'));

            return $video;
        }

        $image = $this->_httpUrl($data['image'] ?? null);
        $thumbnail = array_filter([
            'url' => $image,
            'width' => is_numeric($data['imageWidth'] ?? null) ? (int)$data['imageWidth'] : null,
            'height' => is_numeric($data['imageHeight'] ?? null) ? (int)$data['imageHeight'] : null,
        ], static fn($value) => $value !== null);

        $publishedTime = $this->_stringOrNull($data['publishedTime'] ?? null);

        return new Video([
            'url' => $videoUrl,
            'generic' => true,
            'title' => $this->_stringOrNull($data['title'] ?? null),
            'description' => $this->_stringOrNull($data['description'] ?? null),
            'authorName' => $this->_stringOrNull($data['authorName'] ?? null),
            // Remote page metadata becomes CP link targets, so only http(s) URLs are kept.
            'authorUrl' => $this->_httpUrl($data['authorUrl'] ?? null),
            'date' => $publishedTime ? (DateTimeHelper::toDateTime($publishedTime) ?: null) : null,
            'thumbnails' => $image ? [$thumbnail] : [],
            'raw' => array_filter([
                'providerName' => $this->_stringOrNull($data['providerName'] ?? null),
                'providerUrl' => $this->_httpUrl($data['providerUrl'] ?? null),
                // Rendering uses this snapshot, so the player survives provider outages
                // and pages don't refetch the remote page.
                'embedAttributes' => $embedAttributes,
            ]),
        ]);
    }

    /**
     * The URL an enabled source handles for discovered embed data, preferring the final page
     * URL, then the provider's player.
     */
    private function _embedSourceUrl(array $data, ?array $embedAttributes): ?string
    {
        foreach ($embedAttributes ? [$data['url'] ?? null, $embedAttributes['src']] : [] as $candidate) {
            if (is_string($candidate) && !$this->_isUnhandledUrl($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Discovery is only cached briefly, so keep the source URL it last found for Video Cache Duration. When the page
     * can't be fetched, an alias such as a Vimeo custom URL still reaches the source's saved video.
     */
    private function _rememberEmbedSourceUrl(string $cacheKey, ?array $embedAttributes, ?string $sourceUrl): ?string
    {
        $cache = Craft::$app->getCache();
        $remembered = $cache->get($cacheKey . ':source');

        // Only a playable player says where the URL lands now. A page that's down, or answers with an error status
        // and so has no player, keeps the last answer.
        if (!$embedAttributes) {
            return is_string($remembered) && !$this->_isUnhandledUrl($remembered) ? $remembered : null;
        }

        if ($sourceUrl === null && $remembered !== false) {
            $cache->delete($cacheKey . ':source');
        } elseif ($sourceUrl !== null && $remembered !== $sourceUrl) {
            $inTransaction = Transaction::isOpen();
            $cache->set($cacheKey . ':source', $sourceUrl, $this->_getCacheDuration());

            // Craft only logs a failed cache write, and the cache can be in this database.
            Transaction::assertStillOpen($inTransaction);
        }

        return $sourceUrl;
    }

    /** Stored iframe attributes, re-checked so an edited snapshot can't inject markup. */
    private function _genericVideoEmbedAttributes(Video $video): ?array
    {
        $stored = $video->generic ? ($video->raw['embedAttributes'] ?? null) : null;

        if (!is_array($stored) || !($src = $this->_httpUrl($stored['src'] ?? null))) {
            return null;
        }

        $attributes = ['src' => $src];

        foreach (self::EMBED_IFRAME_ATTRIBUTES as $attribute) {
            $value = $stored[$attribute] ?? null;

            if ($attribute === 'sandbox' || !is_scalar($value)) {
                continue;
            }

            $attributes[$attribute] = $attribute === 'allowfullscreen' ? true : (string)$value;
        }

        return $attributes;
    }

    /**
     * Attributes of the provider-supplied iframe after canonicalization, or null for
     * synthesized page frames and sandboxed widgets.
     */
    private function _playableEmbedAttributes(array $data): ?array
    {
        $code = trim((string)($data['code'] ?? ''));

        if (empty($data['hasProviderCode']) || !str_starts_with($code, '<iframe')) {
            return null;
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            // Declare the charset, as `_canonicalizeEmbedCode()` does, so non-ASCII attributes aren't garbled.
            $document->loadHTML(
                '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $code . '</body></html>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $iframe = $document->getElementsByTagName('iframe')->item(0);

        if (!$iframe instanceof DOMElement || $iframe->hasAttribute('sandbox')) {
            return null;
        }

        $src = $this->_httpUrl($iframe->getAttribute('src'));

        if (!$src) {
            return null;
        }

        $attributes = ['src' => $src];

        foreach (self::EMBED_IFRAME_ATTRIBUTES as $attribute) {
            if ($attribute === 'sandbox' || !$iframe->hasAttribute($attribute)) {
                continue;
            }

            $attributes[$attribute] = $attribute === 'allowfullscreen' ? true : $iframe->getAttribute($attribute);
        }

        return $attributes;
    }

    private function _httpUrl(mixed $value): ?string
    {
        $value = $this->_stringOrNull($value);

        if ($value === null || !filter_var($value, FILTER_VALIDATE_URL)) {
            return null;
        }

        return in_array(strtolower((string)parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true) ? $value : null;
    }

    private function _stringOrNull(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }

    /**
     * Sources that can parse this URL using the same provider grammar as a live fetch.
     */
    private function _compatibleSourcesForUrl(array $sources, string $videoUrl): array
    {
        return array_values(array_filter(
            $sources,
            static fn(SourceInterface $source) => (bool)$source->getVideoIdFromUrl($videoUrl),
        ));
    }

    /**
     * Template lookups keep the handle of the source that saved a snapshot. Once that source is deleted, or no longer
     * handles the URL, use a current source that does, as field lookups do. With none, the snapshot is unchanged.
     */
    private function _rebindTemplateSnapshot(Video $video, array $sources, string $videoUrl): void
    {
        // Look the source up here rather than through `Video::getSource()`, which keeps the first source it finds.
        $source = $video->sourceHandle ? VideoPicker::$plugin->getSources()->getSourceByHandle($video->sourceHandle) : null;

        if ($source?->getVideoIdFromUrl($videoUrl)) {
            return;
        }

        if ($compatible = $this->_compatibleSourcesForUrl($sources, $videoUrl)) {
            $video->sourceHandle = $compatible[0]->handle;
        }
    }

    /**
     * Keep the cached stamp when that source is still allowed; otherwise use the first compatible source.
     */
    private function _preferredSourceHandle(array $compatible, ?string $cachedHandle): string
    {
        if ($cachedHandle) {
            foreach ($compatible as $source) {
                if ($source->handle === $cachedHandle) {
                    return $cachedHandle;
                }
            }
        }

        return $compatible[0]->handle;
    }

}
