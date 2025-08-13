# Shortless 

A lightweight WordPress plugin providing a shortcode to embed the **latest non-Shorts YouTube video** from a given channel.  

Uses the YouTube Data API to fetch recent uploads, filters out Shorts by duration and title, and caches the result for performance.  

## Features
- Fetches the most recent non-Shorts video from any YouTube channel.
- Filters out Shorts using:
  - Duration threshold (default: `< 60` seconds excluded)
  - Title containing `shorts` or `#shorts` (case-insensitive)
- Multiple API key storage options:
  1. **Filter** (`lyns_youtube_api_key`) – ideal for secrets managers.
  2. **Constant** in `wp-config.php`.
  3. **Environment variable** `YOUTUBE_API_KEY`.
  4. **Encrypted option** stored in the database (set via admin settings page).
- Caches results for 30 minutes to reduce API usage.
- Fully responsive embed with configurable aspect ratio and width.
- Admin settings page for easy API key management.

## Installation

1. Upload the plugin folder to `/wp-content/plugins/` or install it via the WordPress admin.
2. Activate the plugin via **Plugins → Installed Plugins**.
3. Provide your YouTube Data API key using one of the supported methods (see below).

## Providing Your API Key

The plugin will look for an API key in the following order:

1. **Filter** – Use a filter to inject the key:
    ```php
    add_filter('lyns_youtube_api_key', function($key) {
        return 'YOUR_REAL_API_KEY';
    });
    ```
2. **Constant** – Add to `wp-config.php`:
    ```php
    define('YOUTUBE_API_KEY', 'YOUR_REAL_API_KEY');
    ```
3. **Environment Variable** – Set `YOUTUBE_API_KEY` in your hosting panel or server environment.
4. **Encrypted Option** – Go to **Settings → YouTube (No Shorts)** and paste the key.  
   - Stored encrypted at rest using your site’s WordPress salts.
   - Only used if no other source provides the key.

## API Key Lookup Priority Diagram

```text
 ┌────────────────────┐
 │ API key via Filter │  ← highest priority (ideal for secrets manager)
 └──────────┬─────────┘
            │
 ┌──────────▼─────────┐
 │ Constant in wp-config.php │
 └──────────┬─────────┘
            │
 ┌──────────▼─────────┐
 │ Environment Variable │  (YOUTUBE_API_KEY)
 └──────────┬─────────┘
            │
 ┌──────────▼─────────┐
 │ Encrypted Option in DB │  (set via plugin settings page)
 └──────────┬─────────┘
            │
 ┌──────────▼─────────┐
 │ No key found → ERROR │
 └────────────────────┘
```

## Plugin Data Flow Diagram

```text
[ Shortcode Request ]
          │
          ▼
[ Get API key from priority chain ]
          │
          ▼
[ Call YouTube Data API: search.list ]
          │
          ▼
[ Call YouTube Data API: videos.list ]
          │
          ▼
[ Filter out Shorts ]
 (duration < min_seconds or title contains 'shorts')
          │
          ▼
[ Cache result in WP transient (30 min) ]
          │
          ▼
[ Return latest non-Shorts video ID ]
          │
          ▼
[ Output responsive iframe embed ]
```

## Usage

Place the shortcode where you want the latest video to appear:

```text
[latest_normal_youtube_video channel_id="UCxxxxxxxxxxxxxxxx"]
```

## Optional Parameters

Parameter |Default | Description
----------|--------|------------
`channel_id` |	(none) |	YouTube channel ID (required).
`width` |	`100%` |	Wrapper width (e.g., 100%, 800px).
`aspect` |	`16:9` |	Aspect ratio of video (e.g., `4:3`, `21:9`).
`min_seconds` |	`60` |	Minimum duration in seconds to be considered "not a Short".
`max_check` |	`15` |	Number of recent uploads to scan (5–50).
`class` |	(none) |	Extra CSS class for wrapper.
`title` | `"Latest video"` |	`title` attribute for iframe.

### Example:

```text
[latest_normal_youtube_video channel_id="UCxxxxxxxxxxxxxxxx" min_seconds="70" max_check="25" aspect="21:9" width="80%"]
```

### Gotchas & Notes

- YouTube API Key Required
This plugin will not function without a valid YouTube Data API v3 key. Make sure your Google Cloud project has the YouTube Data API enabled.

- Short Detection
Shorts are not directly flagged by the API. This plugin filters them by:
    - Video duration (`< min_seconds`)
    - Title containing "shorts" or "#shorts"
    This catches the majority of Shorts but may not be 100% perfect.

- Long Vertical Videos
If you post long vertical videos that should be included, ensure their duration exceeds your `min_seconds` setting.

- Caching
Results are cached for 30 minutes via `set_transient`. To refresh immediately:
  - Clear transients (via a caching plugin or `wp transient delete` in WP-CLI)
  - Save the page again
  - Temporarily change shortcode parameters

- Quota Usage
Each refresh uses:

  - 1x `search.list` API call
  - 1x `videos.list` API call
The cache minimizes API hits.

- Responsive Embeds
The shortcode outputs a responsive wrapper using the aspect ratio you specify. Ensure the parent container allows the width to display correctly.

## Admin Settings Page

Located at Settings → YouTube (No Shorts):
  - Displays which API key source is in use.
  - Allows entering/removing an API key stored encrypted in the database.
  - Shows detection status for constant and environment variable keys.

## Filters

- `lyns_youtube_api_key`
Override or inject the API key programmatically.
- `lyns_is_short_callback`
Override the "is this a Short?" detection logic.

Example:

```php
add_filter('lyns_is_short_callback', function($default_callback, $min_seconds) {
    return function($vid) use ($min_seconds) {
        $seconds = lyns_iso8601_to_seconds($vid['contentDetails']['duration']);
        return ($seconds < $min_seconds);
    };
}, 10, 2);
```

