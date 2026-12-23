/**
 * Client-side URL completeness checks aligned with provider `getVideoIdFromUrl`
 * patterns — used so the field doesn’t hit get-video on every keystroke (D05).
 */

// The player's playlist and channel live stream addresses are as long as an ID, but aren't videos.
const YOUTUBE_ID =
    /(?:https?:\/\/)?(?:www\.)?(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:[^#]*?&)?v=|embed\/(?!(?:videoseries|live_stream)(?![\w-]))|v\/|shorts\/|live\/|.+\?v=)|youtu\.be\/)([\w-]{11})/i;

// The ID must be a whole path segment, so a custom URL such as vimeo.com/2020films/name isn't read as video 2020.
const VIMEO_ID =
    /(?:https?:\/\/)?(?:www\.)?vimeo\.com\/(?:channels\/[\w]+\/|groups\/[\w]+\/videos\/|album\/\d+\/video\/|showcase\/[\w-]+\/video\/|video\/|)(\d+)(?=[\/?#]|$)/i;

const DAILYMOTION_ID =
    /(?:https?:\/\/)?(?:www\.)?(?:dailymotion\.com\/(?:embed\/)?video\/|dai\.ly\/|geo\.dailymotion\.com\/player(?:\/[\w-]+)?\.html\?(?:[^#]*?&)?video=)([a-zA-Z0-9]+)/i;

const MUX_ID =
    /(?:https?:\/\/)?(?:www\.)?(?:player\.mux\.com\/(?:watch\/)?(?!watch(?:[/?#]|$))|stream\.mux\.com\/)([a-zA-Z0-9]+)/i;

const WISTIA_ID =
    /(?:https?:\/\/)?(?:[\w.-]+\.)?wistia\.com\/medias\/([a-zA-Z0-9]+)|(?:https?:\/\/)?fast\.wistia\.net\/embed\/iframe\/([a-zA-Z0-9]+)/i;

const CLOUDFLARE_STREAM_ID =
    /(?:https?:\/\/)?(?:[\w.-]+\.)?cloudflarestream\.com\/([a-f0-9]{32})|(?:https?:\/\/)?(?:www\.)?(?:iframe\.)?videodelivery\.net\/([a-f0-9]{32})/i;

const BUNNY_STREAM_ID =
    /(?:https?:\/\/)?(?:player|iframe)\.mediadelivery\.net\/(?:embed|play)\/\d+\/([a-f0-9-]{36})|(?:https?:\/\/)?video\.bunnycdn\.com\/play\/\d+\/([a-f0-9-]{36})/i;

const SPROUT_VIDEO_ID =
    /(?:https?:\/\/)?videos\.sproutvideo\.com\/embed\/([a-z0-9]+)(?:\/[a-z0-9]+)?|(?:https?:\/\/)?(?:www\.)?sproutvideo\.com\/videos\/([a-z0-9]+)/i;

/** An address typed without a scheme, such as `vimeo.com/acme/promo`. The server adds `https://` to the same ones. */
const SCHEMELESS_URL = /^[a-z0-9-]+(?:\.[a-z0-9-]+)+(?:[\/?#:]\S*)?$/i;

/** Custom providers own URL matching on the server; allow them on explicit commit. */
export const isHttpVideoUrl = (url: string): boolean => {
    try {
        const parsed = new URL(SCHEMELESS_URL.test(url) ? `https://${url}` : url);
        return parsed.protocol === 'https:' || parsed.protocol === 'http:';
    } catch {
        return false;
    }
};

/** True when the string looks like a full video URL we can resolve. */
export const isResolvableVideoUrl = (url: string): boolean => {
    const trimmed = url.trim();

    if (!trimmed) {
        return false;
    }

    return (
        YOUTUBE_ID.test(trimmed) ||
        VIMEO_ID.test(trimmed) ||
        DAILYMOTION_ID.test(trimmed) ||
        MUX_ID.test(trimmed) ||
        WISTIA_ID.test(trimmed) ||
        CLOUDFLARE_STREAM_ID.test(trimmed) ||
        BUNNY_STREAM_ID.test(trimmed) ||
        SPROUT_VIDEO_ID.test(trimmed)
    );
};
