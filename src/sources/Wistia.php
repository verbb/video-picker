<?php
namespace verbb\videopicker\sources;

use verbb\videopicker\base\CredentialsSource;
use verbb\videopicker\models\Collection;
use verbb\videopicker\models\Section;
use verbb\videopicker\models\Video;

use Craft;
use craft\helpers\App;
use craft\helpers\ArrayHelper;

use DateTime;
use Throwable;

class Wistia extends CredentialsSource
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('video-picker', 'Wistia');
    }


    // Properties
    // =========================================================================

    public static string $providerHandle = 'wistia';

    public ?string $accessToken = null;


    // Public Methods
    // =========================================================================

    public function settingsAttributes(): array
    {
        $attributes = parent::settingsAttributes();
        $attributes[] = 'accessToken';

        return $attributes;
    }

    public function getCredentialAttributes(): array
    {
        return ['accessToken'];
    }

    public function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [
            ['accessToken'], 'required', 'when' => function($model) {
                return $model->enabled;
            },
        ];

        return $rules;
    }

    public function isConfigured(): bool
    {
        return (bool)App::parseEnv($this->accessToken);
    }

    public function supportsSearch(): bool
    {
        return true;
    }

    public function getPrimaryColor(): ?string
    {
        return '#2949E5';
    }

    public function getIcon(): ?string
    {
        return '<svg fill="currentColor" viewBox="0 0 24 18.7"><path d="M23.7,3.9c.5-3.1-1.2-3.9-1.2-3.9,0,0,0,2.5-4.6,3.1-4.1.5-17.9.1-17.9.1l4.4,5.1c1.2,1.4,1.8,1.5,3.2,1.6,1.3,0,4.3,0,6.3,0,2.2-.2,5.4-.9,7.5-2.5,1.1-.8,2-2,2.2-3.3M24,7.1s-.6,1.1-3.3,2.9c-1.2.7-3.6,1.5-6.8,1.8-1.7.2-4.8,0-6.2,0s-2,.3-3.2,1.7L0,18.6s1.5,0,2.7,0,8.5.4,11.7-.5c10.5-2.9,9.5-11,9.5-11Z"/></svg>';
    }

    public function getCredentialsProviderConfig(): array
    {
        return [
            'base_uri' => 'https://api.wistia.com/v1/',
            'headers' => [
                'Authorization' => 'Bearer ' . App::parseEnv($this->accessToken),
            ],
        ];
    }

    public function getEmbedUrlFormat(): string
    {
        return 'https://fast.wistia.net/embed/iframe/{id}';
    }

    public function getVideoIdFromUrl(string $url): ?string
    {
        $patterns = [
            '/(?:https?:\/\/)?(?:[\w.-]+\.)?wistia\.com\/medias\/([a-zA-Z0-9]+)/i',
            '/(?:https?:\/\/)?fast\.wistia\.net\/embed\/iframe\/([a-zA-Z0-9]+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $url, $matches)) {
                return $matches[1];
            }
        }

        return null;
    }

    public function getVideoById(string $id): ?Video
    {
        $data = $this->cachedVideoRequest('GET', 'medias/' . $id . '.json');

        if (is_array($data) && !empty($data['hashed_id']) && $this->_isPlayableMedia($data)) {
            return $this->_parseVideo($data);
        }

        return null;
    }


    // Protected Methods
    // =========================================================================

    protected function mapEmbedQueryParams(string $videoId, array $intent): array
    {
        $params = [];

        if (array_key_exists('autoplay', $intent)) {
            $params['autoPlay'] = $this->isEmbedTruthy($intent['autoplay']) ? 'true' : 'false';
        }

        if (array_key_exists('muted', $intent) || array_key_exists('mute', $intent)) {
            $params['muted'] = $this->isEmbedTruthy($intent['muted'] ?? $intent['mute'] ?? null) ? 'true' : 'false';
        }

        if (array_key_exists('loop', $intent)) {
            $params['endVideoBehavior'] = $this->isEmbedTruthy($intent['loop']) ? 'loop' : 'default';
        }

        // Wistia exposes each player control separately, rather than a controls flag.
        if (array_key_exists('controls', $intent)) {
            $visible = $this->isEmbedTruthy($intent['controls']) ? 'true' : 'false';

            foreach (['playbar', 'playButton', 'smallPlayButton', 'fullscreenButton', 'volumeControl', 'settingsControl'] as $control) {
                $params[$control] = $visible;
            }
        }

        if (isset($intent['start']) && $intent['start'] !== '') {
            $params['time'] = (int)$intent['start'];
        }

        return $params;
    }

    protected function fetchExplorerSections(): array
    {
        $sections = [
            new Section([
                'name' => 'Library',
                'collections' => [
                    new Collection([
                        'name' => 'All Medias',
                        'method' => 'medias',
                        'icon' => 'video-camera',
                    ]),
                ],
            ]),
        ];

        $collections = [];

        foreach ($this->_getProjects() as $project) {
            if (!is_array($project)) {
                continue;
            }

            $projectId = $project['id'] ?? $project['hashed_id'] ?? null;

            if (!$projectId) {
                continue;
            }

            $collections[] = new Collection([
                'name' => $project['name'] ?? ('Project ' . $projectId),
                'method' => 'project',
                // v1 filters medias by numeric project_id (hashed_id is fallback for show URLs only).
                'options' => ['id' => $projectId],
                'icon' => 'folder',
            ]);
        }

        if ($collections) {
            $sections[] = new Section([
                'name' => 'Projects',
                'collections' => $collections,
            ]);
        }

        return $sections;
    }

    protected function fetchVideosMedias(array $params = []): array
    {
        return $this->_performVideosRequest('medias.json', $params);
    }

    protected function fetchVideosProject(array $params = []): array
    {
        $projectId = ArrayHelper::remove($params, 'id');

        if ($projectId) {
            // v1 has no nested projects/{id}/medias route — filter the medias list instead.
            $params['project_id'] = $projectId;
        }

        return $this->_performVideosRequest('medias.json', $params);
    }

    protected function fetchVideosSearch(array $params = []): array
    {
        $search = trim((string)ArrayHelper::remove($params, 'q'));
        $result = $this->_performVideosRequest('medias.json', $params);

        if ($search === '') {
            return $result;
        }

        // The v1 medias list has no keyword search, and `name` only matches exactly, so filter the current page by title.
        $result['videos'] = array_values(array_filter(
            $result['videos'],
            fn(Video $video) => mb_stripos((string)$video->title, $search) !== false,
        ));

        return $result;
    }

    protected function pingCredentials(): void
    {
        $response = $this->request('GET', 'medias.json', [
            'query' => [
                'per_page' => 1,
            ],
        ]);

        $this->assertApiResponse($response, static::displayName(), fn(array $data) => array_is_list($data) || isset($data[0]));
    }


    // Private Methods
    // =========================================================================

    private function _performVideosRequest(string $uri, array $params = []): array
    {
        $query = $this->_queryFromParams($params);

        $response = $this->cachedRequest('GET', $uri, [
            'query' => $query,
        ]);

        $videos = [];
        $items = is_array($response) ? $response : [];

        foreach ($items as $videoData) {
            if (is_array($videoData) && $this->_isPlayableMedia($videoData)) {
                $videos[] = $this->_parseVideo($videoData);
            }
        }

        $perPage = $query['per_page'];
        $page = $query['page'];

        // Count all listed media, including skipped images and documents, so they can't hide later pages.
        return [
            'videos' => $videos,
            'nextPage' => count($items) >= $perPage ? $page + 1 : null,
        ];
    }

    /**
     * Wistia accounts also hold images and documents, which the player can't show as a video.
     * Media without a type are kept, as before.
     */
    private function _isPlayableMedia(array $data): bool
    {
        $type = $data['type'] ?? null;

        return $type === null || in_array($type, ['Video', 'Audio'], true);
    }

    private function _parseVideo(array $data): Video
    {
        $video = new Video();
        $video->raw = $data;
        $video->sourceHandle = $this->handle;
        $video->id = $data['hashed_id'] ?? null;
        $video->title = $data['name'] ?? null;
        $video->description = $this->_plainTextDescription($data['description'] ?? null);
        $video->url = $data['url'] ?? ('https://home.wistia.com/medias/' . $video->id);
        $video->duration = isset($data['duration']) ? (int)round((float)$data['duration']) : null;
        $video->date = isset($data['created']) ? new DateTime($data['created']) : null;
        $video->plays = $data['stats']['play_count'] ?? null;
        [$video->width, $video->height] = $this->_dimensions($data);
        $video->private = !empty($data['password_protected']);

        $thumbnail = $data['thumbnail']['url'] ?? $data['thumbnail_url'] ?? null;

        if ($thumbnail) {
            $video->thumbnails[] = [
                'url' => $thumbnail,
                'width' => $data['thumbnail']['width'] ?? null,
                'height' => $data['thumbnail']['height'] ?? null,
            ];
        }

        $this->_applyAuthor($video, $data);

        return $video;
    }

    /**
     * Wistia only gives the size of each file it holds for a media. Its other files are resized copies and still images,
     * so only the original has the video's own size. An audio file has none.
     */
    private function _dimensions(array $data): array
    {
        $assets = array_filter((array)($data['assets'] ?? []), 'is_array');
        $original = ArrayHelper::firstWhere($assets, 'type', 'OriginalFile') ?? [];

        return [
            ($data['width'] ?? $original['width'] ?? null) ?: null,
            ($data['height'] ?? $original['height'] ?? null) ?: null,
        ];
    }

    /**
     * Wistia has no uploader/channel — use the media's folder (project) or account name.
     */
    private function _applyAuthor(Video $video, array $data): void
    {
        $project = $data['project'] ?? $data['folder'] ?? null;

        if (is_array($project)) {
            $name = trim((string)($project['name'] ?? ''));
            $hashedId = $project['hashed_id'] ?? $project['hashedId'] ?? null;

            if ($name !== '') {
                $video->authorName = $name;
                $video->authorUrl = $hashedId
                    ? 'https://home.wistia.com/projects/' . $hashedId
                    : null;

                return;
            }
        }

        $account = $this->_accountDetails();

        if ($account['name'] !== '') {
            $video->authorName = $account['name'];
            $video->authorUrl = $account['url'] ?: null;
        }
    }

    /**
     * v1 descriptions are HTML; there is no plain-text API field — strip tags for safe preview text.
     */
    private function _plainTextDescription(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        // strip_tags() drops block tags and line breaks without a separator, which would
        // join the last word of one paragraph or list item to the first word of the next.
        // Quoted attribute values may contain `>`, so they're matched whole.
        $text = preg_replace('~</?(?:br|hr|p|div|li|ul|ol|dl|dt|dd|h[1-6]|blockquote|pre|table|tr|td|th|section|article|header|footer)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~i', ' ', $value) ?? $value;
        $text = trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return $text !== '' ? $text : null;
    }

    private function _accountDetails(): array
    {
        static $accounts = [];

        $cacheKey = (string)($this->handle ?? 'wistia');

        if (isset($accounts[$cacheKey])) {
            return $accounts[$cacheKey];
        }

        try {
            $response = $this->cachedRequest('GET', 'account.json');
            $accounts[$cacheKey] = [
                'name' => trim((string)($response['name'] ?? '')),
                'url' => trim((string)($response['url'] ?? '')),
            ];
        } catch (Throwable) {
            $accounts[$cacheKey] = ['name' => '', 'url' => ''];
        }

        return $accounts[$cacheKey];
    }

    private function _getProjects(): array
    {
        $collections = [];
        $page = 1;

        do {
            $response = $this->cachedRequest('GET', 'projects.json', [
                'query' => [
                    'page' => $page++,
                    'per_page' => 50,
                ],
            ]);
            $items = $response;
            $items = is_array($items) ? $items : [];
            array_push($collections, ...$items);
        } while (count($items) >= 50);

        return $collections;
    }

    private function _queryFromParams(array $params = []): array
    {
        $page = (int)(ArrayHelper::remove($params, 'nextPage') ?? 1);

        ArrayHelper::remove($params, 'maxResults');
        ArrayHelper::remove($params, 'pageToken');
        ArrayHelper::remove($params, 'per_page');
        ArrayHelper::remove($params, 'page');

        return array_merge($params, [
            'page' => max(1, $page),
            'per_page' => $this->getVideosPerPage(),
        ]);
    }
}
