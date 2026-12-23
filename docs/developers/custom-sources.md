# Custom Sources

A source connects Video Picker to a video platform, so editors can browse, search and select its videos. Create a custom source when your project needs a platform that Video Picker doesn’t include. These examples use a bootstrapped [Craft module](https://craftcms.com/docs/5.x/extend/module-guide.html) with the namespace `modules\sitemodule`.

## Create the Source Class

A source class extends one of three base classes. Extend `verbb\videopicker\base\OAuthSource` for a platform that connects with OAuth, `verbb\videopicker\base\CredentialsSource` for one that uses API keys, or `verbb\videopicker\base\Source` for one that needs neither. Both connected base classes use [Auth](https://github.com/verbb/auth) to store credentials and make requests. `Source` doesn’t include a way to make requests, so a class extending it needs its own `request()` method if it fetches videos from an API.

Every source class also needs a handle for its provider, such as `public static string $providerHandle = 'mySourceProvider';`.

Fields only offer sources that are configured. `OAuthSource` counts as configured once it has a client ID and secret, but a class extending `CredentialsSource` or `Source` must implement `isConfigured()` itself, as described under Methods below, or the source never becomes available.

### Wrap the OAuth Provider

An OAuth source connects through a [league/oauth2-client](https://oauth2-client.thephpleague.com/) provider that also uses Auth’s `verbb\auth\base\ProviderTrait`. The trait adds what Video Picker needs to connect and make API requests, and `getBaseApiUrl()` tells it where the platform’s API lives. Auth includes ready-made providers for many platforms in `verbb\auth\providers`, such as `verbb\auth\providers\Twitch`. Return one of those from `getOAuthProviderClass()` and skip this step if your platform is there.

Otherwise, install the provider’s `league/oauth2-client` package and extend its provider class in `modules/sitemodule/MyOAuthProvider.php`. Replace `SomeProvider` with that class and set the platform’s API URL.

```php
namespace modules\sitemodule;

use verbb\auth\base\ProviderTrait;
use verbb\auth\models\Token;

use League\OAuth2\Client\Provider\SomeProvider;

class MyOAuthProvider extends SomeProvider
{
    use ProviderTrait;

    public function getBaseApiUrl(?Token $token): ?string
    {
        return 'https://api.provider.com/';
    }
}
```

A plain `league/oauth2-client` provider without the trait can’t connect, so always return a class like this one.

### Write the Source

This OAuth example goes in `modules/sitemodule/MySourceProvider.php`. Create the referenced settings template, and change the API paths and response keys to match the platform’s API.

```php
namespace modules\sitemodule;

use Craft;
use verbb\videopicker\base\OAuthSource;
use verbb\videopicker\helpers\SourceSecurity;
use verbb\videopicker\models\Collection;
use verbb\videopicker\models\Section;
use verbb\videopicker\models\Video;

use DateTime;

class MySourceProvider extends OAuthSource
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return 'My Source Provider';
    }

    public static function getOAuthProviderClass(): string
    {
        return MyOAuthProvider::class;
    }


    // Properties
    // =========================================================================

    public static string $providerHandle = 'mySourceProvider';


    // Public Methods
    // =========================================================================

    public function getPrimaryColor(): ?string
    {
        return '#000000';
    }

    public function getIcon(): ?string
    {
        return null;
    }

    public function getSettingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate(
            'my-module/my-source/settings',
            SourceSecurity::settingsTemplateVariables($this),
        );
    }

    public function getEmbedUrlFormat(): string
    {
        return 'https://provider.com/video/{id}';
    }

    public function getVideoIdFromUrl(string $url): ?string
    {
        $pattern = '/(?:https?:\/\/)?(?:www\.)?provider\.com\/(\d+)/';

        if (preg_match($pattern, $url, $matches)) {
            return $matches[1];
        }

        return null;
    }

    public function getVideoById(string $id): ?Video
    {
        $data = $this->cachedVideoRequest('GET', 'videos/' . $id);

        if ($data) {
            return $this->_parseVideo($data);
        }

        return null;
    }


    // Protected Methods
    // =========================================================================

    protected function fetchExplorerSections(): array
    {
        return [
            new Section([
                'name' => 'Library',
                'collections' => [
                    new Collection([
                        'name' => 'Uploads',
                        'method' => 'uploads',
                        'icon' => 'video-camera',
                    ]),
                ],
            ]),
        ];
    }

    protected function fetchVideosUploads(array $params = []): array
    {
        // Construct your request according to the API
        $response = $this->request('GET', 'videos', [
            'query' => $params,
        ]);

        $videos = [];

        foreach ($response as $videoData) {
            $videos[] = $this->_parseVideo($videoData);
        }

        return [
            'videos' => $videos,
        ];
    }


    // Private Methods
    // =========================================================================

    private function _parseVideo(array $data): Video
    {
        $video = new Video();
        $video->raw = $data;
        $video->authorName = $data['user']['name'];
        $video->authorUrl = $data['user']['link'];
        $video->date = new DateTime($data['created_time']);
        $video->description = $data['description'];
        $video->sourceHandle = $this->handle;
        $video->id = $data['id'];
        $video->plays = $data['plays'] ?? null;
        $video->title = $data['title'];
        $video->url = $data['url'];
        $video->width = $data['width'];
        $video->height = $data['height'];
        $video->duration = $data['duration'];
        $video->private = $data['private'];

        foreach (($data['pictures'] ?? []) as $picture) {
            $video->thumbnails[] = [
                'url' => $picture['url'],
                'width' => $picture['width'],
                'height' => $picture['height'],
            ];
        }

        return $video;
    }
}
```

The outline shows Video Picker’s extension points rather than a finished provider. Add the provider’s OAuth scopes, error handling, pagination and response mapping before using it in production.

### Use an API Key Instead

For a platform that uses API keys, extend `verbb\videopicker\base\CredentialsSource` and leave out `getOAuthProviderClass()`. Add a public property for the key, and use `getCredentialsProviderConfig()` to set where the platform’s API lives and how the key is sent. Without it, requests such as `videos` have no address to go to and the source can’t connect.

This example goes in `modules/sitemodule/MyKeySource.php`.

```php
namespace modules\sitemodule;

use craft\helpers\App;
use verbb\videopicker\base\CredentialsSource;

class MyKeySource extends CredentialsSource
{
    public static string $providerHandle = 'myKeySource';

    public ?string $apiKey = null;

    public function getCredentialsProviderConfig(): array
    {
        return [
            'base_uri' => 'https://api.provider.com/',
            'headers' => [
                'Authorization' => 'Bearer ' . App::parseEnv($this->apiKey),
            ],
        ];
    }

    public function isConfigured(): bool
    {
        return (bool)App::parseEnv($this->apiKey);
    }

    protected function pingCredentials(): void
    {
        $this->request('GET', 'videos');
    }

    // Add the remaining methods from the OAuth example, and import the classes they use.
}
```

Add an `apiKey` field to your settings template so the key can be entered on the source.

## Register the Source

Video Picker finds sources through the `registerSourceTypes` event. Register your class from your module or plugin’s `init()` method.

```php
use craft\events\RegisterComponentTypesEvent;
use modules\sitemodule\MySourceProvider;
use verbb\videopicker\services\Sources;
use yii\base\Event;

Event::on(Sources::class, Sources::EVENT_REGISTER_SOURCE_TYPES, function(RegisterComponentTypesEvent $event) {
    $event->types[] = MySourceProvider::class;
});
```

## Test the Source

Create a source of your new type, connect it and make it available to a test field. Check a collection, a search when supported, a valid URL and an unavailable video. Confirm the selected video saves and renders before giving editors access.

## Methods

These are the methods a source class commonly implements or overrides. [Source](docs:reference/source) describes the methods templates call on a saved source.

::: reference
### `displayName()`

**Returns:** `string`

Returns the provider name shown when choosing a source type. This is a static method.
:::

::: reference
### `getOAuthProviderClass()`

**Returns:** `string`

Returns the class name of the OAuth provider that handles the connection: a `league/oauth2-client` provider that uses `verbb\auth\base\ProviderTrait` and defines `getBaseApiUrl()`, like `MyOAuthProvider` above, or one of Auth’s `verbb\auth\providers` classes. This static method is required for classes extending `OAuthSource`.
:::

::: reference
### `getCredentialsProviderConfig()`

**Returns:** `array`

For classes extending `CredentialsSource`. Returns the [Guzzle](https://docs.guzzlephp.org/en/stable/request-options.html) client config used for every API request, with the API’s address as `base_uri` and the headers or `auth` option that send the credentials. Paths passed to `$this->request()` are added to `base_uri`. Pass credentials through `App::parseEnv()` so environment variables resolve.
:::

::: reference
### `getPrimaryColor()`

**Returns:** `string|null`

Returns the brand colour shown for the source in the control panel, or `null` for none.
:::

::: reference
### `getIcon()`

**Returns:** `string|null`

Returns the SVG icon shown for the source in the control panel, or `null` for none.
:::

::: reference
### `getSettingsHtml()`

**Returns:** `string|null`

Returns the settings form shown when editing a source of this type. Pass `SourceSecurity::settingsTemplateVariables($this)` to your template, so credentials are redacted for people without permission to manage them.

If your source needs no settings, return `null` instead of leaving this method out. The default looks for a template inside Video Picker, and the source edit pages fail when there isn’t one.
:::

::: reference
### `getCredentialAttributes()`

**Returns:** `array`

Returns the names of the settings that need the **Manage source credentials and connections** permission. `OAuthSource` returns `clientId` and `clientSecret`. `CredentialsSource` returns every setting, including **Available Fields**, so nothing is exposed until you choose what is. With that default, someone who only has the **Sources** permission can’t create a source of this type or change its **Available Fields**. If they clear every field, the source keeps the ones it had.

To let them do both, return only the settings that hold credentials. They can then see and change every setting you leave out:

```php
public function getCredentialAttributes(): array
{
    return ['apiKey'];
}
```
:::

::: reference
### `isConfigured()`

**Returns:** `bool`

Returns whether the source has the settings its provider needs. Fields, the video explorer and `craft.videoPicker.getVideoByUrl()` only use configured sources, and a `CredentialsSource` can’t connect until this returns `true`. `OAuthSource` returns `true` once the client ID and secret are set. Where they’re environment variables that aren’t set, it returns `false`, but the source is still used if it’s connected or has no connection step. Classes extending `CredentialsSource` or `Source` must implement it, because the base classes return `false`.

For a source with an `apiKey` setting, check the key is filled in. Import `craft\helpers\App` so environment variables resolve:

```php
public function isConfigured(): bool
{
    return (bool)App::parseEnv($this->apiKey);
}
```

A `Source` that needs no settings can return `true`.
:::

::: reference
### `pingCredentials()`

**Returns:** `void`

For classes extending `CredentialsSource`. Makes a lightweight API request with the saved credentials when someone clicks **Connect** or **Refresh**, and throws an exception with the provider’s message if they’re rejected. The source is connected once this returns without throwing. This method is protected.
:::

::: reference
### `request()`

**Arguments:** `method` (`string`, optional, defaults to `GET`), `uri` (`string`, optional), `options` (`array`, optional)

**Returns:** `mixed`

Makes an API request and returns the decoded response. `$this->cachedRequest()` and `$this->cachedVideoRequest()` call it when they have no cached response. `OAuthSource` and `CredentialsSource` include this method, but a class extending `Source` must add it before using either helper.

For an API that needs no credentials, use Craft’s Guzzle client. Import `Craft` and `craft\helpers\Json`:

```php
public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
{
    $client = Craft::createGuzzleClient(['base_uri' => 'https://api.provider.com/']);
    $response = $client->request($method, $uri, $options);

    return Json::decode((string)$response->getBody());
}
```

Let Guzzle’s exceptions through, because `cachedVideoRequest()` uses them to recognise a 404.
:::

::: reference
### `getEmbedUrlFormat()`

**Returns:** `string`

Returns the provider’s embed URL with an `{id}` placeholder, such as `https://provider.com/video/{id}`. Video Picker swaps in the video ID and adds any embed options as query parameters.
:::

::: reference
### `getVideoIdFromUrl()`

**Returns:** `string|null`

Returns the video ID from a provider URL, or `null` when the URL doesn’t belong to this provider. Video Picker uses it when editors paste a URL and for `craft.videoPicker.getVideoByUrl()`.
:::

::: reference
### `getVideoById()`

**Returns:** `verbb\videopicker\models\Video|null`

Returns a [Video](docs:reference/video) for a provider video ID, or `null` when the provider can’t find it.

Fetch the video with `$this->cachedVideoRequest()`, which caches the response like the built-in sources do and returns `null` when the provider answers with a 404, or refuses to renew an `OAuthSource`’s expired connection, instead of throwing. A class extending `Source` needs a `request()` method for this to work.

When Video Picker refreshes a saved video that has expired, `cachedVideoRequest()` and `cachedRequest()` ask the provider again rather than using the cached response. For details many videos share, such as an account or folder name, use `$this->cachedSharedRequest()`, which keeps using it.
:::

::: reference
### `getVideoEmbedOptions()`

**Returns:** `array`

Returns extra embed options worked out from a video’s metadata, such as Vimeo’s privacy hash for unlisted videos. Field and template options take priority over these.
:::

::: reference
### `getEmbedVideoId()`

**Arguments:** `video` ([Video](docs:reference/video))

**Returns:** `string|null`

Returns the ID the provider’s player needs for a video, which is the video’s `id` by default. Override it when the provider plays some videos from a different ID.
:::

::: reference
### `supportsBrowse()`

**Returns:** `bool`

Returns whether editors can browse collections in the video explorer. `OAuthSource` returns `true`.
:::

::: reference
### `supportsSearch()`

**Returns:** `bool`

Returns whether editors can search the provider in the video explorer. `OAuthSource` returns `true`, and a search calls your `fetchVideosSearch()` method with a `q` option.
:::

::: reference
### `fetchExplorerSections()`

**Returns:** `array`

Returns the sections and collections shown in the video explorer, as `Section` models holding `Collection` models. Each collection’s `method` names the `fetchVideos[Method]()` method that loads its videos. This method is protected.

The explorer translates section names, and the names of collections without `options`, with the `video-picker` category. Return them untranslated, because the sections are cached for every user.
:::

::: reference
### `fetchVideos[Method]()`

**Returns:** `array`

Returns the videos for one collection, as an array with a `videos` list of Video models and an optional `nextPage` value when more are available. Name each method after a collection’s `method`, such as `fetchVideosUploads()`, and use `$this->getVideosPerPage()` for the page size. These methods are protected, and receive the `id`, `q` and `nextPage` options from the explorer.
:::
