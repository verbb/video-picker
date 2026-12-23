<?php
namespace verbb\videopicker\models;

use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\SourceInterface;
use verbb\videopicker\helpers\Videos;

use craft\base\MissingComponentInterface;
use craft\base\Model;
use craft\helpers\ArrayHelper;
use craft\helpers\Json;
use craft\helpers\Template;

use DateTime;

use Twig\Markup;

class Video extends Model
{
    // Properties
    // =========================================================================

    public ?string $id = null;
    public ?string $url = null;
    public ?string $sourceHandle = null;
    public ?DateTime $date = null;
    public ?int $duration = null;
    public ?int $plays = null;
    public ?string $authorName = null;
    public ?string $authorUrl = null;
    public ?string $authorUsername = null;
    public array $thumbnails = [];
    public ?string $title = null;
    public ?string $description = null;
    public bool $private = false;
    public ?int $width = null;
    public ?int $height = null;
    public array $raw = [];

    /** Resolved through the generic embed path because no source handles the URL's provider. */
    public bool $generic = false;

    /**
     * Field-level embed intent defaults (autoplay/muted/loop/controls).
     * Merged under call-site options; not part of persisted video cache identity.
     */
    public array $embedDefaults = [];

    /**
     * Managed DB cache status for this snapshot (ok / stale / unavailable).
     * Runtime-only — not serialized into video_picker_videos.data.
     */
    public string $cacheStatus = 'ok';

    /** Last revalidation error when status is stale/unavailable (runtime-only). */
    public ?string $cacheError = null;

    private ?SourceInterface $_source = null;


    // Public Methods
    // =========================================================================

    /**
     * Templates get a clone of a field's value, and Yii clears a cloned model's errors. Keep them for a video that
     * couldn't be loaded, which has no ID, so `hasErrors()` works. One that the field's limits refuse still plays.
     */
    public function __clone()
    {
        $errors = $this->id || $this->generic ? [] : $this->getErrors();

        parent::__clone();
        $this->addErrors($errors);
    }

    public function fields(): array
    {
        $fields = parent::fields();
        // Keep field defaults / cache chrome off serialized video cache / GraphQL bag.
        unset($fields['embedDefaults'], $fields['cacheStatus'], $fields['cacheError']);

        return $fields;
    }

    public function getVideoData(): array
    {
        $video = $this->toArray([
            'id',
            'url',
            'sourceHandle',
            'date',
            'plays',
            'authorName',
            'authorUrl',
            'title',
            'description',
            'private',
        ]);

        $video['thumbnail'] = $this->getThumbnail();
        // CP preview: always autoplay+muted so the dialog feels live without sound blast.
        $video['embedHtml'] = $this->getEmbedHtml(['autoplay' => true, 'muted' => true]);
        $video['duration'] = $this->getFormattedDuration();
        $video['duration8601'] = $this->getDuration8601();
        $video['cacheStatus'] = $this->cacheStatus;
        $video['cacheError'] = $this->cacheError;

        // Selected-card chrome (P02) — provider identity when the source still exists.
        if ($source = $this->getSource()) {
            $video['providerName'] = $source->getProviderName();
            $video['providerHandle'] = $source->getProviderHandle();
            $video['providerColor'] = $source->getPrimaryColor();
            // Brand SVG for the compact title-row icon (CP field preview).
            $video['providerIcon'] = $source->getIcon();
        } elseif ($this->generic && is_string($this->raw['providerName'] ?? null)) {
            $video['providerName'] = $this->raw['providerName'];
        }

        return $video;
    }

    public function getFormattedDuration(): string
    {
        if ($this->duration === null) {
            return '';
        }

        $hours = intdiv($this->duration, 3600);
        $minutes = intdiv($this->duration % 3600, 60);
        $seconds = $this->duration % 60;

        // If under an hour, display as mm:ss
        if ($hours > 0) {
            return sprintf("%02d:%02d:%02d", $hours, $minutes, $seconds);
        }

        if ($minutes === 0 && $seconds === 0) {
            return '∞';
        }

        return sprintf("%02d:%02d", $minutes, $seconds);
    }

