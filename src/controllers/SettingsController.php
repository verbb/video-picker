<?php
namespace verbb\videopicker\controllers;

use verbb\videopicker\VideoPicker;
use verbb\videopicker\models\Settings;

use yii\web\Response;

use verbb\base\controllers\SettingsController as BaseSettingsController;

class SettingsController extends BaseSettingsController
{
    // Public Methods
    // =========================================================================

    public function actionSaveSettings(): ?Response
    {
        /* @var Settings $settings */
        $settings = VideoPicker::$plugin->getSettings();

        // Each page posts only its own settings, and can only show errors for those. A saved or config file value
        // that's out of range on another page must not stop this one saving.
        $settings->validateOnly(array_keys((array)$this->request->getBodyParam('settings', [])));

        try {
            return parent::actionSaveSettings();
        } finally {
            $settings->validateOnly(null);
        }
    }
}
