# Changelog

## Unreleased

### Fixed
- Fixed code that’s deprecated in PHP 8.4 and later.

## 2.4.1 - 2026-12-28

### Changed
- Updated the minimum Auth requirement to `2.2.1`.
- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.

### Fixed
- Fixed a high-severity information disclosure vulnerability.

## 2.4.0 - 2026-12-24

### Changed
- Updated the instructions for **Video Cache Duration**, a field’s **Placeholder** and a Bunny Stream source’s **Library ID** to explain when each one applies and what changing it affects.
- Video Picker fields now name the source that needs connecting when they can’t load a video because its source isn’t connected.
- **Disconnect** on YouTube and Vimeo sources now asks for confirmation.
- Saving a connected YouTube or Vimeo source with a different client ID now says that it needs to be disconnected and connected again.
- Browse videos and its search no longer list videos that failed to upload or process on Bunny Stream, Cloudflare Stream and Mux.
- Previews in Video Picker fields and Browse videos now have a close button on touch screens.
- Dailymotion embed and player URLs, such as `geo.dailymotion.com/player.html?video=…`, now resolve through a Dailymotion source.
- The JavaScript stack trace for a failed request in Browse videos is now only shown in Dev Mode.

### Fixed
- Fixed `craft.videoPicker.getVideoByUrl()` asking the provider again on every page view for a video it couldn’t find or fetch. Failed lookups are now remembered for a minute.
- Fixed videos being requested from the provider on every page load after the provider changed the video’s URL, such as when a Vimeo video was made unlisted or public.
- Fixed Video Picker fields fetching the page of a video URL on every page load when it was saved before a source for its provider was added, such as a Vimeo custom URL.
- Fixed Vimeo URLs that include a privacy hash for a public video, such as player URLs from Vimeo’s embed code, being fetched again on every request and becoming unavailable when the provider request failed, instead of using their cached copy.
- Fixed Video Picker field values saved as a short link or Vimeo custom URL becoming unavailable when the link’s page couldn’t be fetched, instead of using the video’s cached copy.
- Fixed Sprout Video page URLs that differ slightly from the saved one, such as with `http://` or a tracking parameter, not using or clearing the saved copy.
- Fixed an error where a video with a long description, in a script such as Cyrillic or Japanese, couldn’t be saved or displayed on MySQL and MariaDB.
- Fixed an error when updating from a version before 2.3.0 on MySQL and MariaDB, for sites with a saved private video that has a long description in a script such as Cyrillic or Japanese.
- Fixed draft autosaves and `resave/entries` failing with a “Duplicate entry” error when another request saved the same new video at the same time.
- Fixed entry changes being lost without an error when two people saved entries with the same videos at the same time.
- Fixed generic embed pages that answered with an error status, such as during an outage or a rate limit, being cached for the Embed Cache Duration, so the video stayed unavailable for up to an hour after the page recovered. They’re now looked up again after the Embed Error Cache Duration.
- Fixed failed generic embed lookups requesting the provider’s oEmbed endpoint up to 16 times.
- Fixed generic embeds of URLs that redirect, such as `youtu.be` and Bilibili `b23.tv` share links, being read as if the page was at the URL entered, which lost Bilibili players, YouTube start times and full-size thumbnails, and could give thumbnails on the wrong host or an `http` player. Short links that lead to a provider with an enabled source now also resolve through that source in more cases.
- Fixed GraphQL results and `{% cache %}` blocks that load a video keeping it empty for up to a day after its source was reconnected or its provider recovered. They now try again after 15 minutes.
- Fixed `hasErrors()` always returning `false` for a Video Picker field’s video in templates, which stopped the documented fallback from showing when the video couldn’t be loaded.
- Fixed Video Picker fields refusing a video as private, too short or too long after it had been fixed at the provider.
- Fixed `resave/entries` and other long console commands keeping every video they loaded in memory, which could exhaust PHP’s memory limit when resaving sections with thousands of videos.
- Fixed changing a source’s Available Fields, handle or provider, or deleting it, loading every saved video for the source into memory at once, which could fail with a memory error on sites with tens of thousands of videos.
- Fixed Dailymotion lookups failing partway through long-running commands, such as resaving entries, once the access token expired.
- Fixed provider requests having no timeout, which made pages wait as long as a slow or unresponsive provider held the connection instead of showing the last saved copy of an expired video. Provider requests now time out after 8 seconds unless `config/guzzle.php` sets a timeout.
- Fixed Video Picker fields showing a preview for text they couldn’t save, such as a provider’s embed code.
- Fixed Video Picker fields showing internal error details, such as a server file path or the provider’s request URL, instead of the provider’s reason when a provider refuses a pasted video URL.
- Fixed Vimeo custom URLs, unlisted Vimeo share links and public URLs without a source not resolving when entered without `https://`.
- Fixed YouTube and Vimeo URLs with capital letters in the host, such as `https://www.YouTube.com/watch?v=…` or `Vimeo.com/…`, not resolving through their source, which made `craft.videoPicker.getVideoByUrl()` return `null` and Video Picker fields fall back to a generic lookup.
- Fixed Mux watch page URLs (`player.mux.com/watch/…`) not being recognized.
- Fixed video URLs that differ only in letter case saving the wrong video after running Craft’s `db/convert-charset` command.
- Fixed Vimeo videos that only people at your company can watch (“Anyone at [Company]”) not being treated as private.
- Fixed private Dailymotion videos being embedded with their public ID, which Dailymotion says not to use for private videos.
- Fixed Bunny Stream and Vimeo videos that are still processing showing a duration of “∞” and being rejected by a field’s Minimum Duration.
- Fixed Cloudflare Stream, Mux and Wistia videos missing their width and height.
- Fixed Bunny Stream videos that are still processing having a width and height of 0.
- Fixed Dailymotion videos missing their `authorUsername`.
- Fixed `getEmbedHtml()` and `getEmbedUrl()` returning an empty player instead of `null` for saved videos whose source type is missing, such as after a custom source class was removed.
- Fixed GraphQL directives, such as `@formatDateTime`, having no effect on a Video Picker field’s video.
- Fixed the video explorer showing “A server error occurred.” instead of a message about the provider when Dev Mode is off and a Bunny Stream, Cloudflare Stream, Dailymotion, Mux, Sprout Video or Wistia request fails.
- Fixed other control panel requests waiting while Browse videos or a source’s connection check waited on the provider.
- Fixed the video explorer replacing the videos already loaded with an error when loading more videos fails. They now stay, and Load More tries again.
- Fixed a failed **Refresh** in Browse videos removing the source’s saved folder and playlist list for every editor.
- Fixed the video explorer losing a source’s collections, and browsing the previous source’s collection, when searching before the newly chosen source has loaded.
- Fixed Browse videos failing on MySQL databases that don’t use `utf8mb4` when a playlist, folder or collection name contained an emoji.
- Fixed Browse videos opening with the videos pushed out of view by the collection list on phones held sideways and zoomed-in browsers.
- Fixed pressing Enter in a Video Picker field’s URL box or the video explorer’s search box doing nothing in the control panel.
- Fixed the **Source Cache** dropdown in **Utilities → Video Picker** listing sources in the reverse of their order on the Sources page.
- Fixed **Clear Source Cache** in **Utilities → Video Picker** showing a “Request missing required body param” error when no sources exist.
- Fixed the Open and Refresh buttons on a Video Picker field’s selected video opening the preview when tapped on small phones, or in a Matrix block on larger ones.
- Fixed a selected video’s title, and its author, plays and date, running under the buttons in a Video Picker field on some tablets.
- Fixed the Open, Refresh and Remove buttons on a Video Picker field’s selected video opening the preview when clicked, for control panel languages written right to left.
- Fixed keyboard focus being lost after pressing Refresh or Remove on the selected video in a Video Picker field.
- Fixed keyboard focus being lost after pressing Load More in the video explorer.
- Fixed keyboard focus being lost after choosing a collection or switching source in the video explorer.
- Fixed keyboard focus being lost after closing a preview in Browse videos when more videos or search results had loaded behind it.
- Fixed the Tab key reaching Browse videos behind an open preview in Safari.
- Fixed the Left and Right arrow keys moving the wrong way in the video explorer for control panel languages written right to left.
- Fixed the video explorer not showing which video is selected or focused when Windows high contrast mode is on.
- Fixed the author on a Video Picker field’s selected video linking to the current page when the provider gives no author URL, and stray separators beside missing details.
- Fixed an empty badge showing on the thumbnail of videos with no duration, in Video Picker fields and Browse videos.
- Fixed Video Picker fields showing “1 plays” for a video with one play, “1000K plays” just below a million, and a full stop in shortened play counts for locales that use a decimal comma.
- Fixed element index, relation field and card thumbnails from Video Picker fields always loading YouTube and Vimeo’s 640px image, instead of the smallest stored size that fills the thumbnail.
- Fixed clicking a Video Picker field’s label focusing a different Video Picker field in Matrix blocks, slideouts and Live Preview.
- Fixed section and collection names in the video explorer not being translated.
- Fixed the Video Picker field not being translated when it’s read-only, such as on an entry revision.
- Fixed connecting a YouTube or Vimeo source signing you out of the control panel when `sameSiteCookieValue` is set to `Strict`.
- Fixed the YouTube and Vimeo Redirect URI on multi-site installs using headless mode or an empty `cpTrigger` including a `site` parameter that changed with the user’s site permissions and the site selected in the control panel. If you registered a Redirect URI ending in `site=…` with Google or Vimeo, update it to the **Redirect URI** now shown on the source before reconnecting.
- Fixed Connect and Disconnect on a source’s edit page using the saved details, or another source’s, after a save was refused. The page now asks for the source to be saved first.
- Fixed the Connect button on Dailymotion sources showing “Unable to connect to the provider.” instead of Dailymotion’s error when the API Key or API Secret was wrong and Dev Mode was off.
- Fixed a server error when a user who can manage sources but not their credentials changed a source’s provider. They now see why the save was refused.
- Fixed a server error when a source’s `config/video-picker.php` settings were for a different provider, such as after changing a YouTube source to Wistia. Settings the provider doesn’t have are now ignored.
- Fixed a source whose provider class can’t be found being switched to another provider, and losing its settings and connection, when it was saved.
- Fixed YouTube and Vimeo sources showing as configured, and being returned by `craft.videoPicker.getAllConfiguredSources()`, when the environment variables for their Client ID or Client Secret aren’t set.
- Fixed Connect opening the provider’s error page when a YouTube or Vimeo source’s Client ID or Client Secret is missing.
- Fixed the source edit page not showing which tab has the errors when a source couldn’t be saved.
- Fixed validation errors being listed twice on a source’s edit page when saving failed.
- Fixed a source’s **Provider** settings not showing their errors after a refused save when `config/video-picker.php` sets one of its credentials directly.
- Fixed a source’s edit page showing it as not connected, and the current time for its dates, after a save was refused.
- Fixed a source’s **Privacy Enhanced Mode** and **Available Fields** settings not saying when they’re overridden by `config/video-picker.php`.
- Fixed `afterDeleteSource` event listeners still getting the deleted source from `getAllSources()`, `getSourceById()` and `getSourceByHandle()`.
- Fixed sources with the handle `new` being impossible to edit, as that handle is now reserved.
- Fixed users with Access Video Picker but not the Sources permission getting a Video Picker item in the control panel sidebar that only opened a “User is not authorized to perform this action.” error.
- Fixed the Videos Per Page and cache duration plugin settings saving a different number when a value was entered with a comma, such as “86,400” saving as 86.
- Fixed plugin settings pages not saving, without saying why, when a setting on another page was out of range.
- Fixed column headings and statuses in the sources table not being translated.
- Fixed a source’s `getVideoById()` and `getVideos()` causing an error page when the provider refused to renew the source’s connection, such as when a YouTube refresh token had expired. They now return `null` and an empty array.
- Fixed **Browse videos** showing a server error instead of asking for the source to be connected when the provider refused to renew its connection.
- Fixed Browse videos showing “A server error occurred.” instead of naming the source when Dev Mode is off and a YouTube or Vimeo request fails.
- Fixed refreshing one expired video clearing everything cached for its source, so Browse videos and other videos had to ask the provider again.
- Fixed videos saved before 2.1.0 being converted from their old format every time they were read. They’re now converted once.
- Fixed live streams being refused by a field’s Minimum Duration.
- Fixed YouTube playlist URLs being refused as a video that couldn’t be found when a YouTube source is enabled.
- Fixed YouTube’s embed URLs for playlists and channel live streams being read as a video’s URL.
- Fixed screen readers not announcing the video found for a URL entered in a Video Picker field.

