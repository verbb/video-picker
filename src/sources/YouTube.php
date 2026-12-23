<?php
namespace verbb\videopicker\sources;

use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\OAuthSource;
use verbb\videopicker\helpers\Videos;
use verbb\videopicker\models\Collection;
use verbb\videopicker\models\Section;
use verbb\videopicker\models\Video;

use Craft;
use craft\helpers\App;
use craft\helpers\ArrayHelper;

use DateTime;
use DateInterval;
use Throwable;

use verbb\auth\Auth;
use verbb\auth\providers\Google as GoogleProvider;

use GuzzleHttp\Exception\RequestException;

class YouTube extends OAuthSource
{
    // Constants
    // =========================================================================

    private const BROAD_SCOPE = 'https://www.googleapis.com/auth/youtube';


    // Static Methods
    // =========================================================================

    public static function getOAuthProviderClass(): string
    {
        return GoogleProvider::class;
    }


    // Properties
    // =========================================================================

    public static string $providerHandle = 'youTube';

    public ?string $proxyRedirect = null;

    /** Use youtube-nocookie.com embeds (Privacy Enhanced Mode). */
    public bool $privacyEnhanced = false;


    // Public Methods
    // =========================================================================

    public function getProxyRedirect(): ?bool
    {
        return App::parseBooleanEnv($this->proxyRedirect);
    }

    public function getProviderDocsHandle(): string
    {
        return 'youtube';
    }

    public function getRedirectUri(): ?string
    {
        $uri = parent::getRedirectUri();

        // Allow a proxy to our server to forward on the request - just for local dev ease
        if ($this->getProxyRedirect()) {
            return "https://proxy.verbb.io?return=$uri";
        }

        return $uri;
    }

    public function getDefaultScopes(): array
    {
        return [
            'https://www.googleapis.com/auth/userinfo.profile',
            'https://www.googleapis.com/auth/userinfo.email',
            'https://www.googleapis.com/auth/youtube.readonly',
        ];
    }

    public function getAuthorizationUrlOptions(): array
    {
        $options = parent::getAuthorizationUrlOptions();
        // A scope persisted in project config must not be able to restore the
        // former read/write grant after this source moved to read-only access.
        $options['scope'] = array_values(array_filter(
            $options['scope'] ?? [],
            static fn(mixed $scope): bool => (string)$scope !== self::BROAD_SCOPE,
        ));
        $options['access_type'] = 'offline';
        $options['prompt'] = 'consent';

        return $options;
    }

    public function getEmbedUrlFormat(): string
    {
        // Host is a source setting — field embeds stay provider-agnostic.
        $host = $this->privacyEnhanced ? 'www.youtube-nocookie.com' : 'www.youtube.com';

        return "https://{$host}/embed/{id}";
    }

    protected function mapEmbedQueryParams(string $videoId, array $intent): array
    {
        $params = ['wmode' => 'transparent'];

        if ($this->isEmbedTruthy($intent['autoplay'] ?? null)) {
            $params['autoplay'] = 1;
        }

        // YouTube uses `mute`, not `muted`.
        if ($this->isEmbedTruthy($intent['muted'] ?? $intent['mute'] ?? null)) {
            $params['mute'] = 1;
        }

        if ($this->isEmbedTruthy($intent['loop'] ?? null)) {
            $params['loop'] = 1;
            // Single-video loop requires playlist = that video id.
            $params['playlist'] = $videoId;
        }

        if (array_key_exists('controls', $intent) && !$this->isEmbedTruthy($intent['controls'])) {
            $params['controls'] = 0;
        }

        if (isset($intent['start']) && $intent['start'] !== '' && $intent['start'] !== null) {
            $params['start'] = (int)$intent['start'];
        }

        return $params;
    }

    public function getVideoIdFromUrl(string $url): ?string
    {
        // `v` can follow other watch parameters, and `/live/` and Privacy Enhanced embeds carry the ID in the path.
        // Only the host matches in any case, such as www.YouTube.com. Parameter names stay case-sensitive, so a later
        // `&V=` is never read as the video. The player's playlist and channel live stream addresses are as long as an ID,
        // but aren't videos.
        $pattern = '/(?:https?:\/\/)?(?i:www\.)?(?:(?i:youtube(?:-nocookie)?\.com)\/(?:watch\?(?:[^#]*?&)?v=|embed\/(?!(?:videoseries|live_stream)(?![\w\-]))|v\/|shorts\/|live\/|.+\?v=)|(?i:youtu\.be)\/)([\w\-]{11})/';

        if (preg_match($pattern, $url, $matches)) {
            return $matches[1];
        }

        return null;
    }

