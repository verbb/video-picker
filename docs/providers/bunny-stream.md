# Bunny Stream
Follow these steps to configure Bunny Stream for Video Picker.

## Connecting to Bunny Stream

### Connect to the Bunny Stream API
1. Go to the <a href="https://dash.bunny.net/" target="_blank">Bunny Dashboard</a> and sign in.
1. In the left-hand menu, click **Stream** and select your video library.
1. In the left-hand menu, click **API**.
1. Copy the **Video library ID** and paste into **Library ID** in Video Picker.
1. Copy the **API Key** and paste into **Stream API Key** in Video Picker.
1. Save the source, then click **Connect** to verify the credentials.

### Explorer and URLs

After connecting, open a Video Picker field and browse **All Videos** or a collection in the library. Search for a known video, select it and save the entry to verify access.

You can also paste URLs from `player.mediadelivery.net`, `iframe.mediadelivery.net` or `video.bunnycdn.com/play/…`. The preview identifies the owner by collection name when available, otherwise by the configured library ID.

### Playback Options

Bunny's player starts automatically unless it's told not to. Video Picker fields always send their **Autoplay** setting. A video from `craft.videoPicker.getVideoByUrl()` or `source.getVideoById()` has no field settings, so turn it off in your template:

```twig
{{ video.getEmbedHtml({ autoplay: false }) | raw }}
```
