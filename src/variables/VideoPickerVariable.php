<?php
namespace verbb\videopicker\variables;

use verbb\videopicker\VideoPicker;
use verbb\videopicker\base\SourceInterface;
use verbb\videopicker\helpers\Plugin as PluginHelper;
use verbb\videopicker\helpers\Transaction;
use verbb\videopicker\models\Video;

use Throwable;

class VideoPickerVariable
{
    // Public Methods
    // =========================================================================

    public function getPlugin(): VideoPicker
    {
        return VideoPicker::$plugin;
    }

    public function getPluginName(): string
    {
        return VideoPicker::$plugin->getPluginName();
    }

    public function getAllSources(): array
    {
        return VideoPicker::$plugin->getSources()->getAllSources();
    }

    public function getAllEnabledSources(): array
    {
        return VideoPicker::$plugin->getSources()->getAllEnabledSources();
    }

    public function getAllConfiguredSources(): array
    {
        return VideoPicker::$plugin->getSources()->getAllConfiguredSources();
    }

    public function getSourceById(int $id): ?SourceInterface
    {
        return VideoPicker::$plugin->getSources()->getSourceById($id);
    }

    public function getSourceByHandle(string $handle): ?SourceInterface
    {
        return VideoPicker::$plugin->getSources()->getSourceByHandle($handle);
    }

    public function getVideoByUrl(string $videoUrl, bool $clearCache = false): ?Video
    {
        $inTransaction = Transaction::isOpen();

        try {
            $videos = VideoPicker::$plugin->getVideos();
            $video = $videos->getVideoByUrl($videoUrl, $clearCache);
            $videos->limitCachingWithoutVideo($videoUrl, $video);

            return $video;
        } catch (Throwable $e) {
            // Generated fields and dynamic titles can call this during an element save.
            Transaction::assertStillOpen($inTransaction, $e);

            VideoPicker::error('Couldn’t get video from its url (' . $videoUrl . '): ' . $e->getMessage());
        }

        return null;
    }

    public function getEmbedUrl(string $url, array $params = []): ?string
    {
        return VideoPicker::$plugin->getVideos()->getEmbedUrl($url, $params);
    }

    public function getEmbedHtml(string $url, array $params = []): string
    {
        return VideoPicker::$plugin->getVideos()->getEmbedHtml($url, $params);
    }

    public function getEmbedData(string $url): array
    {
        return VideoPicker::$plugin->getVideos()->getEmbedData($url);
    }

    public function registerCpStyles(): void
    {
        PluginHelper::registerCpStyles();
    }

}
