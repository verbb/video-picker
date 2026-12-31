<?php
namespace verbb\videopicker\services;

use verbb\videopicker\VideoPicker;
use verbb\videopicker\sources as sourceTypes;
use verbb\videopicker\base\OAuthSource;
use verbb\videopicker\base\SourceInterface;
use verbb\videopicker\events\SourceEvent;
use verbb\videopicker\records\Source as SourceRecord;

use verbb\videopicker\fields\VideoPickerField;

use Craft;
use craft\base\Field;
use craft\base\MemoizableArray;
use craft\db\Query;
use craft\errors\MissingComponentException;
use craft\events\RegisterComponentTypesEvent;
use craft\helpers\ArrayHelper;
use craft\helpers\Component as ComponentHelper;
use craft\helpers\Json;

use yii\base\Component;
use yii\base\Event;
use yii\base\InvalidConfigException;

use verbb\auth\Auth;
use verbb\auth\events\TokenEvent;
use verbb\auth\services\Tokens;

use Closure;
use Exception;
use Throwable;
use WeakMap;

class Sources extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_REGISTER_SOURCE_TYPES = 'registerSourceTypes';
    public const EVENT_BEFORE_SAVE_SOURCE = 'beforeSaveSource';
    public const EVENT_AFTER_SAVE_SOURCE = 'afterSaveSource';
    public const EVENT_BEFORE_DELETE_SOURCE = 'beforeDeleteSource';
    public const EVENT_AFTER_DELETE_SOURCE = 'afterDeleteSource';


    // Properties
    // =========================================================================

    private ?MemoizableArray $_sources = null;
    private ?array $_overrides = null;

    /** Request-local usability of loaded OAuth sources, which otherwise query their token on every check. */
    private ?WeakMap $_usableOAuthSources = null;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        // Connecting or disconnecting a source saves or deletes its token, which changes its usability.
        $clearUsable = function(TokenEvent $event): void {
            if (!$event->token || $event->token->ownerHandle === 'video-picker') {
                $this->_usableOAuthSources = null;
            }
        };

        Event::on(Tokens::class, Tokens::EVENT_AFTER_SAVE_TOKEN, $clearUsable);
        Event::on(Tokens::class, Tokens::EVENT_AFTER_DELETE_TOKEN, $clearUsable);
    }

    public function getAllSourceTypes(): array
    {
        $sourceTypes = [
            sourceTypes\YouTube::class,
            sourceTypes\Vimeo::class,
            sourceTypes\BunnyStream::class,
            sourceTypes\CloudflareStream::class,
            sourceTypes\Dailymotion::class,
            sourceTypes\Mux::class,
            sourceTypes\SproutVideo::class,
            sourceTypes\Wistia::class,
        ];

        $event = new RegisterComponentTypesEvent([
            'types' => $sourceTypes,
        ]);

        $this->trigger(self::EVENT_REGISTER_SOURCE_TYPES, $event);

        return $event->types;
    }

    public function createSource(mixed $config, bool $applyOverrides = true): SourceInterface
    {
        $handle = $config['handle'] ?? null;
        $settings = $config['settings'] ?? [];

        // Allow config settings to override source settings
        if ($applyOverrides && $handle && $settings) {
            $configOverrides = $this->_overridesForType($this->getSourceOverrides($handle), $config['type'] ?? null);

            if ($configOverrides) {
                if (is_string($settings)) {
                    $settings = Json::decode($settings);
                }

                $config['settings'] = array_merge($settings, $configOverrides);
            }
        }

        try {
            return ComponentHelper::createComponent($config, SourceInterface::class);
        } catch (MissingComponentException|InvalidConfigException $e) {
            $config['errorMessage'] = $e->getMessage();
            $config['expectedType'] = $config['type'];
            unset($config['type']);

            // The provider's own settings stay in `settings`, but Available Fields applies to every source.
            $settings = Json::decodeIfJson($config['settings'] ?? []);

            if (is_array($settings) && array_key_exists('fields', $settings)) {
                $config['fields'] = $settings['fields'];
            }

            return new sourceTypes\MissingSource($config);
        }
    }

    public function getAllSources(): array
    {
        return $this->_sources()->all();
    }

    public function getAllEnabledSources(): array
    {
        return $this->_sources()->where('enabled', true)->all();
    }

    public function getAllConfiguredSources(): array
    {
        $sources = [];

        foreach ($this->getAllEnabledSources() as $source) {
            if ($source->isConfigured()) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    /**
     * Enabled sources available for a Video Picker field.
     *
     * Each source’s `fields` setting: `*` / null → all fields; `[]` → none;
     * otherwise a list of field UIDs.
     *
     * @param bool $usableOnly When true (default), only sources that are configured and
     *                         ready to use (OAuth connected, or credentials saved).
     * @return SourceInterface[]
     */
    public function getSourcesForField(?Field $field, bool $usableOnly = true): array
    {
        $allSources = $this->getAllEnabledSources();

        if (!$field instanceof VideoPickerField) {
            $sources = $allSources;
        } else {
            $sources = [];

            foreach ($allSources as $source) {
                if ($source->isAvailableForField($field)) {
                    $sources[] = $source;
                }
            }
        }

        if (!$usableOnly) {
            return $sources;
        }

        // Explorer + URL resolve need a live provider session — not merely enabled.
        return array_values(array_filter(
            $sources,
            fn(SourceInterface $source) => $this->_isUsable($source),
        ));
    }

    /** The error for a video that can't be loaded because its source isn't connected. */
    public function getNotConnectedError(SourceInterface $source): string
    {
        return Craft::t('video-picker', '“{source}” isn’t connected, so its videos can’t be loaded. Someone who manages sources needs to connect it.', [
            'source' => Craft::t('site', (string)$source->name),
        ]);
    }

    public function getSourceByHandleForField(string $handle, ?Field $field): ?SourceInterface
    {
        $source = $this->getSourceByHandle($handle);

        if (!$source) {
            return null;
        }

        foreach ($this->getSourcesForField($field) as $allowed) {
            if ($allowed->handle === $source->handle) {
                return $source;
            }
        }

        return null;
    }

    public function getAllSourcesByParams(array $params): array
    {
        $limit = ArrayHelper::remove($params, 'limit');

        $query = $this->_createSourceQuery()->where($params)->limit($limit)->all();

        return array_map(function($result) {
            return $this->createSource($result);
        }, $query);
    }

    public function getSourceById(int $id, bool $enabledOnly = false, bool $connectedOnly = false): ?SourceInterface
    {
        $source = $this->_sources()->firstWhere('id', $id);

        if ($source && (($enabledOnly && !$source->enabled) || ($connectedOnly && !$source->isConnected()))) {
            return null;
        }

        return $source;
    }

    /**
     * Returns the database representation without config/video-picker.php overrides.
     */
    public function getStoredSourceById(int $id): ?SourceInterface
    {
        $result = $this->_createSourceQuery()
            ->where(['id' => $id])
            ->one();

        return $result ? $this->createSource($result, false) : null;
    }

    public function getSourceByHandle(string $handle, bool $enabledOnly = false, bool $connectedOnly = false): ?SourceInterface
    {
        $source = $this->_sources()->firstWhere('handle', $handle, true);

        if ($source && (($enabledOnly && !$source->enabled) || ($connectedOnly && !$source->isConnected()))) {
            return null;
        }

        return $source;
    }

    public function getSourceByParams(array $params): ?SourceInterface
    {
        $params['limit'] = 1;

        return $this->getAllSourcesByParams($params)[0] ?? null;
    }

    /**
     * `$settingsForPersistence` replaces the settings stored for the source. Pass a closure to
     * build them from the source after `beforeSaveSource` listeners have changed it.
     */
    public function saveSource(SourceInterface $source, bool $runValidation = true, array|Closure|null $settingsForPersistence = null): bool
    {
        $isNewSource = !$source->id;

        // Fire a 'beforeSaveSource' event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_SAVE_SOURCE)) {
            $this->trigger(self::EVENT_BEFORE_SAVE_SOURCE, new SourceEvent([
                'source' => $source,
                'isNew' => $isNewSource,
            ]));
        }

        if ($runValidation && !$source->validate()) {
            Craft::info('Source not saved due to validation error.', __METHOD__);

            return false;
        }

        if ($settingsForPersistence instanceof Closure) {
            $settingsForPersistence = $settingsForPersistence($source);
        }

        $sourceRecord = $this->_getSourceRecordById($source->id);
        $type = $this->_typeForPersistence($source, $sourceRecord);

        if ($source instanceof sourceTypes\MissingSource && $type === $sourceRecord->type) {
            // The form can't show the settings of a missing provider, so keep them as stored. Available Fields is the
            // only setting that can have changed.
            $storedSettings = Json::decodeIfJson($sourceRecord->settings);
            $settingsForPersistence = array_merge(is_array($storedSettings) ? $storedSettings : [], ['fields' => $source->fields]);
        }

        // Config owns its overridden keys. Keep their underlying database values
        // (or no value for new sources) instead of serialising the effective model.
        $settings = $this->_settingsForPersistence(
            $source,
            $sourceRecord,
            $settingsForPersistence ?? $source->settings,
        );

        // The stored source as it was, so its connection status can carry over below.
        $previousSource = $isNewSource ? null : $this->createSource($sourceRecord->getAttributes());
        $previousHandle = $sourceRecord->handle;
        $previousType = $sourceRecord->type;
        $previousSettings = $sourceRecord->settings;

        if (is_string($previousSettings)) {
            $previousSettings = Json::decode($previousSettings) ?: [];
        }

        if (!is_array($previousSettings)) {
            $previousSettings = [];
        }

        $sourceRecord->name = $source->name;
        $sourceRecord->handle = $source->handle;
        $sourceRecord->enabled = $this->_enabledForPersistence($source, $sourceRecord, $previousHandle);
        $sourceRecord->type = $type;
        $sourceRecord->settings = $settings;

        if ($isNewSource) {
            $maxSortOrder = (new Query())
                ->from(['{{%video_picker_sources}}'])
                ->max('[[sortOrder]]');

            $sourceRecord->sortOrder = $maxSortOrder ? $maxSortOrder + 1 : 1;
        }

        // Persist a rename together with its cached video references, so template
        // output cannot be left pointing at a source handle that no longer exists.
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            $sourceRecord->save(false);

            if (!$isNewSource && $previousType !== $type) {
                // A new provider must establish its own connection, even when the
                // source keeps the same identity and field assignments.
                Auth::getInstance()->getTokens()->deleteTokenByOwnerReference('video-picker', $source->id);

                // The new provider can't render the previous provider's snapshots, so leave them without a source
                // until a current source resolves their URL.
                VideoPicker::$plugin->getVideos()->renameSourceHandle($previousHandle, null);
            }

            if (!$isNewSource && ($previousSettings['fields'] ?? null) != ($settings['fields'] ?? null)) {
                // The source may have saved private videos with another account, for fields that could use it then.
                // Without a source, they're checked with the provider again before any other field can show them.
                VideoPicker::$plugin->getVideos()->renameSourceHandle($previousHandle, null, true);
            }

            if (!$isNewSource && $previousHandle !== $source->handle) {
                VideoPicker::$plugin->getVideos()->renameSourceHandle($previousHandle, $source->handle);
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        if (!$source->id) {
            $source->id = $sourceRecord->id;
        }

        // A source built from the edit form has no UID, which its cached provider responses are tagged with.
        $source->uid = $source->uid ?: $sourceRecord->uid;

        // Clear request memo so Available Fields changes apply immediately.
        $this->_sources = null;

        // Credentials / provider settings change: drop explorer section blob + API cache (D04).
        // Available Fields alone does not affect collections — ignore `fields` for this check.
        if (!$isNewSource) {
            $newSettings = is_array($settings) ? $settings : [];
            $prevComparable = $previousSettings;
            $newComparable = $newSettings;
            unset($prevComparable['fields'], $newComparable['fields']);

            if ($previousType !== $type || $prevComparable != $newComparable) {
                // A source built from the edit form has no cache of its own, so the connection
                // status comes from the stored source. It's dropped when the credentials changed.
                $source->keepConnectionCache($previousSource);
                $source->clearExplorerCache();
            }
        }

        // Fire an 'afterSaveSource' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_SAVE_SOURCE)) {
            $this->trigger(self::EVENT_AFTER_SAVE_SOURCE, new SourceEvent([
                'source' => $source,
                'isNew' => $isNewSource,
            ]));
        }

        return true;
    }

    public function reorderSources(array $sourceIds): bool
    {
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            foreach ($sourceIds as $sourceOrder => $sourceId) {
                $sourceRecord = $this->_getSourceRecordById($sourceId);
                $sourceRecord->sortOrder = $sourceOrder + 1;
                $sourceRecord->save();
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        return true;
    }

    public function getSourceOverrides(string $handle): array
    {
        if ($this->_overrides === null) {
            $this->_overrides = Craft::$app->getConfig()->getConfigFromFile('video-picker');
        }

        return $this->_overrides['sources'][$handle] ?? [];
    }

    public function deleteSourceById(int $sourceId): bool
    {
        $source = $this->getSourceById($sourceId);

        if (!$source) {
            return false;
        }

        return $this->deleteSource($source);
    }

    public function deleteSource(SourceInterface $source): bool
    {
        // Fire a 'beforeDeleteSource' event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_DELETE_SOURCE)) {
            $this->trigger(self::EVENT_BEFORE_DELETE_SOURCE, new SourceEvent([
                'source' => $source,
            ]));
        }

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            // Drop OAuth tokens + tagged provider cache before the row goes away.
            if ($source::supportsConnection()) {
                Auth::getInstance()->getTokens()->deleteTokenByOwnerReference('video-picker', $source->id);
            }

            $source->clearLocalCache();

            // A later source can reuse the handle for another provider, so leave the snapshots without a source until
            // a current source resolves their URL.
            VideoPicker::$plugin->getVideos()->renameSourceHandle($source->handle, null);

            Craft::$app->getDb()->createCommand()
                ->delete('{{%video_picker_sources}}', ['id' => $source->id])
                ->execute();

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        // Clear request memo first, so `afterDeleteSource` listeners don't get the deleted source from the service.
        $this->_sources = null;

        // Fire an 'afterDeleteSource' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_DELETE_SOURCE)) {
            $this->trigger(self::EVENT_AFTER_DELETE_SOURCE, new SourceEvent([
                'source' => $source,
            ]));
        }

        return true;
    }


    // Private Methods
    // =========================================================================

    private function _isUsable(SourceInterface $source): bool
    {
        // Only OAuth sources pay a query here. Other sources keep their connection state on
        // the model, which connection checks update in place, so they're always asked directly.
        if (!$source instanceof OAuthSource) {
            return $source->isUsable();
        }

        $this->_usableOAuthSources ??= new WeakMap();

        return $this->_usableOAuthSources[$source] ??= $source->isUsable();
    }

    /**
     * Overrides are matched by handle, so they can outlive a change of provider or name a source of another
     * provider. Leave out the settings this provider doesn't have, as setting an unknown property throws.
     */
    private function _overridesForType(array $overrides, ?string $type): array
    {
        if (!$overrides) {
            return [];
        }

        try {
            $source = ComponentHelper::createComponent((string)$type, SourceInterface::class);
        } catch (MissingComponentException|InvalidConfigException) {
            // `createSource()` fails the same way, and returns a placeholder for the missing provider.
            return $overrides;
        }

        // Not `settingsAttributes()`, which leaves out shared properties such as `enabled` that config can override.
        return array_filter($overrides, fn($name) => $source->canSetProperty($name), ARRAY_FILTER_USE_KEY);
    }

    private function _settingsForPersistence(SourceInterface $source, SourceRecord $sourceRecord, array $settings): array
    {
        $handles = array_values(array_unique(array_filter(
            [$sourceRecord->handle, $source->handle],
            static fn($handle): bool => is_string($handle) && $handle !== '',
        )));
        $overrideKeys = [];

        foreach ($handles as $handle) {
            $overrideKeys = array_merge($overrideKeys, array_keys($this->getSourceOverrides($handle)));
        }

        if ($overrideKeys === []) {
            return $settings;
        }

        $storedSettings = Json::decodeIfJson($sourceRecord->settings);

        if (!is_array($storedSettings)) {
            $storedSettings = [];
        }

        $sameProvider = !$sourceRecord->type || $sourceRecord->type === $this->_typeForPersistence($source, $sourceRecord);

        foreach (array_unique($overrideKeys) as $attribute) {
            if ($sameProvider && array_key_exists($attribute, $storedSettings)) {
                $settings[$attribute] = $storedSettings[$attribute];
            } else {
                unset($settings[$attribute]);
            }
        }

        return $settings;
    }

    /**
     * A config `enabled` override replaces the posted value on the model, so for existing
     * sources keep the stored value, as for other overridden keys. Removing the override
     * then restores the source's own state. Call it before the record's `enabled` is set,
     * and pass the record's handle from before it changed.
     */
    private function _enabledForPersistence(SourceInterface $source, SourceRecord $sourceRecord, ?string $previousHandle): ?bool
    {
        if ($sourceRecord->getIsNewRecord()) {
            return $source->enabled;
        }

        foreach ([$previousHandle, $source->handle] as $handle) {
            if (is_string($handle) && $handle !== '' && array_key_exists('enabled', $this->getSourceOverrides($handle))) {
                return (bool)$sourceRecord->enabled;
            }
        }

        return $source->enabled;
    }

    /**
     * A `MissingSource` stands in for a provider whose class can't be loaded. Keep the stored provider for it, so the
     * source works again once the class is back. Call it before the record's `type` is set.
     */
    private function _typeForPersistence(SourceInterface $source, SourceRecord $sourceRecord): string
    {
        if ($source instanceof sourceTypes\MissingSource && $sourceRecord->type === $source->expectedType) {
            return $sourceRecord->type;
        }

        return get_class($source);
    }

    private function _sources(): MemoizableArray
    {
        if (!isset($this->_sources)) {
            $sources = [];

            foreach ($this->_createSourceQuery()->all() as $result) {
                $sources[] = $this->createSource($result);
            }

            $this->_sources = new MemoizableArray($sources);
        }

        return $this->_sources;
    }

    private function _createSourceQuery(): Query
    {
        return (new Query())
            ->select([
                'id',
                'name',
                'handle',
                'enabled',
                'type',
                'settings',
                'sortOrder',
                'cache',
                'dateCreated',
                'dateUpdated',
                'uid',
            ])
            ->from(['{{%video_picker_sources}}'])
            ->orderBy(['sortOrder' => SORT_ASC]);
    }

    private function _getSourceRecordById(?int $sourceId = null): ?SourceRecord
    {
        if ($sourceId !== null) {
            $sourceRecord = SourceRecord::findOne(['id' => $sourceId]);

            if (!$sourceRecord) {
                throw new Exception(Craft::t('video-picker', 'No source exists with the ID “{id}”.', ['id' => $sourceId]));
            }
        } else {
            $sourceRecord = new SourceRecord();
        }

        return $sourceRecord;
    }

}
