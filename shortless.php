<?php
/**
 * Plugin Name: Shortless
 * Description: A lightweight WordPress plugin providing a shortcode to embed the **latest non-Shorts YouTube video** from a given channel.
 * Version: 1.0.0
 * Author: Richard Howell
 * License: GPLv2 or later
 * Text Domain: latest-youtube-no-shorts
 */

if (!defined('ABSPATH')) exit;

define('LYNS_PLUGIN_VER', '1.1.0');
define('LYNS_OPTION_KEY', 'lyns_youtube_api_key_enc');

/**
 * Retrieve the YouTube API key securely.
 * Priority: filter -> constant -> environment -> encrypted option.
 * You can inject a key from a secrets manager with:
 *   add_filter('lyns_youtube_api_key', fn() => 'YOUR_API_KEY');
 */
function lyns_get_api_key() {
    // 1) Allow hosts/bootstraps to inject via filter (e.g., from a secrets manager)
    $key = apply_filters('lyns_youtube_api_key', null);
    if (!empty($key)) return $key;

    // 2) Constant (define in wp-config.php)
    if (defined('YOUTUBE_API_KEY') && YOUTUBE_API_KEY) {
        return YOUTUBE_API_KEY;
    }

    // 3) Environment variable (set in hosting panel/CI)
    $env = getenv('YOUTUBE_API_KEY');
    if (!empty($env)) return $env;

    // 4) Encrypted option (set via plugin settings page)
    $enc = get_option(LYNS_OPTION_KEY, '');
    if (!empty($enc)) {
        $dec = lyns_decrypt_key($enc);
        if (!empty($dec)) return $dec;
    }

    return '';
}

/**
 * Encrypt/decrypt helpers using AUTH_KEY/SECURE_AUTH_KEY as the secret.
 * We avoid storing plaintext in the DB.
 */
function lyns_get_cipher_key() {
    // Prefer AUTH_KEY; fall back to SECURE_AUTH_KEY; fall back to a static string (rare)
    $salt = (defined('AUTH_KEY') && AUTH_KEY) ? AUTH_KEY : ((defined('SECURE_AUTH_KEY') && SECURE_AUTH_KEY) ? SECURE_AUTH_KEY : 'lynsyoutubefallback');
    // Derive fixed-length binary key
    return hash('sha256', $salt, true);
}

function lyns_encrypt_key($plaintext) {
    $plaintext = (string)$plaintext;
    if ($plaintext === '') return '';
    if (!function_exists('openssl_encrypt')) return ''; // Fail closed if OpenSSL is missing
    $key = lyns_get_cipher_key();
    $iv  = random_bytes(16);
    $ct  = openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    if ($ct === false) return '';
    return base64_encode($iv . $ct);
}

