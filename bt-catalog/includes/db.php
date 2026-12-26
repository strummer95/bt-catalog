<?php
/**
 * BT Catalog — database layer.
 *
 * One row per style. Filled from the S&S (later SanMar) API by the ingest step.
 * Nothing here reaches outside the BT WordPress database at render time.
 */
if (!defined('ABSPATH')) exit;

/** Fully-qualified table name (respects the site's table prefix). */
function bt_cat_table() {
    global $wpdb;
    return $wpdb->prefix . 'bt_catalog';
}

/**
 * Ordered featured entries for the default page.
 * Each line is one entry: a style number, optionally prefixed with a brand,
 * e.g. "5000", "Gildan 5000", "Bella Canvas 3001". The LAST token on a line
 * is the style number; anything before it is the brand (for disambiguation,
 * since multiple brands reuse numbers like 5000).
 * Returns array of ['style'=>..., 'brand'=>...].
 */
function bt_cat_featured() {
    $raw = (string) get_option('bt_cat_featured', '');
    if (trim($raw) === '') return array();
    $lines = preg_split('/[\r\n,]+/', $raw);
    $out = array();
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = preg_split('/\s+/', $line);
        if (count($parts) > 1) {
            $style = array_pop($parts);
            $brand = trim(implode(' ', $parts));
        } else {
            $style = $parts[0];
            $brand = '';
        }
        $out[] = array('style' => $style, 'brand' => $brand);
    }
    return $out;
}

/**
 * Which supplier wins when both carry the same brand and style number.
 *
 * S&S won from the start: the SanMar import simply skipped anything S&S
 * already had. Dillon asked for SanMar to be preferred instead. It is an
 * option rather than a rewrite because this is a trading decision and it can
 * change again; nothing in the code assumes either answer.
 *
 * This only reaches brands whose style numbers MATCH across the two. The
 * full-skip denylist (Gildan, Hanes, Bella+Canvas, Next Level, Comfort
 * Colors, Champion and the rest) exists precisely because SanMar re-codes
 * them - Gildan G500 against 5000 - so there is nothing to compare and those
 * brands stay S&S whatever this says.
 */
function bt_cat_prefer_supplier() {
    $p = strtolower(trim((string) get_option('bt_cat_prefer_supplier', 'sanmar')));
    if ($p !== 'ss' && $p !== 'sanmar') $p = 'sanmar';
    return apply_filters('bt_cat_prefer_supplier', $p);
}

/** Normalize a style number for cross-supplier comparison. */
function bt_cat_style_norm($s) {
    return strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $s));
}

/**
 * Hide the losing copy wherever both suppliers carry the same style.
 *
 * One pass over the table, grouped on the normalized style number, with the
 * same fuzzy brand test the import used (equal, or either contains the
 * other). The loser is flagged `dup_hidden` and NOT deleted or deactivated:
 *   - deleting throws away `retail_override`, which is hand-set;
 *   - `active=0` would drop it out of the nightly S&S reprice (that query
 *     reads active=1), so its cost would go stale and flipping the
 *     preference back would show a year-old price.
 * Hidden rows keep syncing and repricing; they are simply not offered.
 *
 * Run after any full import and nightly, because bt_cat_upsert() cannot do
 * this per row: a new row cannot know whether its opposite number exists yet,
 * and the two imports do not run together.
 */
function bt_cat_apply_supplier_preference() {
    global $wpdb;
    $t = bt_cat_table();
    $prefer = bt_cat_prefer_supplier();
    $loser  = $prefer === 'sanmar' ? 'ss' : 'sanmar';

    $rows = $wpdb->get_results("SELECT id, supplier, brand, style_no, dup_hidden, detail_done FROM $t", ARRAY_A);
    $byNum = array();
    foreach ((array) $rows as $r) {
        $num = bt_cat_style_norm($r['style_no']);
        if ($num === '') continue;
        $byNum[$num][] = $r;
    }

    $hide = array(); $show = array();
    foreach ($byNum as $group) {
        foreach ($group as $r) {
            $wanted = 0;
            if ($r['supplier'] === $loser) {
                foreach ($group as $other) {
                    if ($other['supplier'] !== $prefer) continue;
                    // A copy that is not on the storefront cannot stand in for this one.
                    if ((int) $other['detail_done'] !== 1) continue;
                    if (bt_cat_brands_match($r['brand'], $other['brand'])) { $wanted = 1; break; }
                }
            }
            if ((int) $r['dup_hidden'] === $wanted) continue;
            if ($wanted) $hide[] = (int) $r['id']; else $show[] = (int) $r['id'];
        }
    }

    foreach (array(array($hide, 1), array($show, 0)) as $job) {
        list($ids, $val) = $job;
        foreach (array_chunk($ids, 500) as $chunk) {
            if (!$chunk) continue;
            $wpdb->query("UPDATE $t SET dup_hidden=$val WHERE id IN (" . implode(',', array_map('intval', $chunk)) . ")");
        }
    }
    update_option('bt_cat_prefer_applied', array('at' => current_time('mysql'), 'prefer' => $prefer,
        'hidden' => count($hide), 'shown' => count($show)), false);
    return array('prefer' => $prefer, 'hidden' => count($hide), 'shown' => count($show));
}

