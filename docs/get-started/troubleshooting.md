# Troubleshooting

## A Source Will Not Connect

Confirm the client ID, client secret and redirect URI exactly match the values registered with the provider. OAuth providers also require a public HTTPS callback unless their provider guide documents a local testing option. Save credential changes before clicking **Connect**.

If the provider returns an access or consent error, check its application audience, test-user list and requested scopes. Disconnect and reconnect the Source after changing provider-side access.

A connection belongs to the client ID it was made with. After saving a different **Client ID** on a connected YouTube or Vimeo Source, disconnect it and connect it again. YouTube connections otherwise stop working once they need renewing, within about an hour. Its videos don't show in fields while it's disconnected.

## The Explorer Is Empty

Check that the Source is enabled, configured, connected and available to the current field. The editor also needs **Explore videos**. Some providers expose only videos owned by the connected account or token, and private or signed-only assets may not provide thumbnails.

After correcting credentials, save the Source and click **Connect**. Then use **Refresh** in the explorer, or clear the Source's cache from **Utilities → Video Picker**, to load its collections again. Do the same after a change made at the provider, because saving a Source whose settings haven't changed doesn't clear its caches. Avoid shortening cache durations solely to work around a connection problem.

## Saved Videos Are Unavailable

When a credentials Source such as Bunny Stream or Mux shows **Not Connected**, for example after its API key changes, fields keep showing its saved videos until their **Video Cache Duration** runs out. Click **Connect** on the Source before then. Browsing, refreshing and new URLs need the Source connected.

A Vimeo or YouTube Source that has been disconnected doesn't supply videos to fields until it's connected again. Fields that use its videos name the Source that needs connecting, and their entries can't be saved until then.

## Browse Videos Fails in a Vizy Block or Hyper Link

**Browse videos** and the preview of a newly pasted URL don't work when the field is inside a Vizy block or a Hyper link's fields. Paste the video's URL and save the entry, which looks the video up.

## A Pasted URL Is Rejected

The URL must match a configured Source or be supported by the generic embed resolver. Generic helpers accept public HTTP and HTTPS hosts only. If `embedAllowedDomains` is configured, add the provider hostname without its scheme or path and account for any hostname used after redirects.

## A Video Works in the Control Panel but Not on the Site

Confirm that the provider permits embedding on the public site's domain. Check browser console and network errors for provider restrictions, Content Security Policy failures or blocked third-party cookies. For YouTube, confirm whether the Source's Privacy Enhanced Mode matches the domains allowed by your Content Security Policy.
