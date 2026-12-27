# Changelog

## 1.0.12 - 2026-12-28

### Changed
- The JavaScript stack trace for a failed request in the field and **Browse videos** is now only shown in Dev Mode.

## 1.0.11 - 2026-11-30

### Changed
- Managing, connecting and disconnecting sources now requires the “Sources” permission, and only admins can set source settings to environment variables.

### Fixed
- Fixed a high-severity information disclosure vulnerability. ([GHSA-hp7p-x8fw-pvg9](https://github.com/verbb/video-picker/security/advisories/GHSA-hp7p-x8fw-pvg9))
- Fixed a high-severity authorization bypass vulnerability. ([GHSA-hp7p-x8fw-pvg9](https://github.com/verbb/video-picker/security/advisories/GHSA-hp7p-x8fw-pvg9))

## 1.0.10 - 2026-11-29

### Fixed
- Fixed embed data for Vimeo and YouTube URLs failing to load when Embed 4.7+ is installed, which left the `getEmbedHtml()` and `getEmbedUrl()` Twig helpers empty. ([#27](https://github.com/verbb/video-picker/issues/27), [#28](https://github.com/verbb/video-picker/issues/28))

## 1.0.9 - 2026-11-24

### Changed
- Now requires Verbb Auth 1.0.45+.

### Fixed
- Fixed a moderate-severity information disclosure vulnerability.

## 1.0.8 - 2026-10-17

### Fixed
- Fixed error handling when fetching video metadata.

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