    public function getVideoById(string $id): ?Video
    {
        $items = $this->cachedVideoRequest('GET', 'youtube/v3/videos', [
            'query' => [
                'part' => 'snippet,statistics,contentDetails,status',
                'id' => $id,
            ],
        ]);

        $data = $items['items'][0] ?? [];

        if ($data) {
            return $this->_parseVideo($data);
        }

        return null;
    }


    // Protected Methods
    // =========================================================================

    protected function fetchExplorerSections(): array
    {
        $sections = [];

        // Library
        $sections[] = new Section([
            'name' => 'Library',
            'collections' => [
                new Collection([
                    'name' => 'Uploads',
                    'method' => 'uploads',
                    'icon' => 'video-camera',
                ]),
                new Collection([
                    'name' => 'Likes',
                    'method' => 'likes',
                    'icon' => 'thumb-up'
                ]),
            ]
        ]);

        // Playlists
        $collections = [];

        foreach ($this->_getCollectionsPlaylists() as $playlist) {
            $collections[] = new Collection([
                'name' => $playlist['title'],
                'method' => 'playlist',
                'options' => ['id' => $playlist['id']],
                'icon' => 'list',
            ]);
        }

        if ($collections) {
            $sections[] = new Section([
                'name' => 'Playlists',
                'collections' => $collections,
            ]);
        }

        return $sections;
    }

    protected function fetchVideosPlaylist(array $params = []): array
    {
        $params['part'] = 'id,snippet';
        $params['playlistId'] = ArrayHelper::remove($params, 'id');

        $response = $this->cachedRequest('GET', 'youtube/v3/playlistItems', [
            'query' => $this->_queryFromParams($params),
        ]);

        $videoIds = [];

        foreach (($response['items'] ?? []) as $item) {
            $videoIds[] = $item['snippet']['resourceId']['videoId'];
        }

        return $this->_getVideosResponse($response, $videoIds);
    }

    protected function fetchVideosLikes(array $params = []): array
    {
        $params['part'] = 'snippet,statistics,contentDetails,status';
        $params['myRating'] = 'like';

        $response = $this->cachedRequest('GET', 'youtube/v3/videos', [
            'query' => $this->_queryFromParams($params),
        ]);

        $videos = [];

        foreach (($response['items'] ?? []) as $videoData) {
            $videos[] = $this->_parseVideo($videoData);
        }

        return [
            'videos' => $videos,
            'nextPage' => $response['nextPageToken'] ?? null,
        ];
    }

    protected function fetchVideosSearch(array $params = []): array
    {
        $params['part'] = 'id';
        $params['type'] = 'video';

        $response = $this->cachedRequest('GET', 'youtube/v3/search', [
            'query' => $this->_queryFromParams($params, true),
        ]);

        $videoIds = [];

        foreach (($response['items'] ?? []) as $item) {
            $videoIds[] = $item['id']['videoId'];
        }

        return $this->_getVideosResponse($response, $videoIds);
    }

    protected function fetchVideosUploads(array $params = []): array
    {
        $uploadsPlaylistId = $this->_getSpecialPlaylistId('uploads');

        if (!$uploadsPlaylistId) {
            return [];
        }

        $params['part'] = 'id,snippet';
        $params['playlistId'] = $uploadsPlaylistId;

        $response = $this->cachedRequest('GET', 'youtube/v3/playlistItems', [
            'query' => $this->_queryFromParams($params),
        ]);

        $videoIds = [];

        foreach (($response['items'] ?? []) as $item) {
            $videoIds[] = $item['snippet']['resourceId']['videoId'];
        }

        return $this->_getVideosResponse($response, $videoIds);
    }


    // Private Methods
    // =========================================================================