function lyns_decrypt_key($encoded) {
    $encoded = (string)$encoded;
    if ($encoded === '') return '';
    if (!function_exists('openssl_decrypt')) return '';
    $blob = base64_decode($encoded, true);
    if ($blob === false || strlen($blob) <= 16) return '';
    $iv  = substr($blob, 0, 16);
    $ct  = substr($blob, 16);
    $key = lyns_get_cipher_key();
    $pt  = openssl_decrypt($ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    return $pt ?: '';
}

/**
 * Convert ISO8601 duration (PT#H#M#S) to seconds.
 */
function lyns_iso8601_to_seconds($iso) {
    $iso = (string)$iso;
    if ($iso === '') return 0;
    $pattern = '/^PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/';
    if (!preg_match($pattern, $iso, $m)) return 0;
    $h = isset($m[1]) ? (int)$m[1] : 0;
    $mn = isset($m[2]) ? (int)$m[2] : 0;
    $s = isset($m[3]) ? (int)$m[3] : 0;
    return $h * 3600 + $mn * 60 + $s;
}

/**
 * Fetch latest non-Shorts video ID for a channel.
 * Strategy:
 *  - search.list order=date to get recent uploads
 *  - videos.list to get contentDetails.snippet
 *  - Filter out Shorts by duration < $min_seconds and titles mentioning "shorts" / "#shorts" (case-insensitive)
 * Caches result with a transient for 30 minutes.
 *
 * @param string $channel_id
 * @param int $max_check   How many recent videos to scan (5..50)
 * @param int $min_seconds Minimum duration to consider "not a Short" (default 60)
 * @return string|WP_Error Video ID or error
 */
function lyns_get_latest_normal_video_id($channel_id, $max_check = 30, $min_seconds = 60) {
    $channel_id = trim((string)$channel_id);
    $max_check  = (int)$max_check;
    $min_seconds = (int)$min_seconds;

    if ($channel_id === '') {
        return new WP_Error('lyns_missing_channel', 'Channel ID is required.');
    }
    $max_check = min(max($max_check, 5), 50);
    $min_seconds = max($min_seconds, 1);

    $transient_key = 'lyns_latest_' . md5($channel_id . '|' . $max_check . '|' . $min_seconds);
    $cached = get_transient($transient_key);
    if ($cached) return $cached;

    $api_key = lyns_get_api_key();
    if ($api_key === '') {
        return new WP_Error('lyns_no_api_key', 'YouTube API key is not configured.');
    }

    // Step 1: search.list – recent uploads
    $search_url = add_query_arg([
        'part'       => 'snippet',
        'channelId'  => $channel_id,
        'order'      => 'date',
        'type'       => 'video',
        'maxResults' => $max_check,
        'key'        => $api_key,
    ], 'https://www.googleapis.com/youtube/v3/search');

    $res = wp_remote_get($search_url, [
        'timeout'    => 12,
        'user-agent' => 'LYNS/' . LYNS_PLUGIN_VER . '; ' . home_url('/'),
    ]);
    if (is_wp_error($res)) return $res;

    $code = wp_remote_retrieve_response_code($res);
    $body = json_decode(wp_remote_retrieve_body($res), true);
    if ($code !== 200 || empty($body['items'])) {
        return new WP_Error('lyns_no_results', 'No recent videos found or API error.');
    }

    $video_ids = array_values(array_filter(array_map(
        fn($item) => $item['id']['videoId'] ?? null,
        $body['items']
    )));
    if (empty($video_ids)) {
        return new WP_Error('lyns_no_ids', 'No video IDs retrieved.');
    }

    // Step 2: videos.list – details for duration/title filtering
    $videos_url = add_query_arg([
        'part' => 'contentDetails,snippet',
        'id'   => implode(',', $video_ids),
        'key'  => $api_key,
    ], 'https://www.googleapis.com/youtube/v3/videos');

    $vres = wp_remote_get($videos_url, [
        'timeout'    => 12,
        'user-agent' => 'LYNS/' . LYNS_PLUGIN_VER . '; ' . home_url('/'),
    ]);
    if (is_wp_error($vres)) return $vres;

    $vcode = wp_remote_retrieve_response_code($vres);
    $vbody = json_decode(wp_remote_retrieve_body($vres), true);
    if ($vcode !== 200 || empty($vbody['items'])) {
        return new WP_Error('lyns_no_video_data', 'No video details found or API error.');
    }

    // Allow overriding the "is this a Short?" logic via a filter.
    $is_short_cb = function(array $vid) use ($min_seconds) {
        $title = strtolower($vid['snippet']['title'] ?? '');
        $dur_iso = $vid['contentDetails']['duration'] ?? 'PT0S';
        $seconds = lyns_iso8601_to_seconds($dur_iso);

        $looks_like_short = ($seconds < $min_seconds)
            || strpos($title, 'shorts') !== false
            || strpos($title, '#shorts') !== false;

        return (bool)$looks_like_short;
    };
    $is_short_cb = apply_filters('lyns_is_short_callback', $is_short_cb, $min_seconds);

    foreach ($vbody['items'] as $vid) {
        if (!is_callable($is_short_cb)) break;
        if (call_user_func($is_short_cb, $vid)) continue;

        $video_id = $vid['id'] ?? null;
        if ($video_id) {
            set_transient($transient_key, $video_id, 30 * MINUTE_IN_SECONDS);
            return $video_id;
        }
    }

    return new WP_Error('lyns_only_shorts', 'Only Shorts found in recent uploads.');
}

/**
 * Shortcode: [latest_normal_youtube_video channel_id="UCxxxx" width="100%" aspect="16:9" min_seconds="60" max_check="15"]
 */
function lyns_shortcode($atts) {
    $atts = shortcode_atts([
        'channel_id' => '',
        'width'      => '100%',
        'aspect'     => '16:9',
        'min_seconds'=> '60',
        'max_check'  => '15',
        'class'      => '',       // optional extra class for wrapper
        'title'      => 'Latest video', // iframe title
    ], $atts, 'latest_normal_youtube_video');

    $channel_id  = sanitize_text_field($atts['channel_id']);
    $width       = sanitize_text_field($atts['width']);
    $aspect      = preg_replace('/[^0-9:]/', '', $atts['aspect']);
    $min_seconds = max(1, (int)$atts['min_seconds']);
    $max_check   = max(5, (int)$atts['max_check']);
    $extra_class = sanitize_html_class($atts['class']);
    $iframe_title= sanitize_text_field($atts['title']);

    if ($channel_id === '') {
        return '<em>Shortless: please provide channel_id.</em>';
    }

    $video_id = lyns_get_latest_normal_video_id($channel_id, $max_check, $min_seconds);

    if (is_wp_error($video_id)) {
        if (current_user_can('manage_options')) {
            return '<em>Shortless error: ' . esc_html($video_id->get_error_message()) . '</em>';
        }
        return ''; // Quiet fail for non-admins
    }

    // Responsive ratio box
    $w = 16; $h = 9;
    if (strpos($aspect, ':') !== false) {
        [$aw, $ah] = array_map('intval', explode(':', $aspect, 2));
        if ($aw > 0 && $ah > 0) { $w = $aw; $h = $ah; }
    }
    $padding = ($h / $w) * 100;

    ob_start();
    ?>
    <div class="lyns-video-wrap <?php echo esc_attr($extra_class); ?>" style="position:relative;width:<?php echo esc_attr($width); ?>;max-width:100%;">
        <div style="padding-top:<?php echo esc_attr($padding); ?>%;"></div>
        <iframe
            src="https://www.youtube.com/embed/<?php echo esc_attr($video_id); ?>?rel=0"
            style="position:absolute;top:0;left:0;width:100%;height:100%;border:0;"
            allowfullscreen
            loading="lazy"
            title="<?php echo esc_attr($iframe_title); ?>">
        </iframe>
    </div>
    <?php
    return ob_get_clean();
}
add_shortcode('latest_normal_youtube_video', 'lyns_shortcode');

/**
 * Admin settings page for encrypted API key storage (optional).
 * Only used if no filter/constant/env var is provided.
 */
add_action('admin_menu', function () {
    add_options_page(
        __('Shortless', 'latest-youtube-no-shorts'),
        __('Shortless', 'latest-youtube-no-shorts'),
        'manage_options',
        'lyns-youtube-settings',
        'lyns_render_settings_page'
    );
});

function lyns_render_settings_page() {
    if (!current_user_can('manage_options')) return;

    $notice = '';
    if (isset($_POST['lyns_api_key_nonce']) && wp_verify_nonce($_POST['lyns_api_key_nonce'], 'lyns_save_api_key')) {
        $raw = isset($_POST['lyns_api_key']) ? trim(wp_unslash($_POST['lyns_api_key'])) : '';
        if ($raw === '') {
            delete_option(LYNS_OPTION_KEY);
            $notice = __('API key removed.', 'latest-youtube-no-shorts');
        } else {
            update_option(LYNS_OPTION_KEY, lyns_encrypt_key($raw), false); // autoload = no
            $notice = __('API key saved.', 'latest-youtube-no-shorts');
        }
    }

    $has_env   = !empty(getenv('YOUTUBE_API_KEY'));
    $has_const = defined('YOUTUBE_API_KEY') && YOUTUBE_API_KEY;
    $enc       = get_option(LYNS_OPTION_KEY, '');
    $masked    = $enc ? str_repeat('•', 10) . ' (' . esc_html__('encrypted', 'latest-youtube-no-shorts') . ')' : '';

    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Shortless – Settings', 'latest-youtube-no-shorts'); ?></h1>

        <?php if ($notice): ?>
            <div class="notice notice-success is-dismissible"><p><?php echo esc_html($notice); ?></p></div>
        <?php endif; ?>

        <p><strong><?php esc_html_e('Key resolution order:', 'latest-youtube-no-shorts'); ?></strong> <?php esc_html_e('Filter → Constant → Environment variable → Encrypted option.', 'latest-youtube-no-shorts'); ?></p>

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Constant (wp-config.php)', 'latest-youtube-no-shorts'); ?></th>
                <td><?php echo $has_const ? '<code>YOUTUBE_API_KEY</code> ' . esc_html__('detected', 'latest-youtube-no-shorts') : esc_html__('Not set', 'latest-youtube-no-shorts'); ?></td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Environment variable', 'latest-youtube-no-shorts'); ?></th>
                <td><?php echo $has_env ? '<code>YOUTUBE_API_KEY</code> ' . esc_html__('detected', 'latest-youtube-no-shorts') : esc_html__('Not set', 'latest-youtube-no-shorts'); ?></td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Encrypted option', 'latest-youtube-no-shorts'); ?></th>
                <td><?php echo $enc ? esc_html__('Present', 'latest-youtube-no-shorts') : esc_html__('Not set', 'latest-youtube-no-shorts'); ?> <?php echo $masked ? ' — ' . esc_html($masked) : ''; ?></td>
            </tr>
        </table>

        <hr>

        <form method="post">
            <?php wp_nonce_field('lyns_save_api_key', 'lyns_api_key_nonce'); ?>
            <h2><?php esc_html_e('Store API Key (encrypted)', 'latest-youtube-no-shorts'); ?></h2>
            <p><?php esc_html_e('Only used if no filter/constant/env var is provided. Value is encrypted at rest using your WordPress salts.', 'latest-youtube-no-shorts'); ?></p>
            <p>
                <label for="lyns_api_key"><?php esc_html_e('YouTube API key:', 'latest-youtube-no-shorts'); ?></label><br>
                <input type="password" id="lyns_api_key" name="lyns_api_key" class="regular-text" autocomplete="new-password" placeholder="<?php esc_attr_e('Paste key (leave blank to remove)', 'latest-youtube-no-shorts'); ?>">
            </p>
            <p><button class="button button-primary"><?php esc_html_e('Save', 'latest-youtube-no-shorts'); ?></button></p>
        </form>

        <p><em><?php esc_html_e('Tip: For production, prefer an environment variable or a hosting secret injected via the lyns_youtube_api_key filter.', 'latest-youtube-no-shorts'); ?></em></p>
    </div>
    <?php
}

/**
 * Add quick link to settings from the Plugins screen.
 */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function($links){
    if (current_user_can('manage_options')) {
        $links[] = '<a href="' . esc_url(admin_url('options-general.php?page=lyns-youtube-settings')) . '">' . esc_html__('Settings', 'latest-youtube-no-shorts') . '</a>';
    }
    return $links;
});