    public function getDuration8601(): string
    {
        if ($this->duration === null) {
            return '';
        }

        $hours = intdiv($this->duration, 3600);
        $minutes = intdiv($this->duration % 3600, 60);
        $seconds = $this->duration % 60;

        $iso8601 = 'PT';

        if ($hours > 0) {
            $iso8601 .= sprintf('%dH', $hours);
        }

        if ($minutes > 0) {
            $iso8601 .= sprintf('%dM', $minutes);
        }

        return $iso8601 . sprintf('%dS', $seconds);
    }

    public function getThumbnail(int $width = 600): ?string
    {
        if (!$this->thumbnails) {
            return null;
        }

        $closestThumbnail = null;
        $smallestDifference = PHP_INT_MAX;
        $firstUrl = null;

        // Find the thumbnail that most closely matches the width when dimensions exist.
        foreach ($this->thumbnails as $thumbnail) {
            $url = $thumbnail['url'] ?? null;

            if (!$url) {
                continue;
            }

            $firstUrl ??= $url;

            if (!isset($thumbnail['width'])) {
                continue;
            }

            $difference = abs((int)$thumbnail['width'] - $width);

            if ($difference < $smallestDifference) {
                $smallestDifference = $difference;
                $closestThumbnail = $url;
            }
        }

        return $closestThumbnail ?? $firstUrl;
    }

    public function getEmbedHtml(array $options = []): ?string
    {
        $source = $this->_getEmbedSource();

        if (!$source) {
            if ($this->generic) {
                return VideoPicker::$plugin->getVideos()->getGenericVideoEmbedHtml($this, $options);
            }

            return null;
        }

        return $source->getEmbedHtml($this->_getEmbedVideoId($source), $this->_getEmbedOptions($source, $options));
    }

    public function getEmbedUrl(array $options = []): ?string
    {
        $source = $this->_getEmbedSource();

        if (!$source) {
            if ($this->generic) {
                return VideoPicker::$plugin->getVideos()->getGenericVideoEmbedUrl($this, $options);
            }

            return null;
        }

        return $source->getEmbedUrl($this->_getEmbedVideoId($source), $this->_getEmbedOptions($source, $options));
    }

    public function getSource(): ?SourceInterface
    {
        if (!$this->_source && $this->sourceHandle) {
            $this->_source = VideoPicker::$plugin->getSources()->getSourceByHandle($this->sourceHandle);
        }

        return $this->_source;
    }

    public function serializeData(): string
    {
        // JSON Unicode escapes preserve emoji without rewriting literal shortcode text.
        return Json::encode($this, 0);
    }


    // Private Methods
    // =========================================================================

    /**
     * A source whose class no longer loads, such as a removed custom source, has no player to build. Treat it as gone,
     * as for a deleted source, rather than build an iframe from its empty embed URL format.
     */
    private function _getEmbedSource(): ?SourceInterface
    {
        $source = $this->getSource();

        return $source instanceof MissingComponentInterface ? null : $source;
    }

    private function _getEmbedVideoId(SourceInterface $source): ?string
    {
        // Custom interface implementations may not have this hook.
        return method_exists($source, 'getEmbedVideoId') ? $source->getEmbedVideoId($this) : $this->id;
    }

    private function _getEmbedOptions(SourceInterface $source, array $options): array
    {
        // Normalize call-site aliases before merging so a field's canonical default
        // cannot override an explicitly requested mute value.
        if (array_key_exists('mute', $options) && !array_key_exists('muted', $options)) {
            $options['muted'] = $options['mute'];
        }

        // Derive required provider metadata even for snapshots saved before the
        // option existed. Keep custom interface implementations without this hook usable.
        $providerOptions = method_exists($source, 'getVideoEmbedOptions') ? $source->getVideoEmbedOptions($this) : [];

        return array_merge($providerOptions, $this->embedDefaults, $options);
    }

}
