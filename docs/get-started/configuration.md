# Configuration

You can customise Video Picker’s settings using a PHP configuration file. This is optional: each setting has a default, so you only need to include the values you want to change.

To override a setting, create `video-picker.php` in your Craft project’s `/config` directory and return an array of setting names and values. For example, the following will show 24 videos per page in the explorer:

```php
<?php

return [
    'videosPerPage' => 24,
];
```

All other settings keep their defaults. Add any further settings you want to change to the same array. The options below explain the available settings and their defaults. You can also manage many of these settings in the control panel under **Video Picker → Settings**.

## Configuration Options

::: reference
### `pluginName`

**Type:** `string` · **Default:** `'Video Picker'`

The plugin name shown in the Control Panel.
:::


::: reference
### `hasCpSection`

**Type:** `bool` · **Default:** `true`

Whether to have the plugin pages appear on the main CP sidebar menu.
:::


::: reference
### `videosPerPage`

**Type:** `int` · **Default:** `12`

How many videos should be shown per page in the video explorer, from 1 to 50.
:::


::: reference
### `providerCacheDuration`

**Type:** `int` · **Default:** `3600`

How long (seconds) to cache provider API responses such as playlists and video lists. The minimum is 60.
:::


::: reference
### `providerSearchCacheDuration`

**Type:** `int` · **Default:** `900`

How long (seconds) to cache provider search results (typically shorter than `providerCacheDuration`). The minimum is 60.
:::


::: reference
### `embedCacheDuration`

**Type:** `int` · **Default:** `3600`

How long, in seconds, generic embed helpers retain discovered metadata before requesting it again. The minimum is 60.
:::


::: reference
### `embedErrorCacheDuration`

**Type:** `int` · **Default:** `60`

How long, in seconds, to retain a failed embed lookup before retrying the URL. Set to `0` to disable error caching.
:::


::: reference
### `videoCacheDuration`

**Type:** `int` · **Default:** `604800`

How long, in seconds, to retain selected-video metadata before the next read refreshes it from the provider. That read waits for the provider. The minimum is 3600 (one hour). If the refresh fails, the last successful copy remains available.
:::


::: reference
### `resolveHiResEmbedImage`

**Type:** `bool` · **Default:** `false`

Whether embed helpers should select the highest-resolution image available. Enabling this adds remote image requests while the helper compares the available images. Images are only fetched from hosts allowed by `embedAllowedDomains`, so add the provider’s image hosts there too. When none of the images can be fetched, the helper keeps the image it would use with this setting off.
:::


::: reference
### `embedClientSettings`

**Type:** `array` · **Default:** `[]`

HTTP options for the secure embed client, such as `timeout` and `connect_timeout`. Automatic redirects remain disabled so each redirect can be checked against the allowed hosts. **Config file only.**
:::

::: reference
### `embedClientConfig`

**Type:** `array` · **Default:** `[]`

**Deprecated.** This setting has no effect, so remove it from your config file. Use `embedClientSettings` for the HTTP options of generic embed requests.
:::


::: reference
### `embedHeaders`

**Type:** `array` · **Default:** `[]`

HTTP request headers for embed helpers, such as a user agent or preferred language. Every generic embed request includes them, whichever host the URL is on. Authorization and cookie headers are removed when a redirect changes origin, but other headers are kept. **Config file only.**

Don't put an API key or other secret here unless `embedAllowedDomains` is set and every host on that list should receive it. With no allowed domains, the headers go to any public host an editor pastes a URL for.
:::


::: reference
### `embedDetectorsSettings`

**Type:** `array` · **Default:** `[]`

Define any [settings](https://github.com/oscarotero/Embed#settings) to pass to the detectors for embed helpers. **Config file only.**
:::


::: reference
### `embedAllowedDomains`

**Type:** `array` · **Default:** `[]`

Hostnames that generic embed helpers may fetch. Enter a hostname such as `youtube.com`, without a scheme, path or `www` requirement. Subdomains are included. An empty list permits any public HTTP or HTTPS host; private, reserved and loopback addresses remain blocked.
:::

## Restrict Embed Hosts in Production

Generic embed helpers fetch metadata from the supplied URL on your server. If URLs can originate from editors or other untrusted input, set `embedAllowedDomains` to the providers your site supports. Include every hostname that may appear before or after a provider redirect.

```php
return [
    'embedAllowedDomains' => [
        'youtube.com',
        'youtu.be',
        'vimeo.com',
    ],
];
```

Test pasted URLs from every supported provider after enabling the allowlist. A rejected URL produces an `error` result from `getEmbedData()`. Follow the [generic embed example](docs:template-guides/rendering-videos-from-urls#resolve-generic-embed-data) to check it before outputting a player.

## Source Credentials

Supply a source's credentials in `config/video-picker.php` when you want them to come from your config file instead of the control panel. Create the source in the control panel first, then use its handle as the key for its settings. Keep secrets in environment variables.

```php
<?php

return [
    '*' => [
        'sources' => [
            'vimeo' => [
                'enabled' => true,
                'clientId' => '$VIMEO_CLIENT_ID',
                'clientSecret' => '$VIMEO_CLIENT_SECRET',

                // Add in any additional OAuth scopes
                'scopes' => [
                    'video_files',
                ],

                // Add in any additional OAuth authorization options, used when redirecting
                // to the provider to start the OAuth authorization process
                'authorizationOptions' => [
                    'extra' => 'value',
                ],
            ],
            'youTube' => [
                'clientId' => '$YOUTUBE_CLIENT_ID',
                'clientSecret' => '$YOUTUBE_CLIENT_SECRET',
            ],
            'bunnyStream' => [
                'libraryId' => '$BUNNY_LIBRARY_ID',
                'streamApiKey' => '$BUNNY_STREAM_API_KEY',
            ],
        ],
    ],
];
```

Vimeo and YouTube use a client ID and secret, while sources that connect with API tokens use their own setting names, such as `libraryId` and `streamApiKey` for Bunny Stream, or `tokenId` and `tokenSecret` for Mux.

Pass environment-variable references as literal strings. Video Picker resolves them when the provider uses the credentials, while preserving the references as configuration rather than replacing them with their secret values when the configuration file loads.