/** Two brand names refer to the same brand: equal, or either contains the other. */
function bt_cat_brands_match($a, $b) {
    $a = bt_cat_brand_norm($a); $b = bt_cat_brand_norm($b);
    if ($a === '' || $b === '') return true;   // nothing to tell them apart on
    if ($a === $b) return true;
    return strpos($a, $b) !== false || strpos($b, $a) !== false;
}

/** Normalize a brand for fuzzy comparison (Bella+Canvas == bellacanvas). */
function bt_cat_brand_norm($b) {
    return preg_replace('/[^a-z0-9]/', '', strtolower((string) $b));
}

/**
 * "Popular" styles: float to the top of EVERY list and get a POPULAR pill.
 * Same brand-aware syntax as featured (one per line/comma; "Gildan 5000").
 * Returns array of ['style'=>..., 'brand'=>...] in configured order.
 */
function bt_cat_popular() {
    $raw = (string) get_option('bt_cat_popular', '');
    if (trim($raw) === '') return array();
    $lines = preg_split('/[\r\n,]+/', $raw);
    $out = array();
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = preg_split('/\s+/', $line);
        if (count($parts) > 1) { $style = array_pop($parts); $brand = trim(implode(' ', $parts)); }
        else { $style = $parts[0]; $brand = ''; }
        $out[] = array('style' => $style, 'brand' => $brand);
    }
    return $out;
}

/**
 * Resolve the featured list to actual catalog rows, in order, brand-aware.
 * Returns array of DB row arrays (id, brand, style_no, name, category, colors, retail, retail_override).
 */
function bt_cat_featured_resolve() {
    global $wpdb;
    $t = bt_cat_table();
    $flist = bt_cat_featured();
    if (empty($flist)) return array();

    $ors = array(); $args = array();
    foreach ($flist as $f) {
        if ($f['brand'] !== '') {
            $ors[] = "(style_no = %s AND REPLACE(REPLACE(REPLACE(REPLACE(LOWER(brand),' ',''),'+',''),'&',''),'-','') = %s)";
            $args[] = $f['style'];
            $args[] = bt_cat_brand_norm($f['brand']);
        } else {
            $ors[] = "(style_no = %s)";
            $args[] = $f['style'];
        }
    }
    // supplier/cost/sale_cost are required by bt_cat_rest_rows_to_items() and
    // bt_cat_price_range() -- omitting them made the featured page compute its
    // colorway price range from an undefined cost and drop the SS/SM/EG tag.
    $sql  = "SELECT id, supplier, brand, style_no, name, category, colors,
                    cost, sale_cost, retail, retail_override
             FROM $t WHERE detail_done=1 AND active=1 AND dup_hidden=0 AND (" . implode(' OR ', $ors) . ")";
    $rows = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);

    $ordered = array(); $seen = array();
    foreach ($flist as $f) {
        $nb = $f['brand'] !== '' ? bt_cat_brand_norm($f['brand']) : '';
        foreach ($rows as $r) {
            if ((string) $r['style_no'] !== (string) $f['style']) continue;
            if ($nb !== '' && bt_cat_brand_norm($r['brand']) !== $nb) continue;
            if (isset($seen[$r['id']])) continue;
            $seen[$r['id']] = true;
            $ordered[] = $r;
            break; // one row per featured line
        }
    }
    return $ordered;
}

/**
 * Create or migrate the cache table. Safe to run repeatedly (dbDelta diffs it).
 *
 * Column notes:
 *   supplier            'ss' | 'sanmar'              (one catalog, many suppliers)
 *   supplier_style_id   the API's internal style id  (lookup key for re-pulls)
 *   style_no            manufacturer style customers search: 5000, 18500, ...
 *   specs / colors      JSON blobs (decoded by the renderer)
 *   cost / sale_cost    YOUR S&S price + sale price (internal; never sent to browser)
 *   tier                good | better | best
 */
