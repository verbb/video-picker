<?php
namespace verbb\videopicker\helpers;

use verbb\videopicker\VideoPicker;
use verbb\videopicker\models\Settings;

use Embed\Detectors\Detector;
use GuzzleHttp\Psr7\Request;

class EmbedImagesExtractor extends Detector
{
    // Constants
    // =========================================================================

    // Registered under its own name, because Embed's site adapters (Vimeo and YouTube
    // since Embed 4.7) replace any custom detector registered as `image`.
    public const NAME = 'videoPickerImage';

    private const MAX_CANDIDATES = 5;
    private const MAX_BYTES = 2_000_000;


    // Public Methods
    // =========================================================================

    public function detect(): ?array
    {
        /* @var Settings $settings */
        $settings = VideoPicker::$plugin->getSettings();

        // There are performance concerns, as it requires us to fetch each image, so ensure it's opt-in.
        if (!$settings->resolveHiResEmbedImage) {
            // But always return an array, to ensure it's treated the one way. Fall back to Embed's
            // image, including any site adapter's own detector such as Vimeo's full-size thumbnail.
            return ['image' => $this->extractor->image];
        }

        $oembed = $this->extractor->getOEmbed();
        $document = $this->extractor->getDocument();
        $metas = $this->extractor->getMetas();
        $ld = $this->extractor->getLinkedData();

        // Find all available images
        $imageUrls = array_values(array_unique(array_filter([
            $oembed->url('image'),
            $oembed->url('thumbnail'),
            $oembed->url('thumbnail_url'),
            $metas->url('og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src', 'lp:image'),
            $document->link('image_src'),
            $ld->url('image.url'),
            $this->_detectFromContentType(),
        ])));

        // Cap candidates — unbounded sequential fetches were a memory/latency footgun.
        $imageUrls = array_slice($imageUrls, 0, self::MAX_CANDIDATES);

        $client = new PinnedHttpClient($settings->embedAllowedDomains, [
            'timeout' => 5,
            'connect_timeout' => 3,
            'max_redirs' => 3,
            'max_bytes' => self::MAX_BYTES,
        ]);

        $largestImage = null;
        $largestSize = 0;

        foreach ($imageUrls as $imageUrl) {
            try {
                EmbedUrl::assertAllowed((string)$imageUrl, $settings->embedAllowedDomains);

                $response = $client->sendRequest(new Request('GET', (string)$imageUrl));

                if ($response->getStatusCode() >= 400) {
                    continue;
                }

                $body = $response->getBody();
                $imageContent = '';

                while (!$body->eof() && strlen($imageContent) < self::MAX_BYTES) {
                    $imageContent .= $body->read(65536);
                }

                if ($imageContent === '' || strlen($imageContent) >= self::MAX_BYTES) {
                    continue;
                }

                $sizeInfo = @getimagesizefromstring($imageContent);

                if (!$sizeInfo) {
                    continue;
                }

                [$width, $height] = $sizeInfo;
                $size = $width * $height;

                if ($size > $largestSize) {
                    $largestSize = $size;

                    $largestImage = [
                        'image' => $imageUrl,
                        'imageWidth' => $width,
                        'imageHeight' => $height,
                    ];
                }
            } catch (\Throwable) {
                continue;
            }
        }

        // When no candidate could be fetched and measured, such as an image host outside
        // `embedAllowedDomains`, keep Embed's image rather than dropping the image entirely.
        return $largestImage ?? ['image' => $this->extractor->image];
    }


    // Private Methods
    // =========================================================================

    private function _detectFromContentType()
    {
        if (!$this->extractor->getResponse()->hasHeader('content-type')) {
            return null;
        }

        $contentType = $this->extractor->getResponse()->getHeader('content-type')[0];

        if (strpos($contentType, 'image/') === 0) {
            return $this->extractor->getUri();
        }
    }

}
