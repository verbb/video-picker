<?php

declare(strict_types=1);

use Tests\Support\CpRequestContext;
use craft\services\Plugins;
use craft\services\ProjectConfig;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\SettingsController;
use yii\web\Response;

/**
 * Post a settings page for an install with these settings in project config, and these from the config file, and return
 * whether it saved, the errors it can show, and what project config holds afterwards.
 */
function videoPickerSaveSettingsPage(array $posted, array $stored = [], array $configFile = []): array
{
    $plugins = Craft::$app->getPlugins();
    $projectConfig = Craft::$app->getProjectConfig();
    $settings = VideoPicker::$plugin->getSettings();
    $path = ProjectConfig::PATH_PLUGINS . '.video-picker.settings';
    $originalConfig = $projectConfig->get($path);
    $originalSettings = $settings->getAttributes();
    $storedInfo = new ReflectionProperty(Plugins::class, '_storedPluginInfo');
    $originalInfo = $storedInfo->getValue($plugins);

    CpRequestContext::activate('actions/video-picker/settings/save-settings');
    Craft::$app->getRequest()->setBodyParams(['settings' => $posted]);

    // Console tests have no session for Craft's flash messages.
    $controller = new class('settings', VideoPicker::$plugin) extends SettingsController {
        public function setFailFlash(?string $default = null, array $settings = []): void
        {
        }

        public function setSuccessFlash(?string $default = null, array $settings = []): void
        {
        }
    };

    try {
        $info = $originalInfo;
        $info['video-picker']['settings'] = $stored;
        $storedInfo->setValue($plugins, $info);
        $projectConfig->set($path, $stored);
        // Craft creates the settings from the stored values, with the config file's over them.
        $settings->setAttributes($configFile + $stored, false);

        $response = $controller->actionSaveSettings();
        $errors = $settings->getErrors();
        // Nothing limits the checks once the page is saved.
        $settings->videosPerPage = 51;

        return [
            'saved' => $response instanceof Response,
            'errors' => array_keys($errors),
            'stored' => $projectConfig->get($path) ?? [],
            'checksAll' => !$settings->validate(),
        ];
    } finally {
        $storedInfo->setValue($plugins, $originalInfo);
        $originalConfig === null ? $projectConfig->remove($path) : $projectConfig->set($path, $originalConfig);
        $settings->setAttributes($originalSettings, false);
        $settings->clearErrors();
    }
}

it('saves a settings page when a stored setting on another page is out of range', function() {
    $result = videoPickerSaveSettingsPage(['providerCacheDuration' => '7200'], stored: ['videosPerPage' => 100]);

    expect($result['saved'])->toBeTrue()
        ->and($result['errors'])->toBe([])
        ->and($result['stored'])->toEqual(['videosPerPage' => 100, 'providerCacheDuration' => 7200])
        ->and($result['checksAll'])->toBeTrue();
});

it('saves a settings page when a config file setting on another page is out of range', function(array $configFile) {
    $posted = ['pluginName' => 'Videos', 'hasCpSection' => '1', 'videosPerPage' => '24'];
    $result = videoPickerSaveSettingsPage($posted, configFile: $configFile);

    // The config file's value stays out of project config.
    expect($result['saved'])->toBeTrue()
        ->and($result['errors'])->toBe([])
        ->and($result['stored'])->toEqual(['pluginName' => 'Videos', 'hasCpSection' => true, 'videosPerPage' => 24]);
})->with([
    'provider cache' => [['providerCacheDuration' => 0]],
    'video cache' => [['videoCacheDuration' => 60]],
]);

it('still refuses an out of range setting on the page that has it', function(array $posted, string $setting) {
    $result = videoPickerSaveSettingsPage($posted, stored: ['videosPerPage' => 24]);

    expect($result['saved'])->toBeFalse()
        ->and($result['errors'])->toBe([$setting])
        ->and($result['stored'])->toEqual(['videosPerPage' => 24])
        ->and($result['checksAll'])->toBeTrue();
})->with([
    'general' => [['pluginName' => 'Videos', 'videosPerPage' => '100'], 'videosPerPage'],
    'cache' => [['providerCacheDuration' => '30', 'videoCacheDuration' => '3600'], 'providerCacheDuration'],
]);
