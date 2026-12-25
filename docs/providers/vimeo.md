# Vimeo
Follow these steps to configure Vimeo for Video Picker.

## Connecting to Vimeo

### Connect to the Vimeo API
1. Go to the <a href="https://developer.vimeo.com/apps" target="_blank">Vimeo Developer Console</a>.
1. In the top-right corner of the page, click the **Create an app** button.
1. Choose an app name and description.
1. Check **No. The only Vimeo accounts that will have access to the app are my own**.
1. Accept the agreements.
1. Click the **Create App** button.
1. Click the app that was created to edit it.
1. Click the **OAuth Redirect Authentication** section.
1. Click the **Add URL** button under **Your callback URLs** section.
1. Enter the value from the **Redirect URI** field in Video Picker.
1. Copy the **Client ID** and **Client Secret** values and paste into the fields in Video Picker.
1. Turn on **Enabled** and save the source, then click **Connect** and authorise access to the Vimeo account.
1. Return to the source and confirm it reports a connected account before opening a Video Picker field.

### EU and UK Browsing

Vimeo [restricts some browsing](https://help.vimeo.com/hc/en-us/articles/30298226209169-Changes-to-Vimeo-com-in-the-EU-and-UK) for people in the EU and UK. Turn on **EU/UK Browsing** in the source’s settings, or set `euRestricted` to `true` for the source in [`config/video-picker.php`](docs:get-started/configuration#source-credentials), when this applies to your editors. The video explorer then leaves out search and the **Channels** collections for that source.