## 2.3.0 - 2026-12-19

### Changed
- The GraphQL scalar type for `thumbnails` is now named `VideoPickerArrayType`, so add it to any code-generator scalar mappings.
- Pasting a public video URL into a Video Picker field now shows its preview when the field has no connected source.
- Template pages with many generic embeds now look up each player’s host once per page instead of several times per video.
- Updating now adds Auth’s new index to its token table, so finding a connected account’s token stays fast on sites with many stored tokens.
- Update the minimum Auth requirement to `2.2.0`.

### Fixed
- Fixed video URLs that differ only in letter case saving the wrong video on MySQL and MariaDB.
- Fixed Vimeo custom URLs whose username starts with a number being read as a video ID, which saved the wrong video or failed with an “Unable to find the video” error.
- Fixed unlisted Vimeo share links failing with “The requested video couldn’t be found.” for videos the connected Vimeo account doesn’t own.
- Fixed Video Picker fields failing to save a video URL entered without `https://`, or with non-ASCII characters, even though the field’s preview found the video.
- Fixed YouTube live stream URLs, watch URLs where `v` isn’t the first parameter, Privacy Enhanced (`youtube-nocookie.com`) embed URLs and Vimeo showcase URLs not resolving through their source.
- Fixed videos entered with a URL other than the provider’s own, such as a YouTube `watch?v=` URL, being fetched again on every request and becoming unavailable when the provider request failed.
- Fixed Dailymotion sources disconnecting when their Channel Username was changed, which left saved Dailymotion videos unavailable until the source was connected again.
- Fixed saved videos from Bunny Stream, Cloudflare Stream, Dailymotion, Mux, Sprout Video and Wistia sources disappearing from the site as soon as the source needed connecting again, such as after an API key change. They now stay until their Video Cache Duration runs out.
- Fixed private videos in Video Picker fields being requested from the provider every time they were read, and disappearing when it couldn’t be reached. Fields that can use every source for the provider now use the saved copy.
- Fixed GraphQL `thumbnails` on Video Picker fields returning a JSON string when Vizy is installed, and an error when Craft’s `lazyGqlTypes` setting is enabled.
- Fixed Browse videos failing on MySQL for sources with several hundred playlists or folders.
- Fixed generic embeds losing their URL, image and provider links, and failing in Dev Mode, when Laminas Diactoros is installed by another package.
- Fixed `getVideoById()` throwing an error instead of returning `null` when a provider other than YouTube couldn’t find the video.
- Fixed pressing Escape in the video explorer or video preview also closing the slideout or Live Preview the field was in.
- Fixed Video Picker fields querying YouTube and Vimeo connection tokens again for every video loaded on a page.
- Fixed `craft.videoPicker.getVideoByUrl()` returning videos with no player after their source was deleted and replaced, or the wrong provider’s player after a source’s type was changed or its handle was reused.
- Fixed turning a setting on or off on a source’s edit page not counting as an unsaved change, which let Connect and Disconnect discard it.
- Fixed Video Picker fields staying editable when Craft shows them read-only, such as in revisions, where changes were silently discarded on save.
- Fixed the Connect button on credentials sources showing “A server error occurred.” instead of the provider’s error when Dev Mode is off.
- Fixed the Wistia search in Browse videos ignoring the search text and listing every media item.
- Fixed the Dailymotion search in Browse videos ignoring the source’s Channel Username and always searching the account’s first channel.
- Fixed the first click on a video’s preview controls being ignored after typing or pasting a URL into a Video Picker field.
- Fixed private videos in Video Picker fields retrying the provider on every request while it was failing, instead of waiting 15 minutes like other videos.
- Fixed clearing a video in **Utilities → Video Picker** keeping its old title and thumbnail when they had recently changed at the provider.
- Fixed clearing a video in **Utilities → Video Picker** doing nothing when its URL differed from the saved one, such as a YouTube watch URL. The utility now also says when nothing was cached for a URL.
- Fixed Video Picker fields showing HTML tags in the error message when a video lookup fails.
- Fixed the video explorer saying a collection or search had no usable videos when only the current page was empty and more could be loaded.
- Fixed Cloudflare Stream videos that are still processing showing a duration of “00:-1” and being rejected by a field’s Minimum Duration.
- Fixed Bunny Stream direct play URLs from `player.mediadelivery.net` and `iframe.mediadelivery.net` not resolving through the Bunny Stream source.
- Fixed Dailymotion Channel Uploads not loading when the Channel Username was a channel name starting with “x”.
- Fixed video explorer searches for Dailymotion and Sprout Video sources not finding titles whose accented or other non-English letters differed in case from the search.
- Fixed the Provider Search Cache Duration setting only applying to YouTube searches. Searches for every provider now use it.
- Fixed changes made by a `beforeSaveSource` event listener not being saved when the source was saved by a user without permission to manage source credentials.
- Fixed turning off Show Controls not hiding the player controls for Mux videos.
- Fixed the Videos Per Page, Minimum Duration and Maximum Duration field settings saving a different number when a value was entered with a comma, such as “1,800” saving as 1.
- Fixed some field and video explorer text, including play counts, the Private badge, durations and screen-reader announcements, not being translated in the control panel.
- Fixed embedded players failing to load when Craft’s `translationDebugOutput` setting is enabled.
- Fixed Wistia images and documents appearing in the video explorer and being accepted as videos.
- Fixed Cloudflare Stream sources using a Stream-only API token making a failing account request and logging an API error every time videos were browsed or looked up.
- Fixed looking up a single Sprout Video or Bunny Stream video fetching every folder or collection in the account, and failing when one of those requests failed.
- Fixed source names with apostrophes, ampersands or quotes showing HTML entities in the Video Picker utility’s Source Cache dropdown.
- Fixed users who can manage sources but not their credentials getting no reason when a source save was refused, and being told credentials were configured when they weren’t.
- Fixed Video Picker fields offering Browse videos and URL lookups to users without the Explore videos permission, which always failed with a “not authorized” error.
- Fixed the Video Picker field showing “0 plays” for videos whose provider doesn’t report a play count, and Vimeo videos with hidden stats reporting `plays` as `0` instead of `null`.
- Fixed Video Picker fields not firing Craft’s `defineKeywords`, `defineInputHtml` and `afterElementSave` field events.
- Fixed embed images disappearing when `resolveHiResEmbedImage` was on and none of the candidate images could be fetched, such as when the image host isn’t in `embedAllowedDomains`.
- Fixed the “Title A–Z” video sort putting titles that start with an accented or non-Latin letter after Z.
- Fixed accented and non-Latin characters in generic embed iframe titles being garbled.
- Fixed a source’s Enabled setting being overwritten in the database by its `config/video-picker.php` value whenever the source was saved, and added the config override warning to the Enabled lightswitch.
- Fixed Wistia and Sprout Video descriptions joining words from adjacent paragraphs, line breaks and list items.
- Fixed Dailymotion videos missing their width and height, which were added to their thumbnail instead.
- Fixed the video explorer showing a play button that did nothing on Video Picker fields with Show Preview turned off.
- Fixed a low-severity broken access control vulnerability.

