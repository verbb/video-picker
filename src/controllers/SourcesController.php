<?php
namespace verbb\videopicker\controllers;

use verbb\videopicker\VideoPicker;
use verbb\videopicker\helpers\Plugin as PluginHelper;
use verbb\videopicker\helpers\SourceSecurity;
use verbb\videopicker\base\CredentialSourceInterface;
use verbb\videopicker\base\OAuthSource;
use verbb\videopicker\base\SourceInterface;
use verbb\videopicker\errors\ProviderException;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\sources\MissingSource;

use Craft;
use craft\helpers\ArrayHelper;
use craft\helpers\Json;
use craft\web\Controller;
use craft\web\ErrorHandler;

use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use Throwable;

use verbb\base\helpers\EnvironmentSettings;
use verbb\base\models\EnvironmentSettingsViolation;

class SourcesController extends Controller
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission('videoPicker-sources');

        return true;
    }

    public function actionIndex(): Response
    {
        $sources = VideoPicker::$plugin->getSources()->getAllSources();

        return $this->renderTemplate('video-picker/sources', [
            'sources' => $sources,
        ]);
    }

    public function actionEdit(?string $handle = null, ?SourceInterface $source = null): Response
    {
        $sourcesService = VideoPicker::$plugin->getSources();

        if ($source === null) {
            if ($handle !== null) {
                $source = $sourcesService->getSourceByHandle($handle);

                if ($source === null) {
                    throw new NotFoundHttpException('Source not found');
                }
            }
        } elseif ($source->id && ($storedSource = $sourcesService->getSourceById($source->id))) {
            // A refused save comes back here as the posted source, which only has what's on the form. Show the stored
            // dates and connection status with it. The status only counts while the credentials still match.
            $source->cache = $storedSource->cache;
            $source->dateCreated = $storedSource->dateCreated;
            $source->dateUpdated = $storedSource->dateUpdated;
        }

        $allSourceTypes = $sourcesService->getAllSourceTypes();

        $sourceInstances = [];
        $sourceOptions = [];

        foreach ($allSourceTypes as $sourceType) {
            /** @var SourceInterface $sourceInstance */
            $sourceInstance = Craft::createObject($sourceType);

            if ($source === null) {
                $source = $sourceInstance;
            }

            $sourceInstances[$sourceType] = $sourceInstance;

            $sourceOptions[] = [
                'value' => $sourceType,
                'label' => $sourceInstance::displayName(),
            ];
        }

        $currentSourceType = $source instanceof MissingSource ? $source->expectedType : get_class($source);

        // A saved source's provider can be unregistered, or its class missing. Keep it selected, as the browser would
        // otherwise select the first provider and saving would switch the source to it.
        if (!isset($sourceInstances[$currentSourceType])) {
            $allSourceTypes[] = $currentSourceType;
            $sourceInstances[$currentSourceType] = $source;
            $sourceOptions[] = [
                'value' => $currentSourceType,
                'label' => $source::displayName(),
            ];
        }

        // Sort them by name
        ArrayHelper::multisort($sourceOptions, 'label');

        if ($handle && $sourcesService->getSourceByHandle($handle)) {
            $title = trim($source->name) ?: Craft::t('video-picker', 'Edit Source');
        } else {
            $title = Craft::t('video-picker', 'Create a new source');
        }

        if ($source->id && $source->supportsConnection()) {
            PluginHelper::registerSourceConnectAssets();
        }

        // After a refused save, the form can have a connection that isn't saved, and Connect only uses the saved one.
        $savedSource = $source->id ? $sourcesService->getSourceById($source->id) : null;
        $connectionUnsaved = $savedSource && SourceSecurity::connectionDiffers($source, $savedSource);

        return $this->renderTemplate('video-picker/sources/_edit', [
            'title' => $title,
            'source' => $source,
            'connectionUnsaved' => $connectionUnsaved,
            'sourceOptions' => $sourceOptions,
            'sourceInstances' => $sourceInstances,
            'sourceTypes' => $allSourceTypes,
            'currentSourceType' => $currentSourceType,
            'fieldOptions' => $this->_videoPickerFieldOptions(),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $sourcesService = VideoPicker::$plugin->getSources();
        $sourceId = $this->request->getParam('sourceId') ?: null;
        $type = $this->request->getParam('type');
        $oldSource = null;
        $storedSource = null;

        if ($sourceId) {
            $oldSource = $sourcesService->getSourceById($sourceId);
            $storedSource = $sourcesService->getStoredSourceById($sourceId);

            if (!$oldSource || !$storedSource) {
                throw new BadRequestHttpException("Invalid source ID: $sourceId");
            }
        }

        // Available Fields lives on the source (not the field) so prod can grant fields without PC.
        $fields = $this->request->getBodyParam('fields', $oldSource->fields ?? '*');

        if ($fields === '') {
            // Craft posts an empty string when every checkbox, including All, is unchecked.
            $fields = [];
        }

        $source = $sourcesService->createSource([
            'id' => $sourceId,
            'type' => $type,
            'name' => $this->request->getParam('name'),
            'handle' => $this->request->getParam('handle'),
            'enabled' => (bool)$this->request->getParam('enabled'),
            'fields' => $fields,
            'settings' => $this->_postedSettings((string)$type),
        ]);

        $canManageSourceCredentials = Craft::$app->getUser()->checkPermission(VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION);
        $responseSource = $canManageSourceCredentials ? $source : SourceSecurity::redactedSource($source);
        $sourceToSave = $source;

        if ($oldSource && !$canManageSourceCredentials) {
            $sourceToSave = SourceSecurity::prepareDelegatedSource($source, $oldSource);
        }

        if (!$this->_validateDelegatedSourceChange($sourceToSave, $oldSource)) {
            $this->_copySaveErrors($sourceToSave, $responseSource);

            return $this->asModelFailure($responseSource, Craft::t('video-picker', 'Couldn’t save source.'), 'source');
        }

        // Delegated managers can't change credentials or references at all, so only credential managers need this.
        if ($canManageSourceCredentials && ($violation = $this->_environmentSettingsViolation((string)$type, $sourceToSave, $storedSource, [$storedSource?->handle, $sourceToSave->handle]))) {
            $responseSource->addError($violation->getAttribute() ?? 'type', $this->_environmentSettingsMessage($violation));

            return $this->asModelFailure($responseSource, Craft::t('video-picker', 'Couldn’t save source.'), 'source');
        }

        $settingsForPersistence = null;

        if ($storedSource && !$canManageSourceCredentials) {
            // Resolve after `beforeSaveSource`, so listener changes to ordinary settings are
            // saved, while protected settings still come from the stored source.
            $settingsForPersistence = fn(SourceInterface $source): array => SourceSecurity::settingsForPersistence($source, $storedSource);
        }

        if (!$sourcesService->saveSource($sourceToSave, true, $settingsForPersistence)) {
            $this->_copySaveErrors($sourceToSave, $responseSource);

            return $this->asModelFailure($responseSource, Craft::t('video-picker', 'Couldn’t save source.'), 'source');
        }

        $responseSource->id = $sourceToSave->id;

        $message = $this->_clientChanged($sourceToSave, $oldSource)
            ? Craft::t('video-picker', 'Source saved. Its client ID changed, so disconnect the source and connect it again.')
            : Craft::t('video-picker', 'Source saved.');

        return $this->asModelSuccess($responseSource, $message, 'source');
    }

    public function actionCheckConnection(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION);
        $this->requireAcceptsJson();

        $sourceId = (int)$this->request->getParam('sourceId');
        $type = (string)$this->request->getParam('type');

        if (!$sourceId) {
            return $this->asFailure(Craft::t('video-picker', 'No source exists with the ID “{id}”.', ['id' => $sourceId]));
        }

        $source = VideoPicker::$plugin->getSources()->getSourceById($sourceId);

        if (!$source) {
            return $this->asFailure(Craft::t('video-picker', 'No source exists with the ID “{id}”.', ['id' => $sourceId]));
        }

        // Merge posted provider settings so Refresh reflects unsaved form values (Formie pattern).
        $settings = $this->_postedSettings($type);

        if ($type) {
            $source = VideoPicker::$plugin->getSources()->createSource([
                'id' => $source->id,
                'name' => $this->request->getParam('name', $source->name),
                'handle' => $this->request->getParam('handle', $source->handle),
                'enabled' => (bool)$this->request->getParam('enabled', $source->enabled),
                'fields' => $source->fields,
                'type' => $type,
                'settings' => array_merge($source->getSettings(), $settings),
                'cache' => $source->cache,
                'uid' => $source->uid,
            ]);

            $storedSource = VideoPicker::$plugin->getSources()->getStoredSourceById($sourceId);

            // The check uses this unsaved source, so check what was posted before it connects. `createSource()` only
            // applied the posted handle's config overrides, so only those keys replace posted values here.
            if ($violation = $this->_environmentSettingsViolation($type, $source, $storedSource, [$source->handle])) {
                return $this->asFailure($this->_environmentSettingsMessage($violation));
            }
        }

        if (!$source::supportsConnection() || $source::supportsOAuthConnection()) {
            return $this->asFailure(Craft::t('video-picker', 'This source does not support credential refresh.'));
        }

        if (!$source->isConfigured()) {
            return $this->asFailure(Craft::t('video-picker', 'Provider credentials are not configured.'));
        }

        PluginHelper::closeSession();

        try {
            $success = $source->checkConnection(false);

            if (!$success) {
                return $this->asFailure(Craft::t('video-picker', 'Unable to connect to the provider.'));
            }

            return $this->asJson([
                'success' => true,
            ]);
        } catch (ProviderException $e) {
            $errorHandler = Craft::$app->getErrorHandler();

            // Outside devMode, Craft replaces an exception's message with "A server error occurred.", which hides why
            // the provider refused. Show the provider's reason instead, and leave the full exception to Craft when it
            // would show the details anyway.
            if ($errorHandler instanceof ErrorHandler && $errorHandler->showExceptionDetails()) {
                throw $e;
            }

            $errorHandler->logException($e);

            return $this->asFailure($e->getReason());
        } catch (Throwable $e) {
            throw $e;
        }
    }

    public function actionReorder(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $sourceIds = Json::decode($this->request->getRequiredBodyParam('ids'));
        VideoPicker::$plugin->getSources()->reorderSources($sourceIds);

        return $this->asSuccess();
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();

        $sourceId = $this->request->getBodyParam('id') ?? $this->request->getRequiredBodyParam('sourceId');

        VideoPicker::$plugin->getSources()->deleteSourceById($sourceId);

        return $this->asSuccess();
    }

    // Private Methods
    // =========================================================================

    /**
     * @return array{label: string, value: string}[]
     */
    private function _videoPickerFieldOptions(): array
    {
        $options = [];

        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if (!$field instanceof VideoPickerField || !$field->uid) {
                continue;
            }

            $options[] = [
                'label' => $field->name . ' (' . $field->handle . ')',
                'value' => $field->uid,
            ];
        }

        ArrayHelper::multisort($options, 'label');

        return $options;
    }

    /**
     * Delegated managers get a redacted copy back, which needs the saved source's errors. Credential managers get the
     * saved source itself, which already holds them, so copying would list every error twice.
     */
    private function _copySaveErrors(SourceInterface $source, SourceInterface $responseSource): void
    {
        if ($responseSource !== $source) {
            $responseSource->addErrors($source->getErrors());
        }
    }

    private function _validateDelegatedSourceChange(SourceInterface $source, ?SourceInterface $original): bool
    {
        if (Craft::$app->getUser()->checkPermission(VideoPicker::MANAGE_SOURCE_CREDENTIALS_PERMISSION)) {
            return true;
        }

        return SourceSecurity::validateDelegatedChange($source, $original);
    }

    /**
     * Whether a connected source now uses a different OAuth app. Its token belongs to the previous one, and is kept so
     * its videos stay on the site, but the provider refuses to renew it. Replacing only the secret doesn't affect it.
     */
    private function _clientChanged(SourceInterface $source, ?SourceInterface $original): bool
    {
        return $source instanceof OAuthSource
            && $original instanceof OAuthSource
            && $source->isConnected()
            && $original->getClientId()
            && $source->getClientId()
            && $source->getClientId() !== $original->getClientId();
    }

    /**
     * Creating a source also accepts its settings as a JSON string, so decode them once here. That way, what's checked
     * is always what's saved.
     */
    private function _postedSettings(string $type): array
    {
        $settings = $this->request->getParam("types.$type");

        if (is_string($settings)) {
            $settings = Json::decodeIfJson($settings);
        }

        return is_array($settings) ? $settings : [];
    }

    /**
     * Credential managers who aren't admins can type credentials, but only admins can point a setting at an
     * environment variable, because resolved values reach embed URLs, CP labels and OAuth authorize URLs. Posted
     * settings are compared with the database values, not config overrides, since overrides are never saved from
     * the form.
     */
    private function _environmentSettingsViolation(string $type, SourceInterface $source, ?SourceInterface $storedSource, array $overrideHandles): ?EnvironmentSettingsViolation
    {
        $posted = $this->_postedSettings($type);

        // Config overrides replace posted values for their keys, so a reference the form shows from config isn't one
        // the user added.
        foreach (array_unique(array_filter($overrideHandles)) as $handle) {
            $posted = array_diff_key($posted, VideoPicker::$plugin->getSources()->getSourceOverrides($handle));
        }

        $stored = $storedSource?->getSettings() ?? [];

        $credentials = $storedSource instanceof CredentialSourceInterface
            ? $storedSource->getCredentialAttributes()
            : array_keys(array_filter($stored, fn($value) => EnvironmentSettings::containsReference($value)));

        // A new provider only carries over credentials it shares a setting name with.
        $credentials = array_values(array_intersect($credentials, array_keys($source->getSettings())));
        $providerChanged = $storedSource !== null && get_class($storedSource) !== get_class($source);

        return EnvironmentSettings::violation($posted, $stored, $credentials, false, $providerChanged);
    }

    private function _environmentSettingsMessage(EnvironmentSettingsViolation $violation): string
    {
        return $violation->reason === EnvironmentSettingsViolation::REFERENCE
            ? Craft::t('video-picker', 'Only admins can use environment variables here.')
            : Craft::t('video-picker', 'Enter the credentials again after changing where this connects.');
    }
}
