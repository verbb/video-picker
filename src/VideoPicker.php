<?php
namespace verbb\videopicker;

use verbb\videopicker\base\PluginTrait;
use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\models\Settings;
use verbb\videopicker\utilities\VideosUtility;
use verbb\videopicker\variables\VideoPickerVariable;

use Craft;
use craft\base\Plugin;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\UrlHelper;
use craft\services\Fields;
use craft\services\UserPermissions;
use craft\services\Utilities;
use craft\web\UrlManager;
use craft\web\twig\variables\CraftVariable;

use yii\base\Event;

class VideoPicker extends Plugin
{
    // Constants
    // =========================================================================

    public const MANAGE_SOURCE_CREDENTIALS_PERMISSION = 'videoPicker-sources:credentials';


    // Traits
    // =========================================================================

    use PluginTrait;


    // Properties
    // =========================================================================

    public bool $hasCpSettings = true;
    public string $schemaVersion = '1.1.8';


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        self::$plugin = $this;

        $this->_registerVariables();
        $this->_registerFieldTypes();

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->_registerCpRoutes();
            $this->_registerUtilities();
        }

        if (Craft::$app->getRequest()->getIsSiteRequest()) {
            $this->_registerSiteRoutes();
        }

        // User-group permissions (Explore videos / Sources) — register on all editions so
        // upgrades and Craft-boot tests see the same handles; Solo sites typically use admin.
        $this->_registerPermissions();

        $this->hasCpSection = $this->getSettings()->hasCpSection;
    }

    public function getPluginName(): string
    {
        return Craft::t('video-picker', $this->getSettings()->pluginName);
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('video-picker/settings'));
    }

    public function getCpNavItem(): ?array
    {
        $nav = parent::getCpNavItem();

        $nav['label'] = $this->getPluginName();

        if (Craft::$app->getUser()->checkPermission('videoPicker-sources')) {
            $nav['subnav']['sources'] = [
                'label' => Craft::t('video-picker', 'Sources'),
                'url' => 'video-picker/sources',
            ];
        }

        if (Craft::$app->getUser()->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $nav['subnav']['settings'] = [
                'label' => Craft::t('video-picker', 'Settings'),
                'url' => 'video-picker/settings',
            ];
        }

        // Every page in the section needs one of these, so a user with Access Video Picker alone would only get a
        // sidebar item that opens a 403 page.
        if (empty($nav['subnav'])) {
            return null;
        }

        return $nav;
    }


    // Protected Methods
    // =========================================================================

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }


    // Private Methods
    // =========================================================================

    private function _registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['video-picker'] = 'video-picker/sources/index';
            $event->rules['video-picker/sources'] = 'video-picker/sources/index';
            $event->rules['video-picker/sources/new'] = 'video-picker/sources/edit';
            $event->rules['video-picker/sources/<handle:{handle}>'] = 'video-picker/sources/edit';
            $event->rules['video-picker/settings'] = 'video-picker/plugin/settings';
            $event->rules['video-picker/settings/cache'] = 'video-picker/plugin/settings-cache';
            $event->rules['video-picker/settings/embed'] = 'video-picker/plugin/settings-embed';

            if (Craft::$app->getConfig()->getGeneral()->headlessMode || !Craft::$app->getConfig()->getGeneral()->cpTrigger) {
                $event->rules['video-picker/auth/callback'] = 'video-picker/auth/callback';
            }
        });
    }

    private function _registerSiteRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['video-picker/auth/callback'] = 'video-picker/auth/callback';
        });
    }

    private function _registerVariables(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event) {
            $event->sender->set('videoPicker', VideoPickerVariable::class);
        });
    }

    private function _registerFieldTypes(): void
    {
        Event::on(Fields::class, Fields::EVENT_REGISTER_FIELD_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = VideoPickerField::class;
        });
    }

    private function _registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $event->permissions[] = [
                'heading' => Craft::t('video-picker', 'Video Picker'),
                'permissions' => [
                    'videoPicker-explore' => ['label' => Craft::t('video-picker', 'Explore videos')],
                    'videoPicker-sources' => [
                        'label' => Craft::t('video-picker', 'Sources'),
                        'nested' => [
                            self::MANAGE_SOURCE_CREDENTIALS_PERMISSION => ['label' => Craft::t('video-picker', 'Manage source credentials and connections')],
                        ],
                    ],
                ],
            ];
        });
    }

    private function _registerUtilities(): void
    {
        Event::on(Utilities::class, Utilities::EVENT_REGISTER_UTILITIES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = VideosUtility::class;
        });
    }
}