### Deprecated
- Deprecated the `embedClientConfig` config setting and `Settings::getEmbedClientConfig()`, which have no effect.

## 2.2.1 - 2026-11-29

### Fixed
- Fixed a high-severity information disclosure vulnerability.
- Fixed Vimeo and YouTube URLs failing to load through the generic embed lookup when Embed 4.7+ is installed, which broke Vimeo custom URLs with an “Unable to find the video” error and left the `getEmbedHtml()` and `getEmbedUrl()` Twig helpers empty. ([#27](https://github.com/verbb/video-picker/issues/27), [#28](https://github.com/verbb/video-picker/issues/28))

## 2.2.0 - 2026-11-24

### Added
- Added a getting-started screen to the Sources page when no sources exist, with buttons to create a source or a Video Picker field.

### Changed
- The video explorer now explains when a collection has no videos the field can use, and when a search finds nothing, with a button to clear the search.
- Now requires Verbb Auth 2.0.62+.

### Fixed
- Fixed a moderate-severity information disclosure vulnerability.
- Fixed Vimeo videos with a custom URL failing to save with an “Unable to find the video” error, including custom URLs pasted into the field or saved by an earlier version. ([#27](https://github.com/verbb/video-picker/issues/27))
- Fixed Video Picker fields rejecting short links and other URLs that lead to a provider with a source. These now resolve through that source.

## 2.1.9 - 2026-11-14

### Fixed
- Fixed Video Picker fields rejecting public video URLs from providers without a Source, which were accepted before 2.1.0. These URLs now resolve through the generic embed lookup.

## 2.1.8 - 2026-11-05

### Removed
- Remove npm audit from the test workflow.

## 2.1.7 - 2026-11-01

### Changed
- Standardise PHP test runtimes and CI checks.

## 2.1.6 - 2026-10-22

### Changed
- Updated Markdown-it to 14.3.3 and the frontend build toolchain to Vite 8.3.4.

## 2.1.5 - 2026-10-15

### Changed
- Updated Craft API usage to avoid deprecated calls.

### Fixed
- Fixed configuration-owned source settings being persisted to the database.
- Fixed environment references not being consistently protected across supported Craft versions.
- Fixed a moderate-severity server-side request forgery vulnerability.
- Fixed a low-severity improper input validation vulnerability.

## 2.1.4 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

## 2.1.3 - 2026-10-05

### Fixed
- Fixed source credential values being visible to users without credential-management permission.

## 2.1.2 - 2026-10-02

### Changed
- Updated the required version of `verbb/base` to 3.0.19.

### Fixed
- Fixed an error when upgrading sites with existing selected-video cache rows.

### Removed
- Removed the unused legacy `verbb\videopicker\assetbundles\VideoPickerAsset` compatibility wrapper.

## 2.1.1 - 2026-09-30

### Changed
- Keep OAuth callback redirects literal.
- Authorize OAuth connection management.
- Validate OAuth callback transactions.

## 2.1.0 - 2026-09-29

### Added
- Add **Bunny Stream**, **Cloudflare Stream**, **Dailymotion**, **Mux**, **Sprout Video** and **Wistia** sources.
- Add field settings for available sources, URL input, search, public-only videos, videos per page, minimum and maximum duration, video sort order and placeholder text.
- Add source setting **Available Fields** to control what fields can browse the source.
- Add field-level playback defaults for autoplay, mute, looping and controls, with per-video Twig options taking precedence.
- Add configurable provider, search, embed-error and selected-video cache durations, embed allowed domains and high-resolution embed images.
- Add YouTube **Privacy Enhanced Mode** for `youtube-nocookie.com` embeds.
- Add an optional provider icon, private-video indicator and provider link to selected-video previews.
- Add **Explore videos** (`videoPicker-explore`) permission for field explorer and URL lookup requests, separate from **Sources**.
- Add **Manage source credentials and connections** permission. Existing non-admin Source managers must be granted this permission to continue managing credentials and OAuth connections.

### Changed
- Route plugin settings through the plugin’s authorized settings controller.
- Rebuild the field input and explorer with [Plugin Kit](https://docs.verbb.io/plugin-kit/web/) web components, including responsive layouts and improved keyboard and screen-reader support.
- Revalidate expired selected-video metadata on read while retaining the last successful data when refreshes fail.
- Improve explorer performance and resilience with cached provider searches, complete collection pagination and isolated provider failures.
- Share cached videos by URL across compatible same-provider sources and rebind them to an allowed source when used by a field.
- Split credential and OAuth source authentication into `CredentialsSource` and `OAuthSource`; `SourceInterface` no longer requires `getOAuthProviderClass()`.
- Separate provider embed options from iframe attributes.
- Change GraphQL `plays` to `Float` to support play counts above the 32-bit integer limit.
- Require Embed 4 and update Auth, Plugin Kit and lodash to patched releases.
- Expand the field, provider, embed, Source API, GraphQL and migration documentation.

### Fixed
- Fixed a high-severity cross-site scripting vulnerability.
- Fixed a high-severity server-side request forgery vulnerability.
- Fixed two moderate-severity cross-site scripting vulnerabilities.
- Fixed a moderate-severity denial-of-service vulnerability.
- Fixed two moderate-severity information disclosure vulnerabilities.
- Fixed a moderate-severity credential disclosure vulnerability.
- Fixed a low-severity server-side request forgery vulnerability.
- Fixed a low-severity broken access control vulnerability.
- Fixed a low-severity excessive OAuth permissions vulnerability.
- Fixed OAuth callback validation and redirect handling.
- Fixed YouTube explorer searches reusing incompatible playlist pagination parameters. ([#6](https://github.com/verbb/video-picker/issues/6))
- Fixed literal emoji shortcodes changing when video metadata is cached.
- Fixed Refresh reusing stale video metadata for alias URLs or stopping before a later account that can access the video.
- Fixed cached video embeds becoming unavailable after changing a source handle.
- Fixed unlisted Vimeo embeds omitting their privacy hash.
- Fixed generic embeds dropping URL query parameters or named image properties, or rejecting valid public URLs when peer-IP statistics are unavailable.
- Fixed empty YouTube searches and playlists causing an API error.
- Fixed source credential changes reusing stale provider data.
- Fixed duplicate source names and handles not showing validation errors.
- Fixed deleting a source from its edit page not completing successfully.
- Fixed invalid video URLs silently clearing the selected video when saving content.
- Fixed GraphQL `ArrayType` values not returning their serialized arrays.
- Fixed element thumbnail `srcset` output containing an empty 2× candidate.

### Removed
- Removed the `raw` field from GraphQL video types. Remove it from GraphQL queries and persisted operations before upgrading.

### Fixed
- Fixed OAuth callback transaction validation.
- Fixed authorization for connecting and disconnecting OAuth sources. ([GHSA-hp7p-x8fw-pvg9](https://github.com/verbb/video-picker/security/advisories/GHSA-hp7p-x8fw-pvg9))
- Fixed OAuth callback redirects being evaluated as Twig templates.

## 2.0.11 - 2026-09-13

### Changed
- Normalize plugin settings.

## 2.0.10 - 2026-07-15

### Added
- Add guides to docs.

## 2.0.9 - 2026-05-03

### Changed
- Bump `verbb/auth` to allow `firebase/php-jwt` 7.x.

## 2.0.8 - 2026-03-15

### Changed
- Refactor Video Picker field bootstrapping to DOM auto-mount.

## 2.0.7 - 2026-02-13

### Fixed
- Fix refreshing video’s not clearing local cache data.

## 2.0.6 - 2026-02-07

### Added
- Add “EU/UK Browsing” setting for Vimeo, due to region restrictions on browsing videos.

### Fixed
- Fix a redirect error when connecting to a source in the control panel.
- Fix an error when creating a new source.

## 2.0.5 - 2025-08-13

### Added
- Add “Show Explorer” and “Show Preview” field settings.
- Add `duration8601` to video data.
- Add the ability to use Video Picker Videos in element cards (thumbnails and URLs).

## 2.0.4 - 2025-07-18

### Changed
- Update English translations.

## 2.0.3 - 2025-05-20

### Fixed
- Fix local cache not working for multiple sources.
- Fix some errors when processing Vimeo videos.
- Fix some errors when processing YouTube videos.
- Fix Utility and Video Picker field icons.

## 2.0.2 - 2025-05-01

### Changed
- Fields can now enter video URLs even when no sources exist yet.

### Fixed
- Fix video URLs not being trimmed correctly for whitespace.
- Fix an error when viewing paginated videos while searching.

## 2.0.1 - 2025-03-04

### Changed
- Improve API performance by adding an extra level of local-caching of requests for videos and metadata.

### Fixed
- Fix error handling around accounts with no videos to browse.
- Fix YouTube throwing an error when no playlists exist for the user.
- Fix source cache not clearing when disconnecting.
- Fix a button layout issue on Craft 4.14+.

## 2.0.0 - 2025-01-14

### Changed
- Now requires Craft 5.0+.

## 1.0.7 - 2026-07-15

### Added
- Add guides to docs.

## 1.0.6 - 2026-05-03

### Changed
- Bump `verbb/auth` to allow `firebase/php-jwt` 7.x.

## 1.0.5 - 2025-08-12

### Added
- Add “Show Explorer” and “Show Preview” field settings.
- Add `duration8601` to video data.

## 1.0.4 - 2025-07-18

### Changed
- Update English translations.

## 1.0.3 - 2025-05-20

### Fixed
- Fix local cache not working for multiple sources.
- Fix some errors when processing Vimeo videos.
- Fix some errors when processing YouTube videos.

## 1.0.2 - 2025-05-01

### Changed
- Fields can now enter video URLs even when no sources exist yet.

### Fixed
- Fix video URLs not being trimmed correctly for whitespace.
- Fix an error when viewing paginated videos while searching.

## 1.0.1 - 2025-03-04

### Changed
- Improve API performance by adding an extra level of local-caching of requests for videos and metadata.

### Fixed
- Fix error handling around accounts with no videos to browse.
- Fix YouTube throwing an error when no playlists exist for the user.
- Fix source cache not clearing when disconnecting.
- Fix a button layout issue on Craft 4.14+.

## 1.0.0 - 2025-01-14

### Added
- Initial release
