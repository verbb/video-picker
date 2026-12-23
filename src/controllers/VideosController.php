<?php
namespace verbb\videopicker\controllers;

use verbb\videopicker\VideoPicker;
use verbb\videopicker\errors\ProviderException;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\helpers\Plugin as PluginHelper;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\web\Controller;
use craft\web\ErrorHandler;

use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

use verbb\auth\exceptions\OAuthTokenRefreshException;

class VideosController extends Controller
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        // Explorer / resolve are CP field chrome only — never front-end action routes.
        $this->requireCpRequest();
        $this->requirePostRequest();
        // Separate from Sources (configure providers): who may browse/resolve via fields.
        $this->requirePermission('videoPicker-explore');

        return true;
    }

    public function actionGetSources(): Response
    {
        $refresh = (bool)$this->request->getParam('refresh');
        $field = $this->_getVideoPickerField();

        PluginHelper::closeSession();

        $sources = VideoPicker::$plugin->getSources()->getSourcesForField($field);

        // Keep source selection available even when a provider's collection request fails.
        // Only explicit hydration requests may perform provider I/O.
        $hydrateHandle = $this->request->getParam('hydrate');

        $data = [];

        try {
            foreach ($sources as $source) {
                $includeSections = is_string($hydrateHandle) && $source->handle === $hydrateHandle;
                $data[] = $source->getExplorerData($refresh && $includeSections, $includeSections);
            }
        } catch (ProviderException $e) {
            return $this->_asProviderFailure($e);
        } catch (OAuthTokenRefreshException $e) {
            // `asFailure()` only answers JSON requests, so anything else keeps Craft's error page.
            if (!$this->request->getAcceptsJson()) {
                throw $e;
            }

            return $this->asFailure(VideoPicker::$plugin->getSources()->getNotConnectedError($source));
        }

        return $this->asJson($data);
    }

    public function actionGetVideos(): Response
    {
        $this->requireAcceptsJson();

        $sourceHandle = $this->request->getRequiredParam('source');
        $method = $this->request->getRequiredParam('method');
        $options = $this->request->getParam('options') ?? [];
        $field = $this->_getVideoPickerField();

        // Sources resolve this to a PHP method name, which isn't case-sensitive.
        if (strcasecmp($method, 'search') === 0 && !$field->allowSearch) {
            throw new BadRequestHttpException(Craft::t('video-picker', 'Search is disabled for this field.'));
        }

        PluginHelper::closeSession();

        // Reject browse requests for sources the field does not allow.
        $source = VideoPicker::$plugin->getSources()->getSourceByHandleForField($sourceHandle, $field);

        if (!$source) {
            throw new BadRequestHttpException(Craft::t('video-picker', 'Unable to find source “{source}”.', [
                'source' => $sourceHandle,
            ]));
        }

        try {
            $videosResponse = $source->getVideos($method, $options, $field->resolveVideosPerPage());
        } catch (ProviderException $e) {
            return $this->_asProviderFailure($e);
        }

        // An OAuth source returns nothing when the provider refuses its token, which also disconnects it.
        if (!$videosResponse && $source::supportsConnection() && $source::supportsOAuthConnection() && !$source->isConnected()) {
            return $this->asFailure(VideoPicker::$plugin->getSources()->getNotConnectedError($source));
        }

        $videos = [];

        foreach ($field->applyExplorerVideoPolicy($videosResponse['videos'] ?? []) as $video) {
            $videos[] = $video->getVideoData();
        }

        return $this->asJson([
            'videos' => $videos,
            'nextPage' => $videosResponse['nextPage'] ?? null,
        ]);
    }

    public function actionGetVideo(): Response
    {
        $this->requireAcceptsJson();

        $url = $this->request->getRequiredParam('url');
        $refresh = (bool)$this->request->getParam('refresh');
        $field = $this->_getVideoPickerField();

        PluginHelper::closeSession();

        $video = $field->getVideoByUrl($url, $refresh);

        if (!$video) {
            return $this->asJson(['error' => $field->getMissingVideoError($url)]);
        }

        // A refresh has already asked the provider.
        if (!$refresh) {
            $video = $field->recheckRefusedVideo($video);
        }

        // Provider failures used to return a Video with model errors as HTTP 200.
        if ($video->hasErrors()) {
            $message = $video->getFirstError('url')
                ?: Craft::t('video-picker', 'Unable to find the video.');

            return $this->asJson(['error' => $message]);
        }

        if ($reason = $field->selectionPolicyError($video)) {
            return $this->asJson(['error' => $reason]);
        }

        return $this->asJson($video->getVideoData());
    }


    // Private Methods
    // =========================================================================

    /**
     * Outside devMode, Craft replaces an exception's message with "A server error occurred.", which hides why the
     * provider refused. Show the provider's reason instead, as Connect does, and leave the full exception to Craft when
     * it would show the details anyway.
     */
    private function _asProviderFailure(ProviderException $e): Response
    {
        $errorHandler = Craft::$app->getErrorHandler();

        // `asFailure()` only answers JSON requests, so anything else keeps Craft's error page.
        if (!$this->request->getAcceptsJson() || ($errorHandler instanceof ErrorHandler && $errorHandler->showExceptionDetails())) {
            throw $e;
        }

        $errorHandler->logException($e);

        return $this->asFailure($e->getReason());
    }

    /**
     * Field AJAX must scope to a real Video Picker field (Available Fields) on an
     * element the caller can view — never browse by fieldId alone.
     */
    private function _getVideoPickerField(): VideoPickerField
    {
        $fieldId = $this->request->getRequiredParam('fieldId');
        $field = Craft::$app->getFields()->getFieldById((int)$fieldId);

        if (!$field instanceof VideoPickerField) {
            throw new BadRequestHttpException(Craft::t('video-picker', 'Invalid Video Picker field.'));
        }

        $elementId = $this->request->getRequiredParam('elementId');
        $siteId = (int)($this->request->getParam('siteId') ?: Craft::$app->getSites()->getCurrentSite()->id);
        $element = Craft::$app->getElements()->getElementById((int)$elementId, null, $siteId);

        if (!$element instanceof ElementInterface) {
            throw new ForbiddenHttpException(Craft::t('video-picker', 'Unable to find the element for this field.'));
        }

        if (!Craft::$app->getElements()->canView($element)) {
            throw new ForbiddenHttpException(Craft::t('video-picker', 'You are not permitted to browse videos for this element.'));
        }

        if (!$this->_elementLayoutContainsField($element, $field)) {
            throw new ForbiddenHttpException(Craft::t('video-picker', 'This field is not part of the element being edited.'));
        }

        return $field;
    }

    /**
     * Whether `$field` appears on `$element`’s field layout.
     * Callers should pass the element that owns the input (e.g. Matrix block, not only the entry).
     */
    private function _elementLayoutContainsField(ElementInterface $element, FieldInterface $field): bool
    {
        $layout = $element->getFieldLayout();

        if (!$layout) {
            return false;
        }

        foreach ($layout->getCustomFields() as $layoutField) {
            if ((int)$layoutField->id === (int)$field->id) {
                return true;
            }
        }

        return false;
    }
}
