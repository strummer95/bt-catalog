<?php
/**
 * BT Catalog — self-updater (GitHub API, no CDN delay).
 *
 * Reads manifest.json through the GitHub *API* (api.github.com), which reflects
 * a push immediately — unlike raw.githubusercontent.com, which is cached ~5 min.
 * Each release ships a uniquely-named zip so its download URL is never stale.
 */
if (!defined('ABSPATH')) exit;

function bt_cat_gh_repo() {
    $r = bt_cat_opt('gh_repo');
    return $r !== '' ? $r : 'strummer95/bt-catalog';
}

/** Read the manifest through the GitHub API (instant; reflects latest push). */
function bt_cat_update_manifest() {
    $cached = get_transient('bt_cat_manifest');
    if ($cached !== false) return $cached;

    $url  = 'https://api.github.com/repos/' . bt_cat_gh_repo() . '/contents/manifest.json';
    $resp = wp_remote_get($url, array(
        'timeout' => 10,
        'headers' => array(
            'Accept'     => 'application/vnd.github.raw',
            'User-Agent' => 'BT-Catalog-Updater',
        ),
    ));

    $info = array();
    if (!is_wp_error($resp) && (int) wp_remote_retrieve_response_code($resp) === 200) {
        $j = json_decode(wp_remote_retrieve_body($resp), true);
        if (is_array($j)) $info = $j;
    }
    set_transient('bt_cat_manifest', $info, 30 * MINUTE_IN_SECONDS);
    return $info;
}

/**
 * The only place an update may come from: a .zip in this plugin's own repo on
 * raw.githubusercontent.com. A manifest that names any other host or repo is
 * ignored, so a tampered manifest cannot hand WordPress someone else's code.
 */
function bt_cat_update_package_ok($url) {
    $url  = (string) $url;
    $base = 'https://raw.githubusercontent.com/' . bt_cat_gh_repo() . '/';
    return strpos($url, '..') === false
        && preg_match('#^' . preg_quote($base, '#') . '[A-Za-z0-9._/-]+\.zip$#', $url) === 1;
}

add_filter('pre_set_site_transient_update_plugins', 'bt_cat_push_update');
function bt_cat_push_update($transient) {
    if (!is_object($transient) || empty($transient->checked)) return $transient;
    $info = bt_cat_update_manifest();
    if (empty($info['version']) || empty($info['download_url'])) return $transient;
    if (!bt_cat_update_package_ok($info['download_url'])) return $transient;

    $file = plugin_basename(BT_CAT_FILE);
    if (version_compare($info['version'], BT_CAT_VERSION, '>')) {
        $transient->response[$file] = (object) array(
            'slug'        => 'bt-catalog',
            'plugin'      => $file,
            'new_version' => $info['version'],
            'package'     => $info['download_url'],
            'url'         => isset($info['homepage']) ? $info['homepage'] : '',
            'tested'      => isset($info['tested']) ? $info['tested'] : '',
        );
    }
    return $transient;
}

function bt_cat_force_update_check() {
    delete_transient('bt_cat_manifest');
    delete_site_transient('update_plugins');
}

/**
 * manifest.json's `changelog` is one HTML string (see CLAUDE.md's release-test
 * rule) -- passed straight through unchanged. This also tolerates a
 * version-keyed array of {version, date, notes[]} if one is ever produced
 * again, rendering each well-formed entry to HTML for WordPress's "View
 * version details" screen. Any entry that is not a {version, notes} array is
 * skipped rather than crashing the update check: manifest.json's changelog
 * once picked up ~13k stray leftover single-character entries from a botched
 * 0.32.0 edit that treated the HTML string as a list -- see bt-portal's
 * identical bug, same shared release process. tests/release.test.php now
 * guards manifest.json's shape directly; this function is the second layer,
 * covering whatever bt_cat_update_info() is actually handed at runtime.
 */
function bt_cat_changelog_html($changelog) {
    if (is_string($changelog)) return $changelog;
    if (!is_array($changelog)) return '';
    $html = '';
    foreach ($changelog as $entry) {
        if (!is_array($entry) || empty($entry['version']) || empty($entry['notes']) || !is_array($entry['notes'])) continue;
        $html .= '<h4>' . esc_html($entry['version']) . '</h4><ul>';
        foreach ($entry['notes'] as $note) {
            if (!is_string($note) || $note === '') continue;
            $html .= '<li>' . esc_html($note) . '</li>';
        }
        $html .= '</ul>';
    }
    return $html;
}

add_filter('plugins_api', 'bt_cat_update_info', 20, 3);
function bt_cat_update_info($res, $action, $args) {
    if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== 'bt-catalog') return $res;
    $info = bt_cat_update_manifest();
    if (empty($info)) return $res;
    $o = new stdClass();
    $o->name          = 'BT Catalog';
    $o->slug          = 'bt-catalog';
    $o->version       = isset($info['version']) ? $info['version'] : BT_CAT_VERSION;
    $o->author        = 'Duck and Rabbit Co.';
    $o->homepage      = isset($info['homepage']) ? $info['homepage'] : '';
    $o->download_link = (isset($info['download_url']) && bt_cat_update_package_ok($info['download_url'])) ? $info['download_url'] : '';
    $o->tested        = isset($info['tested']) ? $info['tested'] : '';
    $o->sections      = array('changelog' => bt_cat_changelog_html(isset($info['changelog']) ? $info['changelog'] : ''));
    return $o;
}
