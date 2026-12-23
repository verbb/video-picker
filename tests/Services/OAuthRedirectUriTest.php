<?php

declare(strict_types=1);

use craft\helpers\Cp;
use craft\models\Site;
use craft\services\Sites;
use Tests\Support\AdminUser;
use Tests\Support\CpRequestContext;
use Tests\Support\NonAdminUser;
use verbb\videopicker\sources\YouTube;

/**
 * Read the YouTube Redirect URI as a CP request on a multi-site install would, for the given viewer and `?site=`
 * selection.
 */
function oauthRedirectUriFor(callable $login, ?string $siteHandle): string
{
    CpRequestContext::activate('video-picker/sources/new', 'GET', true);
    Craft::$app->getRequest()->setQueryParams(array_filter(['site' => $siteHandle]));
    $login();

    // Craft caches the selected CP site and the editable sites for the whole process.
    (new ReflectionProperty(Cp::class, '_requestedSite'))->setValue(null, null);
    (new ReflectionProperty(Sites::class, '_editableSiteIds'))->setValue(Craft::$app->getSites(), null);

    return (new YouTube(['name' => 'Redirect URI', 'handle' => 'redirectUri']))->getRedirectUri();
}

it('shows every user the same Redirect URI on a multi-site install with a CP callback', function(array $config) {
    $transaction = Craft::$app->getDb()->beginTransaction();
    $originalSites = Craft::$app->getSites();
    $originalRequest = Craft::$app->getRequest();
    $originalResponse = Craft::$app->getResponse();
    $originalIdentity = Craft::$app->getUser()->getIdentity();
    $projectConfig = Craft::$app->getProjectConfig();
    $configVersion = Craft::$app->getInfo()->configVersion;
    $general = Craft::$app->getConfig()->getGeneral();
    $originalConfig = array_map(fn(string $setting) => $general->$setting, array_combine(array_keys($config), array_keys($config)));
    Craft::$app->set('sites', $sites = new Sites());

    try {
        $site = new Site([
            'groupId' => $sites->getPrimarySite()->groupId,
            'name' => 'Redirect URI site', 'handle' => 'redirectUriSite',
            'language' => 'en-US', 'hasUrls' => true, 'baseUrl' => 'https://example.test/fr/',
        ]);
        expect($sites->saveSite($site))->toBeTrue()
            ->and(Craft::$app->getIsMultiSite(true))->toBeTrue();

        foreach ($config as $setting => $value) {
            $general->$setting = $value;
        }

        $uris = [
            'admin' => oauthRedirectUriFor(fn() => AdminUser::login(), null),
            'admin with another site selected' => oauthRedirectUriFor(fn() => AdminUser::login(), 'redirectUriSite'),
            'user without site permissions' => oauthRedirectUriFor(fn() => NonAdminUser::login(), null),
        ];

        expect($uris)->toBe(array_fill_keys(array_keys($uris), $uris['admin']))
            ->and($uris['admin'])->toContain('video-picker/auth/callback')
            ->not->toContain('site=');
    } finally {
        foreach ($originalConfig as $setting => $value) {
            $general->$setting = $value;
        }

        (new ReflectionProperty(Cp::class, '_requestedSite'))->setValue(null, null);
        Craft::$app->getUser()->setIdentity($originalIdentity);
        Craft::$app->set('request', $originalRequest);
        Craft::$app->set('response', $originalResponse);

        // Complete the request-level config write inside the transaction to release its mutex.
        $projectConfig->saveModifiedConfigData();
        $transaction->rollBack();
        $projectConfig->reset();
        Craft::$app->getInfo()->configVersion = $configVersion;
        Craft::$app->set('sites', $originalSites);
        Craft::$app->getIsMultiSite(true);
    }
})->with([
    'headless mode' => [['headlessMode' => true]],
    'empty cpTrigger' => [['cpTrigger' => null, 'baseCpUrl' => 'https://cms.example.test']],
]);
