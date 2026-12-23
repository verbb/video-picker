# Sources

A Source connects Video Picker to a video provider. Once set up, you can browse videos in the field explorer or resolve them by URL.

<img src="../../screenshots/video-picker-providers.png" width="727" alt="Video Picker Sources index with connected providers." />

## Provider Settings

OAuth Sources need a client ID, client secret and connection handshake. Credential Sources use API tokens entered in the Source settings. Create a Source, follow its provider page, turn on **Enabled**, save it and complete **Connect** when shown. Confirm the Source is connected before assigning it to a field.

## Available Fields

On each Source you can limit which Video Picker fields are allowed to browse it (**Available Fields**). Select **All** to allow every field, choose individual fields to limit access, or clear every checkbox to allow none. The field must still use a Source that is enabled and connected.

Editors need **Explore videos** to browse an allowed Source or preview a pasted URL in the field. Without it they can still paste a URL, which is looked up when the entry is saved. Turn on **Public Videos Only** in the field's settings to refuse private videos. Give **Sources** permission only to users who manage provider credentials and connections. See [Permissions](docs:feature-tour/permissions) for what each permission allows.

## Several Sources for One Provider

A field only saves a video’s URL. When it’s loaded, the first Source on the Sources page that’s available to the field and can find the video supplies its details. Any connected YouTube or Vimeo account can find a public video, so one chosen from your second YouTube Source is saved with the first Source’s name and player settings, such as **Privacy Enhanced Mode**.

When those settings need to differ, use **Available Fields** to give each field only one Source for that provider.

## Use the Selected Video

Once an editor has made a selection, follow [Rendering Videos](docs:template-guides/rendering-videos). Custom integrations can [select Sources in Twig](docs:template-guides/selecting-video-sources).
