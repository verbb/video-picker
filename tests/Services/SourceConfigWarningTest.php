<?php

declare(strict_types=1);

use craft\web\View;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use verbb\videopicker\sources\YouTube;

it('says when config overrides a YouTube source’s Privacy Enhanced Mode', function() {
    $config = Craft::$app->getConfig();
    $originalDir = $config->configDir;
    $configDir = sys_get_temp_dir() . '/video-picker-warning-' . bin2hex(random_bytes(4));
    mkdir($configDir);

    AdminUser::login();
    CpRequestContext::activate('video-picker/sources/warned', 'GET');
    Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);

    try {
        $config->configDir = $configDir;
        $warning = 'sources.warned.privacyEnhanced';
        $source = new YouTube(['handle' => 'warned']);
        expect($source->getSettingsHtml())->not->toContain($warning);

        // Off in config is still an override.
        file_put_contents($configDir . '/video-picker.php', "<?php\nreturn ['sources' => ['warned' => ['privacyEnhanced' => false]]];\n");
        expect($source->getSettingsHtml())->toContain($warning);
    } finally {
        $config->configDir = $originalDir;
        @unlink($configDir . '/video-picker.php');
        rmdir($configDir);
    }
});