function bt_cat_install() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $t       = bt_cat_table();
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE $t (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        supplier VARCHAR(20) NOT NULL DEFAULT 'ss',
        supplier_style_id VARCHAR(40) NOT NULL DEFAULT '',
        style_no VARCHAR(60) NOT NULL DEFAULT '',
        brand VARCHAR(120) NOT NULL DEFAULT '',
        name VARCHAR(255) NOT NULL DEFAULT '',
        category VARCHAR(120) NOT NULL DEFAULT '',
        description MEDIUMTEXT NULL,
        specs MEDIUMTEXT NULL,
        colors MEDIUMTEXT NULL,
        sizes VARCHAR(255) NOT NULL DEFAULT '',
        cost DECIMAL(10,2) NOT NULL DEFAULT 0,
        sale_cost DECIMAL(10,2) NOT NULL DEFAULT 0,
        retail DECIMAL(10,2) NOT NULL DEFAULT 0,
        retail_override DECIMAL(10,2) NULL DEFAULT NULL,
        detail_done TINYINT(1) NOT NULL DEFAULT 0,
        tier VARCHAR(20) NOT NULL DEFAULT '',
        perf TINYINT(1) NOT NULL DEFAULT 0,
        bucket VARCHAR(40) NOT NULL DEFAULT '',
        aud VARCHAR(16) NOT NULL DEFAULT '',
        neck VARCHAR(16) NOT NULL DEFAULT '',
        sleeve VARCHAR(16) NOT NULL DEFAULT '',
        closure VARCHAR(16) NOT NULL DEFAULT '',
        size_set VARCHAR(255) NOT NULL DEFAULT '',
        color_fams VARCHAR(120) NOT NULL DEFAULT '',
        material VARCHAR(16) NOT NULL DEFAULT '',
        active TINYINT(1) NOT NULL DEFAULT 1,
        dup_hidden TINYINT(1) NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        UNIQUE KEY supplier_style (supplier, supplier_style_id),
        KEY style_no (style_no),
        KEY brand (brand),
        KEY category (category),
        KEY active (active),
        KEY dup_hidden (dup_hidden),
        KEY detail_done (detail_done),
        KEY bucket (bucket),
        KEY aud (aud),
        KEY neck (neck),
        KEY sleeve (sleeve),
        KEY closure (closure),
        KEY material (material)
    ) $charset;";

    dbDelta($sql);

    // Seed default "popular" styles once (overridable in Settings). add_option
    // won't overwrite an existing value, so clearing the field later sticks.
    add_option('bt_cat_popular', "Gildan 5000\nGildan 18000\nGildan 18500\nBella Canvas 3001");
}

/**
 * Upsert one style row keyed by (supplier, supplier_style_id).
 * Used by the ingest step. Returns rows affected.
 */
function bt_cat_upsert($row) {
    global $wpdb;
    $t = bt_cat_table();

    $defaults = array(
        'supplier' => 'ss', 'supplier_style_id' => '', 'style_no' => '',
        'brand' => '', 'name' => '', 'category' => '', 'description' => '',
        'specs' => '', 'colors' => '', 'sizes' => '',
        'cost' => 0, 'sale_cost' => 0, 'retail' => 0, 'detail_done' => 1,
        'tier' => '', 'perf' => 0, 'active' => 1,
        'bucket' => '', 'aud' => '', 'neck' => '', 'sleeve' => '', 'closure' => '',
        'size_set' => '', 'color_fams' => '', 'material' => '',
    );
    $row = array_merge($defaults, array_intersect_key($row, $defaults));
    if ($row['tier'] === '' && function_exists('bt_cat_tier_for')) {
        $row['tier'] = bt_cat_tier_for($row['supplier'], $row['style_no']);
    }
    if (function_exists('bt_cat_is_performance')) {
        $row['perf'] = bt_cat_is_performance($row) ? 1 : 0;
    }
    // Gender/age, neckline, sleeve, closure, sizes and color families are all
    // derived from what the supplier gave us — always recomputed on import so
    // a rule change only needs a re-import (or the versioned backfill).
    if (function_exists('bt_cat_derive_attrs')) {
        $row = array_merge($row, bt_cat_derive_attrs($row));
    }
    $row['updated_at'] = current_time('mysql');

    $cols   = implode(',', array_keys($row));
    $place  = implode(',', array_fill(0, count($row), '%s'));
    $update = implode(',', array_map(function ($c) { return "$c=VALUES($c)"; }, array_keys($row)));

    $sql = "INSERT INTO $t ($cols) VALUES ($place) ON DUPLICATE KEY UPDATE $update";
    return $wpdb->query($wpdb->prepare($sql, array_values($row)));
}