    private function _getVideosResponse(array $response, array $videoIds): array
    {
        if (!$videoIds) {
            return ['videos' => [], 'nextPage' => $response['nextPageToken'] ?? null];
        }

        $videos = [];

        $videosResponse = $this->cachedRequest('GET', 'youtube/v3/videos', [
            'query' => [
                'part' => 'snippet,statistics,contentDetails,status',
                'id' => implode(',', $videoIds),
            ],
        ]);

        foreach (($videosResponse['items'] ?? []) as $videoData) {
            $videos[] = $this->_parseVideo($videoData);
        }

        return [
            'videos' => $videos,
            'nextPage' => $response['nextPageToken'] ?? null,
        ];
    }

    private function _parseVideo(array $data): Video
    {
        $video = new Video();
        $video->raw = $data;
        $video->authorName = $data['snippet']['channelTitle'] ?? null;
        $video->authorUrl = 'http://youtube.com/channel/' . ($data['snippet']['channelId'] ?? '');
        $video->date = new DateTime($data['snippet']['publishedAt'] ?? '');
        $video->description = $data['snippet']['description'] ?? null;
        $video->sourceHandle = $this->handle;
        $video->id = $data['id'] ?? null;
        $video->plays = $data['statistics']['viewCount'] ?? null;
        $video->title = $data['snippet']['title'] ?? null;
        $video->url = 'https://youtu.be/' . $video->id;

        $duration = $data['contentDetails']['duration'] ?? null;

        if ($duration) {
            if ($interval = new DateInterval($duration)) {
                $video->duration = (new DateTime('@0'))->add($interval)->getTimestamp();
            }
        }

        if (($data['status']['privacyStatus'] ?? '') === 'private') {
            $video->private = true;
        }

        foreach (($data['snippet']['thumbnails'] ?? []) as $picture) {
            $video->thumbnails[] = [
                'url' => $picture['url'],
                'width' => $picture['width'],
                'height' => $picture['height'],
            ];
        }

        return $video;
    }

    private function _getCollectionsPlaylists(array $params = []): array
    {
        $collections = [];

        try {
            $pageToken = null;

            do {
                $data = $this->cachedRequest('GET', 'youtube/v3/playlists', [
                    'query' => [
                        'part' => 'snippet',
                        'mine' => 'true',
                        'maxResults' => 50,
                        'pageToken' => $pageToken,
                    ],
                ]);

                foreach (($data['items'] ?? []) as $item) {
                    $collection = [];
                    $collection['id'] = $item['id'] ?? '';
                    $collection['title'] = $item['snippet']['title'] ?? '';
                    $collection['totalVideos'] = 0;
                    $collection['url'] = 'title';

                    $collections[] = $collection;
                }

                $pageToken = $data['nextPageToken'] ?? null;
            } while ($pageToken);
        } catch (Throwable $e) {
            // A fatal error will be thrown for an account with no playlists yet...
            if (!$e instanceof RequestException || !$e->getResponse() || $e->getResponse()->getStatusCode() !== 404) {
                throw $e;
            }
        }

        return $collections;
    }

    private function _queryFromParams(array $params = [], bool $allowSearchQuery = false): array
    {
        $page = ArrayHelper::remove($params, 'nextPage') ?? null;

        // Search `q` must never reach playlistItems / videos.list — Google rejects
        // pageToken when q is present (GH-6). Only search.list accepts q.
        if (!$allowSearchQuery) {
            ArrayHelper::remove($params, 'q');
        }

        // Drop pagination / page-size keys so callers cannot override the clamp (D02).
        ArrayHelper::remove($params, 'maxResults');
        ArrayHelper::remove($params, 'pageToken');
        ArrayHelper::remove($params, 'per_page');
        ArrayHelper::remove($params, 'page');

        return array_merge($params, [
            'maxResults' => $this->getVideosPerPage(),
            'pageToken' => $page,
        ]);
    }

    private function _getSpecialPlaylistId(string $type)
    {
        $specialPlaylists = $this->_getSpecialPlaylists();

        if (isset($specialPlaylists[$type])) {
            return $specialPlaylists[$type];
        }

        return null;
    }

    private function _getSpecialPlaylists(): array
    {
        $channelsResponse = $this->cachedRequest('GET', 'youtube/v3/channels', [
            'query' => [
                'part' => 'contentDetails',
                'mine' => 'true',
            ],
        ]);

        if (isset($channelsResponse['items'][0])) {
            $channel = $channelsResponse['items'][0];

            return $channel['contentDetails']['relatedPlaylists'] ?? [];
        }

        return [];
    }

}
