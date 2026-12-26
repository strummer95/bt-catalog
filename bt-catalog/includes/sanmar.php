<?php
/**
 * SanMar (PromoStandards) integration — FOUNDATION + CONNECTION TEST.
 *
 * SanMar exposes product data over PromoStandards SOAP services on port 8080.
 * Auth = your SanMar.com username (or customer #) + password. Two prerequisites
 * must be true on the LIVE server before any call works:
 *   1. The SanMar account is onboarded for Web Services access.
 *   2. boomerts.com's outbound server IP is whitelisted by SanMar, and port 8080
 *      is open outbound. (SanMar IP-whitelists callers.)
 *
 * This file only verifies the connection. The full importer (discover → brand
 * filter to SanMar-exclusive lines → product/media/pricing → store supplier='sanmar')
 * is built once the test returns real data.
 */
if (!defined('ABSPATH')) exit;

if (!defined('BT_SANMAR_WSDL_PRODUCT')) define('BT_SANMAR_WSDL_PRODUCT', 'https://ws.sanmar.com:8080/promostandards/ProductDataServiceBinding?wsdl');
if (!defined('BT_SANMAR_WSDL_MEDIA'))   define('BT_SANMAR_WSDL_MEDIA',   'https://ws.sanmar.com:8080/promostandards/MediaContentServiceBinding?wsdl');
if (!defined('BT_SANMAR_WSDL_PRICE'))   define('BT_SANMAR_WSDL_PRICE',   'https://ws.sanmar.com:8080/promostandards/PricingAndConfigurationServiceBinding?wsdl');

function bt_cat_sanmar_creds() {
    return array(
        'id'   => trim((string) get_option('bt_cat_sanmar_id', '')),
        'pw'   => bt_cat_sanmar_pw(),
        'cust' => trim((string) get_option('bt_cat_sanmar_cust', '')),
    );
}

/**
 * Build a SOAP client for a SanMar PromoStandards WSDL. Returns array
 * ['client'=>SoapClient|null, 'error'=>string|null].
 */
function bt_cat_sanmar_client($wsdl) {
    if (!class_exists('SoapClient')) {
        return array('client' => null, 'error' => 'PHP SOAP extension (php-soap) is not enabled on this server. It must be enabled to talk to SanMar.');
    }
    try {
        $client = new SoapClient($wsdl, array(
            'trace'              => 1,
            'exceptions'         => true,
            'connection_timeout' => 25,
            'cache_wsdl'         => defined('WSDL_CACHE_NONE') ? WSDL_CACHE_NONE : 0,
            'user_agent'         => 'BTCatalog/' . (defined('BT_CAT_VERSION') ? BT_CAT_VERSION : '0'),
        ));
        return array('client' => $client, 'error' => null);
    } catch (Throwable $e) {
        return array('client' => null, 'error' => 'Could not load the SanMar WSDL (' . $wsdl . '). This usually means the server IP is not whitelisted by SanMar, port 8080 is blocked, or the account is not onboarded for Web Services. Raw: ' . $e->getMessage());
    }
}

/**
 * Connection test: pull one known SanMar-exclusive style (Port & Company PC61)
 * via PromoStandards Product Data getProduct. Returns a structured result.
 */
function bt_cat_sanmar_test($style = 'PC61') {
    $creds = bt_cat_sanmar_creds();
    if ($creds['id'] === '' || $creds['pw'] === '') {
        return array('ok' => false, 'message' => 'Enter your SanMar username/customer # and password first, then save.');
    }

    $c = bt_cat_sanmar_client(BT_SANMAR_WSDL_PRODUCT);
    if ($c['client'] === null) {
        return array('ok' => false, 'message' => $c['error']);
    }
    $client = $c['client'];

    $args = array(
        'wsVersion'            => '1.0.0',
        'id'                   => $creds['id'],
        'password'             => $creds['pw'],
        'localizationCountry'  => 'US',
        'localizationLanguage' => 'en',
        'productId'            => $style,
    );

    try {
        $resp = $client->getProduct($args);
    } catch (SoapFault $f) {
        return array(
            'ok'      => false,
            'message' => 'SanMar returned a SOAP fault: ' . $f->getMessage(),
            'detail'  => method_exists($client, '__getLastResponse') ? (string) $client->__getLastResponse() : '',
        );
    } catch (Throwable $e) {
        return array('ok' => false, 'message' => 'Request error: ' . $e->getMessage());
    }

    // Try to surface something human from the response without assuming exact shape.
    $json = json_decode(json_encode($resp), true);
    $err  = is_array($json) ? bt_cat_sanmar_find_key($json, array('description', 'Description', 'message', 'Message')) : null;
    $errCode = is_array($json) ? bt_cat_sanmar_find_key($json, array('code', 'Code')) : null;
    // If there's an ErrorMessage block, treat as failure.
    if (is_array($json) && (isset($json['ErrorMessage']) || isset($json['errorMessage']))) {
        return array(
            'ok'      => false,
            'message' => 'SanMar rejected the request' . ($errCode ? ' (code ' . $errCode . ')' : '') . ': ' . ($err ?: 'unknown error') . '. The request format needs adjusting — use Preview structure and send me the output.',
            'detail'  => method_exists($client, '__getLastRequest') ? (string) $client->__getLastRequest() : '',
        );
    }
    $name = '';
    if (is_array($json)) {
        $flat = bt_cat_sanmar_find_key($json, array('productName', 'ProductName', 'productBrand', 'ProductBrand'));
        if ($flat !== null) $name = is_scalar($flat) ? (string) $flat : '';
    }

    return array(
        'ok'      => true,
        'message' => 'Connected to SanMar. Pulled style "' . $style . '"' . ($name !== '' ? ' — ' . $name : '') . '.',
        'detail'  => method_exists($client, '__getLastResponse') ? substr((string) $client->__getLastResponse(), 0, 4000) : '',
    );
}

/** Recursively find the first value for any of the given keys. */
function bt_cat_sanmar_find_key($arr, $keys) {
    foreach ((array) $arr as $k => $v) {
        if (in_array($k, $keys, true) && is_scalar($v) && $v !== '') return $v;
        if (is_array($v)) { $r = bt_cat_sanmar_find_key($v, $keys); if ($r !== null) return $r; }
    }
    return null;
}

/**
 * Pull getProduct for one style and return its structure as readable JSON,
 * trimmed so big part arrays don't flood the screen. Used to design the parser.
 */
function bt_cat_sanmar_preview($style = 'PC61') {
    $creds = bt_cat_sanmar_creds();
    if ($creds['id'] === '' || $creds['pw'] === '') return array('ok' => false, 'message' => 'Save credentials first.');
    $c = bt_cat_sanmar_client(BT_SANMAR_WSDL_PRODUCT);
    if ($c['client'] === null) return array('ok' => false, 'message' => $c['error']);
    try {
        $resp = $c['client']->getProduct(array(
            'wsVersion' => '1.0.0', 'id' => $creds['id'], 'password' => $creds['pw'],
            'localizationCountry' => 'US', 'localizationLanguage' => 'en', 'productId' => $style,
        ));
    } catch (Throwable $e) {
        $req = method_exists($c['client'], '__getLastRequest') ? (string) $c['client']->__getLastRequest() : '';
        return array('ok' => false, 'message' => $e->getMessage(), 'json' => "REQUEST WE SENT:\n" . $req);
    }
    $req  = method_exists($c['client'], '__getLastRequest') ? (string) $c['client']->__getLastRequest() : '';
    $data = json_decode(json_encode($resp), true);
    // Trim any large numeric-indexed arrays (part lists) to first 2 entries for readability.
    $data = bt_cat_sanmar_trim($data, 2);
    $out  = "REQUEST WE SENT:\n" . $req . "\n\n----------\n\nRESPONSE (part arrays trimmed to 2):\n" . wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return array('ok' => true, 'message' => 'Diagnostic for "' . $style . '":', 'json' => $out);
}

/** Trim large sequential arrays to $max entries (recursive), to keep previews readable. */
function bt_cat_sanmar_trim($v, $max) {
    if (!is_array($v)) return $v;
    $isList = (array_keys($v) === range(0, count($v) - 1));
    if ($isList && count($v) > $max) {
        $v = array_slice($v, 0, $max);
        $v[] = '… (trimmed)';
    }
    foreach ($v as $k => $vv) {
        if ($vv === '… (trimmed)') continue;
        $v[$k] = bt_cat_sanmar_trim($vv, $max);
    }
    return $v;
}

/** Normalize a PromoStandards node that may be a single object or a list into a list. */
function bt_cat_sanmar_list($node) {
    if (!is_array($node)) return array();
    // associative (single object) vs sequential (already a list)
    if (array_keys($node) === range(0, count($node) - 1)) return $node;
    return array($node);
}

/** Generic SanMar SOAP call. Returns ['ok','data','error','request']. */
function bt_cat_sanmar_call($wsdl, $method, $args) {
    $c = bt_cat_sanmar_client($wsdl);
    if ($c['client'] === null) return array('ok' => false, 'error' => $c['error'], 'request' => '');
    try {
        $resp = $c['client']->$method($args);
    } catch (Throwable $e) {
        $req = method_exists($c['client'], '__getLastRequest') ? (string) $c['client']->__getLastRequest() : '';
        return array('ok' => false, 'error' => $e->getMessage(), 'request' => $req);
    }
    $req  = method_exists($c['client'], '__getLastRequest') ? (string) $c['client']->__getLastRequest() : '';
    $data = json_decode(json_encode($resp), true);
    if (is_array($data) && (isset($data['ErrorMessage']) || isset($data['errorMessage']))) {
        $desc = bt_cat_sanmar_find_key($data, array('description', 'message'));
        return array('ok' => false, 'error' => 'SanMar: ' . ($desc ?: 'error'), 'request' => $req, 'data' => $data);
    }
    return array('ok' => true, 'data' => $data, 'request' => $req);
}

/** getProduct (1.0.0) -> structured product. */
function bt_cat_sanmar_product($style) {
    $cr = bt_cat_sanmar_creds();
    $r = bt_cat_sanmar_call(BT_SANMAR_WSDL_PRODUCT, 'getProduct', array(
        'wsVersion' => '1.0.0', 'id' => $cr['id'], 'password' => $cr['pw'],
        'localizationCountry' => 'US', 'localizationLanguage' => 'en', 'productId' => $style,
    ));
    if (!$r['ok']) return $r;
    $p = isset($r['data']['Product']) ? $r['data']['Product'] : array();

    $desc = isset($p['description']) ? (is_array($p['description']) ? implode(' ', array_filter($p['description'], 'is_string')) : (string) $p['description']) : '';
    $cat  = bt_cat_sanmar_find_key(isset($p['ProductCategoryArray']) ? $p['ProductCategoryArray'] : array(), array('category')) ?: '';

    $colors = array();  // colorName => true (ordered)
    $sizes  = array();  // labelSize => true (ordered)
    $parts  = isset($p['ProductPartArray']['ProductPart']) ? bt_cat_sanmar_list($p['ProductPartArray']['ProductPart']) : array();
    foreach ($parts as $part) {
        $cn = bt_cat_sanmar_find_key(isset($part['ColorArray']) ? $part['ColorArray'] : array(), array('colorName'));
        $sz = isset($part['ApparelSize']['labelSize']) ? $part['ApparelSize']['labelSize'] : null;
        if ($cn) $colors[$cn] = true;
        if ($sz) $sizes[$sz] = true;
    }
    return array(
        'ok'       => true,
        'brand'    => isset($p['productBrand']) ? $p['productBrand'] : '',
        'name'     => isset($p['productName']) ? $p['productName'] : $style,
        'category' => $cat,
        'desc'     => $desc,
        'colors'   => array_keys($colors),
        'sizes'    => array_keys($sizes),
        'request'  => $r['request'],
    );
}

/** getMediaContent -> [colorName => image url]. Tries wsVersion 1.1.0. */
function bt_cat_sanmar_media($style) {
    $cr = bt_cat_sanmar_creds();
    $r = bt_cat_sanmar_call(BT_SANMAR_WSDL_MEDIA, 'getMediaContent', array(
        'wsVersion' => '1.1.0', 'id' => $cr['id'], 'password' => $cr['pw'],
        'mediaType' => 'Image', 'productId' => $style,
    ));
    if (!$r['ok']) return $r;
    $byColor  = array();  // color => list of garment photo urls
    $swatches = array();  // color => swatch asset url
    if (isset($r['data']['MediaContentArray']['MediaContent'])) $list = bt_cat_sanmar_list($r['data']['MediaContentArray']['MediaContent']);
    else $list = array();
    foreach ($list as $m) {
        $url   = bt_cat_sanmar_find_key($m, array('url'));
        $color = bt_cat_sanmar_find_key($m, array('color', 'colorName'));
        if (!$url || !$color) continue;
        // A swatch is a flat colour chip, not a garment photo. When SanMar sends
        // one, keep it (it beats any derived hex) and keep it OUT of the photo
        // ranking, where a small chip could otherwise win the product image.
        $cls = bt_cat_sanmar_find_key($m, array('classTypeName', 'classType'));
        if (bt_cat_sanmar_is_swatch($url, $cls)) {
            if (!isset($swatches[$color])) $swatches[$color] = $url;
            continue;
        }
        if (!isset($byColor[$color])) $byColor[$color] = array();
        $byColor[$color][] = $url;
    }
    $out = array();
    foreach ($byColor as $color => $urls) {
        $out[$color] = bt_cat_sanmar_best_image($urls);
    }
    return array('ok' => true, 'images' => $out, 'swatches' => $swatches, 'count' => count($list), 'request' => $r['request']);
}

/** True when a media entry is a colour chip rather than a garment photo. */
function bt_cat_sanmar_is_swatch($url, $classType = '') {
    $u = strtolower((string) $url);
    if (strpos($u, 'swatch') !== false) return true;
    $c = strtolower((string) $classType);
    return $c !== '' && strpos($c, 'swatch') !== false;
}

/** Prefer a front-facing image: model_front > flat_front > *front* > first. */
function bt_cat_sanmar_best_image($urls) {
    $rank = function ($u) {
        $u = strtolower($u);
        if (strpos($u, 'model_front') !== false) return 0;
        if (strpos($u, 'flat_front') !== false)  return 1;
        if (strpos($u, 'front') !== false)        return 2;
        if (strpos($u, 'back') !== false)          return 9;
        return 5;
    };
    usort($urls, function ($a, $b) use ($rank) { return $rank($a) - $rank($b); });
    return $urls[0];
}

/**
 * Piece price for one part from its PartPrice rows. Rows outside their
 * effective/expiry window are dropped (a past or future sale row was being
 * read as today's cost), then the smallest-minQuantity row wins. A date that
 * doesn't parse is treated as open. If every row is dated out, fall back to
 * all of them rather than pricing the part at 0.
 */
function bt_cat_sanmar_piece_price($rows, $now = null) {
    $now = $now === null ? time() : $now;
    $live = array();
    foreach ($rows as $row) {
        $pr = isset($row['price']) ? (float) $row['price'] : 0;
        if ($pr <= 0) continue;
        $eff = !empty($row['priceEffectiveDate']) ? strtotime((string) $row['priceEffectiveDate']) : false;
        $exp = !empty($row['priceExpiryDate'])    ? strtotime((string) $row['priceExpiryDate'])    : false;
        // expiry is often date-only (midnight), so give it the whole day
        $row['_live'] = !(($eff && $eff > $now) || ($exp && $exp + 86400 < $now));
        $live[] = $row;
    }
    $use = array_filter($live, function ($r) { return $r['_live']; });
    if (!$use) $use = $live;
    $best = null; $bestQty = PHP_INT_MAX;
    foreach ($use as $row) {
        $q  = isset($row['minQuantity']) ? (int) $row['minQuantity'] : 1;
        $pr = (float) $row['price'];
        if ($q < $bestQty || ($q === $bestQty && $pr < $best)) { $bestQty = $q; $best = $pr; }
    }
    return $best;
}

/**
 * Style cost from per-part piece prices: the lowest price carried by a real
 * share of the parts (at least a quarter as many as the biggest price group).
 * Plain MIN across parts let one odd part (a closeout colour, a stray SKU)
 * set the price for the whole style, which priced PC78ZH below even SanMar's
 * sale price. A plain mode fails the other way: S-XL and 3XL-6XL are both
 * four sizes, so a few missing base parts hand the style the 3XL price.
 */
function bt_cat_sanmar_style_cost($piece) {
    if (!$piece) return 0;
    $n = array();
    foreach ($piece as $pr) { $k = number_format((float) $pr, 2, '.', ''); $n[$k] = (isset($n[$k]) ? $n[$k] : 0) + 1; }
    $floor = max($n) / 4;
    $win = null;
    foreach ($n as $k => $c) if ($c >= $floor && ($win === null || (float) $k < $win)) $win = (float) $k;
    return $win;
}

/** getConfigurationAndPricing -> piece (your) cost. wsVersion 1.0.0, Customer pricing. */
function bt_cat_sanmar_pricing($style) {
    $cr = bt_cat_sanmar_creds();
    $r = bt_cat_sanmar_call(BT_SANMAR_WSDL_PRICE, 'getConfigurationAndPricing', array(
        'wsVersion' => '1.0.0', 'id' => $cr['id'], 'password' => $cr['pw'],
        'productId' => $style, 'currency' => 'USD', 'fobId' => '1',
        'priceType' => 'Customer', 'localizationCountry' => 'US', 'localizationLanguage' => 'en',
        'configurationType' => 'Blank',
    ));
    if (!$r['ok']) return $r;
    // Structure: Configuration.PartArray.Part[] -> each PartPriceArray.PartPrice (single or list of qty breaks).
    $parts = isset($r['data']['Configuration']['PartArray']['Part'])
        ? bt_cat_sanmar_list($r['data']['Configuration']['PartArray']['Part']) : array();
    $piece = array();
    $detail = array();
    foreach ($parts as $p) {
        $pp = isset($p['PartPriceArray']['PartPrice']) ? bt_cat_sanmar_list($p['PartPriceArray']['PartPrice']) : array();
        $best = bt_cat_sanmar_piece_price($pp);
        if ($best !== null) $piece[] = $best;
        $detail[] = array('part' => isset($p['partId']) ? (string) $p['partId'] : '', 'piece' => $best, 'rows' => $pp);
    }
    if (!$piece) return array('ok' => false, 'error' => 'SanMar returned no prices for ' . $style, 'request' => $r['request']);
    return array('ok' => true, 'cost' => bt_cat_sanmar_style_cost($piece), 'min' => min($piece), 'parts' => $detail, 'request' => $r['request']);
}

/**
 * Pricing check for one style: what the parser takes as cost, the spread of
 * piece prices across parts, the raw breaks on the cheapest part, and what is
 * stored now. Plain text so it can be pasted back.
 */
function bt_cat_sanmar_preview_pricing($style = 'PC61') {
    global $wpdb;
    $pr = bt_cat_sanmar_pricing($style);
    if (empty($pr['ok'])) return array('ok' => false, 'message' => $pr['error'] ?? 'pricing failed', 'json' => "REQUEST:\n" . ($pr['request'] ?? ''));

    $groups = array();
    $cheap  = null;
    foreach ($pr['parts'] as $d) {
        if ($d['piece'] === null) continue;
        $k = number_format((float) $d['piece'], 2);
        if (!isset($groups[$k])) $groups[$k] = array();
        $groups[$k][] = $d['part'];
        if ($cheap === null || $d['piece'] < $cheap['piece']) $cheap = $d;
    }
    ksort($groups, SORT_NUMERIC);
    $out = "Piece price -> parts\n";
    foreach ($groups as $k => $ids) {
        $out .= sprintf("  $%s  x%d  (%s%s)\n", $k, count($ids), implode(', ', array_slice($ids, 0, 6)), count($ids) > 6 ? ', ...' : '');
    }
    if ($cheap) {
        $out .= "\nCheapest part " . $cheap['part'] . " raw breaks:\n";
        foreach ($cheap['rows'] as $row) {
            $out .= sprintf("  minQty %s  $%s  %s  %s -> %s\n",
                $row['minQuantity'] ?? '?', $row['price'] ?? '?', $row['priceUom'] ?? '',
                $row['priceEffectiveDate'] ?? '-', $row['priceExpiryDate'] ?? '-');
        }
    }
    $cost = (float) $pr['cost'];
    $msg  = sprintf('%s: cost $%.2f -> retail $%.2f (lowest single part $%.2f).', $style, $cost, bt_cat_autoprice($cost), (float) $pr['min']);
    $row  = $wpdb->get_row($wpdb->prepare("SELECT cost, retail, retail_override FROM " . bt_cat_table() . " WHERE supplier='sanmar' AND supplier_style_id=%s", $style), ARRAY_A);
    if ($row) {
        $msg .= sprintf(' Stored now: cost $%.2f -> retail $%.2f%s.', (float) $row['cost'], (float) $row['retail'],
            ((float) $row['retail_override'] > 0) ? sprintf(' (override $%.2f wins)', (float) $row['retail_override']) : '');
    }
    return array('ok' => true, 'message' => $msg, 'json' => $out);
}

/* ---- SanMar re-price ------------------------------------------------------
   SanMar cost was only ever read at import, so a row imported during a sale
   (or under the old MIN-across-parts parser) kept that price for good. This
   re-pulls pricing only (one call per style) for every imported SanMar row,
   ~25/min in the background, and rewrites cost + auto retail. Manual retail
   overrides are a separate column and are never touched. Queued on every
   plugin update and nightly. */
define('BT_CAT_SM_REPRICE_HOOK', 'bt_cat_sanmar_reprice_tick');
define('BT_CAT_SM_REPRICE_DAILY_HOOK', 'bt_cat_sanmar_reprice_daily');

function bt_cat_sanmar_reprice_pending() {
    $q = get_option('bt_cat_sanmar_reprice_ids', array());
    return is_array($q) ? count($q) : 0;
}

function bt_cat_sanmar_reprice_start() {
    global $wpdb;
    $ids = $wpdb->get_col("SELECT id FROM " . bt_cat_table() . " WHERE supplier='sanmar' ORDER BY id ASC");
    update_option('bt_cat_sanmar_reprice_ids', array_map('intval', (array) $ids), false);
    update_option('bt_cat_sanmar_reprice_changed', 0, false);
    if (!wp_next_scheduled(BT_CAT_SM_REPRICE_HOOK)) wp_schedule_single_event(time() + 5, BT_CAT_SM_REPRICE_HOOK);
    return count($ids);
}

function bt_cat_sanmar_reprice_batch($n = 25) {
    global $wpdb;
    $t = bt_cat_table();
    $q = get_option('bt_cat_sanmar_reprice_ids', array());
    if (!is_array($q)) $q = array();
    $take = array_splice($q, 0, $n);
    $changed = (int) get_option('bt_cat_sanmar_reprice_changed', 0);
    foreach ($take as $id) {
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, supplier_style_id, cost FROM $t WHERE id=%d", (int) $id), ARRAY_A);
        if (!$row) continue;
        $pr = bt_cat_sanmar_pricing($row['supplier_style_id']);
        if (empty($pr['ok']) || (float) $pr['cost'] <= 0) continue;   // keep the stored price on a failed call
        $cost = round((float) $pr['cost'], 2);
        if (abs($cost - (float) $row['cost']) < 0.005) continue;
        // detail_done=1 also releases a style imported without a price.
        $wpdb->update($t, array('cost' => $cost, 'retail' => bt_cat_autoprice($cost), 'detail_done' => 1, 'updated_at' => current_time('mysql')), array('id' => $row['id']));
        $changed++;
    }
    update_option('bt_cat_sanmar_reprice_ids', array_values($q), false);
    update_option('bt_cat_sanmar_reprice_changed', $changed, false);
    if (empty($q)) {
        update_option('bt_cat_sanmar_reprice_last', current_time('mysql') . ' (' . $changed . ' changed)', false);
        // A newly released style may now replace its S&S copy.
        if (function_exists('bt_cat_apply_supplier_preference')) bt_cat_apply_supplier_preference();
        if (function_exists('bt_cat_facets_flush')) bt_cat_facets_flush();
    }
    return array('pending' => count($q), 'changed' => $changed);
}

add_action(BT_CAT_SM_REPRICE_HOOK, function () {
    $b = bt_cat_sanmar_reprice_batch(25);
    if ($b['pending'] > 0 && !wp_next_scheduled(BT_CAT_SM_REPRICE_HOOK)) {
        wp_schedule_single_event(time() + 60, BT_CAT_SM_REPRICE_HOOK);
    }
});
add_action(BT_CAT_SM_REPRICE_DAILY_HOOK, function () {
    if (bt_cat_sanmar_reprice_pending() === 0) bt_cat_sanmar_reprice_start();
});
// Nightly kickoff at 09:00 UTC (4am Central), an hour after the S&S refresh.
add_action('init', function () {
    if (!wp_next_scheduled(BT_CAT_SM_REPRICE_DAILY_HOOK)) {
        wp_schedule_event(strtotime('tomorrow 09:00 UTC'), 'daily', BT_CAT_SM_REPRICE_DAILY_HOOK);
    }
});

/** Assemble a full catalog row for one SanMar style (no DB write). */
function bt_cat_sanmar_assemble($style) {
    $prod  = bt_cat_sanmar_product($style);
    if (!$prod['ok']) return array('ok' => false, 'stage' => 'product', 'error' => $prod['error'] ?? 'product failed', 'request' => $prod['request'] ?? '');
    $media = bt_cat_sanmar_media($style);
    $price = bt_cat_sanmar_pricing($style);

    $images   = (!empty($media['ok'])) ? $media['images'] : array();
    $swatches = (!empty($media['ok']) && isset($media['swatches'])) ? $media['swatches'] : array();
    $colors = array();
    foreach ($prod['colors'] as $cn) {
        $colors[] = array(
            'name'   => $cn,
            // SanMar's feed carries no hex, so derive one from the name — the
            // chip used to fall through to catalog.js's grey default. A real
            // swatch image, when SanMar sends one, still wins over the hex.
            'hex'    => function_exists('bt_cat_color_hex') ? bt_cat_color_hex($cn) : '',
            'img'    => isset($images[$cn]) ? $images[$cn] : '',
            'swatch' => isset($swatches[$cn]) ? $swatches[$cn] : '',
        );
    }
    return array(
        'ok'       => true,
        'brand'    => $prod['brand'],
        'name'     => $prod['name'],
        'category' => $prod['category'],
        'desc'     => $prod['desc'],
        'sizes'    => $prod['sizes'],
        'colors'   => $colors,
        'cost'     => (!empty($price['ok'])) ? $price['cost'] : 0,
        'media_ok' => !empty($media['ok']),
        'media_err'=> empty($media['ok']) ? ($media['error'] ?? '') : '',
        'price_ok' => !empty($price['ok']),
        'price_err'=> empty($price['ok']) ? ($price['error'] ?? '') : '',
    );
}

/* ---------------- Admin submenu ---------------- */
add_action('admin_menu', function () {
    add_submenu_page(
        'bt-catalog',
        'SanMar',
        'SanMar',
        'manage_options',
        'bt-catalog-sanmar',
        'bt_cat_sanmar_page'
    );
});

function bt_cat_sanmar_page() {
    if (!current_user_can('manage_options')) return;

    $test = null;

    if (isset($_POST['bt_cat_save_sanmar'])) {
        check_admin_referer('bt_cat_sanmar');
        update_option('bt_cat_sanmar_id', sanitize_text_field(wp_unslash($_POST['sanmar_id'] ?? '')));
        update_option('bt_cat_sanmar_cust', sanitize_text_field(wp_unslash($_POST['sanmar_cust'] ?? '')));
        if (isset($_POST['sanmar_pw']) && $_POST['sanmar_pw'] !== '') {
            update_option('bt_cat_sanmar_pw', bt_cat_seal(wp_unslash($_POST['sanmar_pw'])));   // stored encrypted, see secrets.php
        }
        echo '<div class="notice notice-success is-dismissible"><p>SanMar credentials saved.</p></div>';
    }

    if (isset($_POST['bt_cat_test_sanmar'])) {
        check_admin_referer('bt_cat_sanmar');
        $test = bt_cat_sanmar_test(sanitize_text_field(wp_unslash($_POST['sanmar_test_style'] ?? 'PC61')) ?: 'PC61');
    }

    $preview = null;
    if (isset($_POST['bt_cat_preview_sanmar'])) {
        check_admin_referer('bt_cat_sanmar');
        $preview = bt_cat_sanmar_preview(sanitize_text_field(wp_unslash($_POST['sanmar_test_style'] ?? 'PC61')) ?: 'PC61');
    }

    $full = null;
    if (isset($_POST['bt_cat_full_sanmar'])) {
        check_admin_referer('bt_cat_sanmar');
        $full = bt_cat_sanmar_assemble(sanitize_text_field(wp_unslash($_POST['sanmar_test_style'] ?? 'PC61')) ?: 'PC61');
    }

    $pricejson = null;
    if (isset($_POST['bt_cat_pricejson_sanmar'])) {
        check_admin_referer('bt_cat_sanmar');
        $pricejson = bt_cat_sanmar_preview_pricing(sanitize_text_field(wp_unslash($_POST['sanmar_test_style'] ?? 'PC61')) ?: 'PC61');
    }

    $discover = null;
    if (isset($_POST['bt_cat_save_denylist'])) {
        check_admin_referer('bt_cat_sanmar_import');
        update_option('bt_cat_sanmar_denylist', sanitize_textarea_field(wp_unslash($_POST['denylist'] ?? '')));
        echo '<div class="notice notice-success is-dismissible"><p>Skip-brand list saved.</p></div>';
    }
    if (isset($_POST['bt_cat_discover_sanmar'])) {
        check_admin_referer('bt_cat_sanmar_import');
        $discover = bt_cat_sanmar_discover();
        if (!empty($discover['ok'])) {
            update_option('bt_cat_sanmar_queue', wp_json_encode($discover['ids']), false);
            update_option('bt_cat_sanmar_pos', 0, false);
            update_option('bt_cat_sanmar_stats', wp_json_encode(array('total' => $discover['count'], 'processed' => 0, 'imported' => 0, 'skipped' => 0, 'errors' => 0, 'running' => false)), false);
        }
    }
    if (isset($_POST['bt_cat_import_start'])) {
        check_admin_referer('bt_cat_sanmar_import');
        if (!wp_next_scheduled('bt_cat_sanmar_tick')) wp_schedule_single_event(time() + 5, 'bt_cat_sanmar_tick');
        bt_cat_sanmar_run_batch(15);
        echo '<div class="notice notice-success is-dismissible"><p>Import started — it continues in the background. Refresh to watch progress.</p></div>';
    }
    if (isset($_POST['bt_cat_jump_queue'])) {
        check_admin_referer('bt_cat_sanmar_import');
        $jump = bt_cat_sanmar_prioritize($_POST['jump_prefix'] ?? '');
        if ($jump['moved'] > 0) {
            if (!wp_next_scheduled('bt_cat_sanmar_tick')) wp_schedule_single_event(time() + 5, 'bt_cat_sanmar_tick');
            bt_cat_sanmar_run_batch(25);
            echo '<div class="notice notice-success is-dismissible"><p>Moved <strong>' . (int) $jump['moved']
               . '</strong> style' . ($jump['moved'] === 1 ? '' : 's') . ' starting with <code>' . esc_html($jump['prefix'])
               . '</code> to the front, and ran the first 25. Refresh to watch, or hit <em>Run 25 now</em> to push it along.</p></div>';
        } else {
            echo '<div class="notice notice-warning is-dismissible"><p>No unprocessed styles start with <code>'
               . esc_html($jump['prefix']) . '</code>. Run <em>Discover styles</em> first if the queue is empty.</p></div>';
        }
    }
    if (isset($_POST['bt_cat_import_batch'])) {
        check_admin_referer('bt_cat_sanmar_import');
        bt_cat_sanmar_run_batch(25);
    }
    if (isset($_POST['bt_cat_import_stop'])) {
        check_admin_referer('bt_cat_sanmar_import');
        $ts = wp_next_scheduled('bt_cat_sanmar_tick');
        if ($ts) wp_unschedule_event($ts, 'bt_cat_sanmar_tick');
        $st = bt_cat_sanmar_stats(); $st['running'] = false; update_option('bt_cat_sanmar_stats', wp_json_encode($st), false);
        echo '<div class="notice notice-warning is-dismissible"><p>Import paused.</p></div>';
    }
    if (isset($_POST['bt_cat_sanmar_reprice'])) {
        check_admin_referer('bt_cat_sanmar_import');
        $n = bt_cat_sanmar_reprice_start();
        $b = bt_cat_sanmar_reprice_batch(25);
        echo '<div class="notice notice-success is-dismissible"><p>Re-pricing ' . (int) $n . ' SanMar styles in the background (~25/min). ' . (int) $b['changed'] . ' changed so far.</p></div>';
    }
    if (isset($_POST['bt_cat_save_prefer'])) {
        check_admin_referer('bt_cat_sanmar_import');
        $want = ($_POST['prefer'] ?? '') === 'ss' ? 'ss' : 'sanmar';
        update_option('bt_cat_prefer_supplier', $want);
        $pf = bt_cat_apply_supplier_preference();
        echo '<div class="notice notice-success is-dismissible"><p>Preferred supplier is now <strong>'
           . ($want === 'ss' ? 'S&amp;S' : 'SanMar') . '</strong>. '
           . (int) $pf['hidden'] . ' duplicate(s) hidden, ' . (int) $pf['shown'] . ' brought back.</p></div>';
    }
    if (isset($_POST['bt_cat_cleanup_sanmar'])) {
        check_admin_referer('bt_cat_sanmar_import');
        $c = bt_cat_sanmar_cleanup();
        $pf = isset($c['pref']) ? $c['pref'] : array();
        echo '<div class="notice notice-success is-dismissible"><p>Re-checked imported SanMar items — removed ' . (int) $c['removed'] . ' on the skip list. '
           . 'Preferred supplier is <strong>' . esc_html(isset($pf['prefer']) && $pf['prefer'] === 'ss' ? 'S&S' : 'SanMar') . '</strong>: '
           . (int) (isset($pf['hidden']) ? $pf['hidden'] : 0) . ' duplicate(s) hidden, '
           . (int) (isset($pf['shown']) ? $pf['shown'] : 0) . ' brought back.</p></div>';
    }

    $creds = bt_cat_sanmar_creds();
    $soap  = class_exists('SoapClient');
    ?>
    <div class="wrap">
        <h1>SanMar</h1>
        <p class="description" style="max-width:760px">Pulls SanMar styles that S&amp;S doesn't carry (their exclusive lines &mdash; Port Authority, Port &amp; Company, District, Sport-Tek, CornerStone, OGIO, etc.) into the same catalog, via SanMar's PromoStandards web service. No API key &mdash; it authenticates with your SanMar.com login.</p>

        <div class="notice notice-info inline" style="max-width:760px;margin:14px 0"><p style="margin:.6em 0"><strong>Your account is already onboarded for SanMar automation, so web-services access is set.</strong> Read-only product/pricing/media (what this catalog uses) doesn't need the "automated purchasing" activation. The one thing still worth checking:</p>
            <ul style="margin:0 0 .6em 18px;list-style:disc">
                <li>SanMar whitelists the <strong>calling server's IP</strong>. Chipply calls from Chipply's servers; this plugin calls from <strong>boomerts.com's server</strong>. If the test below fails to connect, give SanMar integrations (<code>sanmarintegrations@sanmar.com</code>) this server's outbound IP to whitelist, and make sure <strong>port 8080</strong> is open outbound.</li>
            </ul>
            <p style="margin:.4em 0">PHP SOAP extension on this server: <strong style="color:<?php echo $soap ? '#1a7f37' : '#b32d2e'; ?>"><?php echo $soap ? 'enabled ✓' : 'NOT enabled — required'; ?></strong></p>
        </div>

        <form method="post">
            <?php wp_nonce_field('bt_cat_sanmar'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="sanmar_id">SanMar username</label></th>
                    <td><input name="sanmar_id" id="sanmar_id" type="text" class="regular-text" value="<?php echo esc_attr($creds['id']); ?>" autocomplete="off" placeholder="e.g. boomerts"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="sanmar_pw">SanMar password</label></th>
                    <td>
                        <input name="sanmar_pw" id="sanmar_pw" type="password" class="regular-text" value="" placeholder="<?php echo $creds['pw'] !== '' ? '•••••••• (saved — leave blank to keep)' : ''; ?>" autocomplete="new-password">
                        <p class="description">Stored on the server only, never in the repo. Leave blank to keep the saved password.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="sanmar_cust">Customer number</label></th>
                    <td>
                        <input name="sanmar_cust" id="sanmar_cust" type="text" class="regular-text" value="<?php echo esc_attr($creds['cust']); ?>" autocomplete="off" placeholder="e.g. 108175">
                        <p class="description">Used for your account-specific pricing.</p>
                    </td>
                </tr>
            </table>
            <p><button type="submit" name="bt_cat_save_sanmar" value="1" class="button button-primary">Save credentials</button></p>

            <hr style="margin:24px 0;max-width:760px">
            <h2>Test connection</h2>
            <p class="description">Pulls one known SanMar style to confirm auth + whitelisting + onboarding all work.</p>
            <p>
                <label>Style to test: <input name="sanmar_test_style" type="text" value="PC61" class="small-text"></label>
                &nbsp;<button type="submit" name="bt_cat_test_sanmar" value="1" class="button">Test connection</button>
                &nbsp;<button type="submit" name="bt_cat_preview_sanmar" value="1" class="button">Preview structure</button>
                &nbsp;<button type="submit" name="bt_cat_full_sanmar" value="1" class="button button-secondary">Preview full import</button>
                &nbsp;<button type="submit" name="bt_cat_pricejson_sanmar" value="1" class="button">Check pricing</button>
            </p>
        </form>

        <?php if ($pricejson !== null): ?>
            <div class="notice notice-<?php echo !empty($pricejson['ok']) ? 'info' : 'error'; ?>" style="max-width:900px">
                <p><strong><?php echo esc_html($pricejson['message']); ?></strong></p>
                <?php if (!empty($pricejson['json'])): ?>
                    <textarea readonly rows="20" class="large-text code" style="font-size:11px"><?php echo esc_textarea($pricejson['json']); ?></textarea>
                    <p class="description">Compare the cost above with SanMar.com's piece price for the same style. If they differ, paste this box to Claude.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($full !== null): ?>
            <div class="notice notice-<?php echo !empty($full['ok']) ? 'success' : 'error'; ?>" style="max-width:900px">
                <?php if (empty($full['ok'])): ?>
                    <p><strong>Product fetch failed at stage "<?php echo esc_html($full['stage'] ?? ''); ?>":</strong> <?php echo esc_html($full['error'] ?? ''); ?></p>
                    <?php if (!empty($full['request'])): ?><details><summary style="cursor:pointer">Request sent</summary><textarea readonly rows="6" class="large-text code" style="font-size:11px"><?php echo esc_textarea($full['request']); ?></textarea></details><?php endif; ?>
                <?php else: ?>
                    <p style="margin:.6em 0"><strong>Assembled "<?php echo esc_html($full['name']); ?>"</strong></p>
                    <table class="widefat striped" style="max-width:640px">
                        <tr><td style="width:130px"><strong>Brand</strong></td><td><?php echo esc_html($full['brand']); ?></td></tr>
                        <tr><td><strong>Category</strong></td><td><?php echo esc_html($full['category']); ?></td></tr>
                        <tr><td><strong>Sizes</strong></td><td><?php echo esc_html(implode(', ', $full['sizes'])); ?></td></tr>
                        <tr><td><strong>Colors</strong></td><td><?php echo (int) count($full['colors']); ?> (<?php echo esc_html(implode(', ', array_slice(array_map(function($c){return $c['name'];}, $full['colors']), 0, 8))); ?>…)</td></tr>
                        <tr><td><strong>Your cost</strong></td><td><?php echo $full['price_ok'] ? '$' . number_format((float) $full['cost'], 2) : '<span style="color:#b32d2e">PRICING: ' . esc_html($full['price_err']) . '</span>'; ?></td></tr>
                        <tr><td><strong>Images</strong></td><td><?php
                            if (!$full['media_ok']) { echo '<span style="color:#b32d2e">MEDIA: ' . esc_html($full['media_err']) . '</span>'; }
                            else { $withImg = array_filter($full['colors'], function($c){ return $c['img'] !== ''; }); echo (int) count($withImg) . ' of ' . (int) count($full['colors']) . ' colors have an image'; $first = reset($withImg); if ($first) echo '<br><span style="font-size:11px;color:#666;word-break:break-all">' . esc_html($first['img']) . '</span>'; }
                        ?></td></tr>
                    </table>
                    <p class="description">Product data is parsing. If pricing or images show an error above, paste it to me and I'll fix that service — then I build the bulk importer.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($preview !== null): ?>
            <div class="notice notice-<?php echo $preview['ok'] ? 'info' : 'error'; ?>" style="max-width:900px">
                <p><strong><?php echo esc_html($preview['message']); ?></strong></p>
                <?php if (!empty($preview['json'])): ?>
                    <textarea readonly rows="22" class="large-text code" style="font-size:11px"><?php echo esc_textarea($preview['json']); ?></textarea>
                    <p class="description">Copy this and send it to me — it shows the exact field names so I can build the import parser correctly.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($test !== null): ?>
            <div class="notice notice-<?php echo $test['ok'] ? 'success' : 'error'; ?>" style="max-width:760px">
                <p><strong><?php echo $test['ok'] ? 'Success' : 'Could not connect'; ?>:</strong> <?php echo esc_html($test['message']); ?></p>
                <?php if (!empty($test['detail'])): ?>
                    <details style="margin:0 0 10px"><summary style="cursor:pointer">Raw response (for debugging)</summary>
                        <textarea readonly rows="8" class="large-text code" style="font-size:11px"><?php echo esc_textarea($test['detail']); ?></textarea>
                    </details>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <hr style="margin:28px 0;max-width:900px">
        <h2>Import SanMar catalog</h2>
        <?php
            $st    = bt_cat_sanmar_stats();
            $queued = (int) (isset($st['total']) ? $st['total'] : 0);
            $proc   = (int) (isset($st['processed']) ? $st['processed'] : 0);
            $running = !empty($st['running']) || (bool) wp_next_scheduled('bt_cat_sanmar_tick');
            bt_cat_sanmar_retire_legacy_denylist();
            $deny_raw = (string) get_option('bt_cat_sanmar_denylist', '');
        ?>
        <form method="post" style="max-width:900px">
            <?php wp_nonce_field('bt_cat_sanmar_import'); ?>
            <?php $pref = bt_cat_prefer_supplier(); $papp = get_option('bt_cat_prefer_applied', array()); ?>
            <h2 style="margin-top:4px">Preferred supplier</h2>
            <p class="description" style="max-width:720px">When both suppliers carry the same brand at the same style number, this decides which one the catalog offers. The other copy is <em>hidden</em>, not deleted — it keeps syncing and re-pricing, so switching back is instant and your price overrides survive.</p>
            <p>
                <label style="margin-right:18px"><input type="radio" name="prefer" value="sanmar" <?php checked($pref, 'sanmar'); ?>> <strong>SanMar</strong> wins</label>
                <label><input type="radio" name="prefer" value="ss" <?php checked($pref, 'ss'); ?>> <strong>S&amp;S</strong> wins</label>
                <button type="submit" name="bt_cat_save_prefer" value="1" class="button" style="margin-left:12px">Save &amp; apply</button>
            </p>
            <?php if (!empty($papp['at'])): ?>
                <p class="description">Last applied <?php echo esc_html($papp['at']); ?> — <?php echo (int) $papp['hidden']; ?> hidden, <?php echo (int) $papp['shown']; ?> brought back.</p>
            <?php endif; ?>
            <?php if ($pref === 'sanmar'): ?>
                <p class="description" style="max-width:720px;color:#8a6d00"><strong>This only bites once SanMar has the styles.</strong> Earlier imports refused anything S&amp;S already carried, so those SanMar styles are not in the catalog yet and there is nothing to prefer. Run the import in Step 2 below — it will now bring them in, and the preference is applied the moment the run finishes.</p>
            <?php endif; ?>
            <p class="description" style="max-width:720px">Brands on the skip list below are not affected either way: SanMar re-codes them (Gildan G500 against 5000), so there is no style number to match on and they stay with S&amp;S.</p>

            <h2 style="margin-top:22px">Skip list</h2>
            <p class="description"><strong>Step 1 (optional).</strong> Use this box to refuse a brand from SanMar <em>outright</em> — including styles S&amp;S does not carry. One per line. Leave it empty unless you mean it.</p>
            <textarea name="denylist" rows="6" class="large-text code"><?php echo esc_textarea($deny_raw); ?></textarea>
            <p><button type="submit" name="bt_cat_save_denylist" value="1" class="button">Save skip list</button></p>

            <p class="description" style="margin-top:18px"><strong>Step 2.</strong> Find every SanMar style, then run the import (it works through them in the background, ~25/min, pulling product + images + your cost and skipping the brands above).</p>
            <p>
                <button type="submit" name="bt_cat_discover_sanmar" value="1" class="button">1) Discover styles</button>
                &nbsp;<button type="submit" name="bt_cat_import_start" value="1" class="button button-primary" <?php echo $queued ? '' : 'disabled'; ?>>2) Start import</button>
                &nbsp;<button type="submit" name="bt_cat_import_batch" value="1" class="button" <?php echo $queued ? '' : 'disabled'; ?>>Run 25 now</button>
                <?php if ($running): ?>&nbsp;<button type="submit" name="bt_cat_import_stop" value="1" class="button">Pause</button><?php endif; ?>
            </p>
            <p class="description" style="margin-top:18px"><strong>Need one brand now?</strong> A full run is about two hours. Type the style prefix and it jumps the queue &mdash; New Era is <code>NE</code>, Richardson <code>R</code>, Sport-Tek <code>ST</code>.</p>
            <p>
                <input type="text" name="jump_prefix" value="NE" style="width:90px;text-transform:uppercase">
                <button type="submit" name="bt_cat_jump_queue" value="1" class="button">Move to front &amp; run 25</button>
            </p>

            <p style="margin-top:18px"><button type="submit" name="bt_cat_sanmar_reprice" value="1" class="button">Re-price SanMar items</button> <span class="description"><?php
                $rp = bt_cat_sanmar_reprice_pending();
                echo $rp ? 'Running: ' . (int) $rp . ' left, ' . (int) get_option('bt_cat_sanmar_reprice_changed', 0) . ' changed so far.'
                         : 'Re-pulls your cost for every imported SanMar style (runs nightly on its own). Last: ' . esc_html(get_option('bt_cat_sanmar_reprice_last', 'never')) . '.';
            ?></span></p>
            <p style="margin-top:18px"><button type="submit" name="bt_cat_cleanup_sanmar" value="1" class="button">Re-check imported items</button> <span class="description">Removes already-imported SanMar items that S&amp;S carries or that are on the skip list (run after editing the skip list).</span></p>

            <?php if ($discover !== null): ?>
                <?php if (!empty($discover['ok'])): ?>
                    <div class="notice notice-success inline"><p>Found <strong><?php echo (int) $discover['count']; ?></strong> SanMar styles. Click <em>Start import</em>.</p></div>
                <?php else: ?>
                    <div class="notice notice-error inline"><p>Discovery failed: <?php echo esc_html($discover['error'] ?? ''); ?></p>
                        <?php if (!empty($discover['request'])): ?><details><summary style="cursor:pointer">Request sent</summary><textarea readonly rows="6" class="large-text code" style="font-size:11px"><?php echo esc_textarea($discover['request']); ?></textarea></details><?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($queued): ?>
                <table class="widefat striped" style="max-width:520px;margin-top:10px">
                    <tr><td style="width:160px"><strong>Status</strong></td><td><?php echo $running ? '<span style="color:#1a7f37">running…</span>' : ($proc >= $queued ? '<span style="color:#1a7f37">complete</span>' : 'paused'); ?></td></tr>
                    <tr><td><strong>Progress</strong></td><td><?php echo (int) $proc; ?> of <?php echo (int) $queued; ?> styles checked</td></tr>
                    <tr><td><strong>Imported</strong></td><td><?php echo (int) (isset($st['imported']) ? $st['imported'] : 0); ?></td></tr>
                    <tr><td><strong>Skipped — already in S&amp;S</strong></td><td><?php echo (int) (isset($st['skipped_dup']) ? $st['skipped_dup'] : 0); ?> <span style="font-size:11px;color:#888">(only when S&amp;S is the preferred supplier)</span></td></tr>
                    <?php if (isset($st['pref_hidden'])): ?><tr><td><strong>Duplicates hidden</strong></td><td><?php echo (int) $st['pref_hidden']; ?> <span style="font-size:11px;color:#888">(the <?php echo esc_html($st['pref'] === 'ss' ? 'SanMar' : 'S&amp;S'); ?> copy, kept but not offered)</span></td></tr><?php endif; ?>
                    <tr><td><strong>Skipped — brand on skip list</strong></td><td><?php echo (int) (isset($st['skipped_brand']) ? $st['skipped_brand'] : 0); ?></td></tr>
                    <tr><td><strong>Errors</strong></td><td><?php echo (int) (isset($st['errors']) ? $st['errors'] : 0); ?><?php echo !empty($st['last_error']) ? ' <span style="font-size:11px;color:#888">(last: ' . esc_html($st['last_error']) . ')</span>' : ''; ?></td></tr>
                </table>
                <?php
                    $bin  = (isset($st['brands_in']) && is_array($st['brands_in'])) ? $st['brands_in'] : array();
                    $bout = (isset($st['brands_out']) && is_array($st['brands_out'])) ? $st['brands_out'] : array();
                    arsort($bin); arsort($bout);
                    $fmt = function ($a) { $o = array(); foreach ($a as $b => $c) $o[] = esc_html($b) . ' (' . (int) $c . ')'; return implode(', ', $o); };
                ?>
                <?php if ($bin): ?><p style="max-width:640px;margin:10px 0 2px"><strong>Brands coming in:</strong> <span style="color:#1a7f37"><?php echo $fmt($bin); ?></span></p><?php endif; ?>
                <?php if ($bout): ?><p style="max-width:640px;margin:2px 0"><strong>Brands skipped (on your skip list):</strong> <span style="color:#888"><?php echo $fmt($bout); ?></span></p><?php endif; ?>
                <?php if ($bin): ?><p class="description" style="max-width:640px">See a brand in the green list you don't want? Add it to the skip list above and re-run — already-imported ones can be removed with Clear, or just leave them.</p><?php endif; ?>
                <?php if ($running): ?><p class="description">Refresh this page to update progress.</p><?php endif; ?>
            <?php endif; ?>
        </form>

        <?php
            global $wpdb;
            $t = bt_cat_table();
            $sm_total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE supplier=%s", 'sanmar'));
            $sm_rows  = $wpdb->get_results($wpdb->prepare("SELECT supplier_style_id, brand, name, category, cost, retail, colors, sizes FROM $t WHERE supplier=%s ORDER BY updated_at DESC LIMIT 30", 'sanmar'), ARRAY_A);
        ?>
        <hr style="margin:28px 0;max-width:900px">
        <h2>SanMar items in your catalog (<?php echo (int) $sm_total; ?>)</h2>
        <?php if (!$sm_rows): ?>
            <p class="description">None yet — run an import above.</p>
        <?php else: ?>
            <p class="description">Most recent 30. This is what shoppers see on the storefront. Spot-check a few costs and images.</p>
            <table class="widefat striped" style="max-width:900px">
                <thead><tr><th>Style</th><th>Brand</th><th>Name</th><th>Category</th><th>Colors</th><th>Sizes</th><th>Your cost</th><th>Retail</th><th>Image</th></tr></thead>
                <tbody>
                <?php foreach ($sm_rows as $row):
                    $cols = json_decode((string) $row['colors'], true); if (!is_array($cols)) $cols = array();
                    $img = '';
                    foreach ($cols as $c) { if (!empty($c['img'])) { $img = $c['img']; break; } }
                    $nsz = $row['sizes'] !== '' ? count(explode(',', $row['sizes'])) : 0;
                ?>
                    <tr>
                        <td><code><?php echo esc_html($row['supplier_style_id']); ?></code></td>
                        <td><?php echo esc_html($row['brand']); ?></td>
                        <td style="max-width:220px"><?php echo esc_html($row['name']); ?></td>
                        <td><?php echo esc_html($row['category']); ?></td>
                        <td><?php echo (int) count($cols); ?></td>
                        <td><?php echo (int) $nsz; ?></td>
                        <td>$<?php echo esc_html(number_format((float) $row['cost'], 2)); ?></td>
                        <td>$<?php echo esc_html(number_format((float) $row['retail'], 2)); ?></td>
                        <td><?php echo $img ? '<img src="' . esc_url($img) . '" style="height:40px;border:1px solid #ddd;border-radius:4px">' : '—'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
}

/* ===================== BULK IMPORTER ===================== */

/** Discover all sellable SanMar style IDs (getProductSellable). */
function bt_cat_sanmar_discover() {
    $cr = bt_cat_sanmar_creds();
    $r = bt_cat_sanmar_call(BT_SANMAR_WSDL_PRODUCT, 'getProductSellable', array(
        'wsVersion' => '1.0.0', 'id' => $cr['id'], 'password' => $cr['pw'],
        'isSellable' => true,
    ));
    if (!$r['ok']) return $r;
    $ids = array();
    if (isset($r['data']['ProductSellableArray']['ProductSellable'])) {
        foreach (bt_cat_sanmar_list($r['data']['ProductSellableArray']['ProductSellable']) as $ps) {
            $pid = bt_cat_sanmar_find_key($ps, array('productId'));
            if ($pid) $ids[$pid] = true;
        }
    }
    // Fallback: if the expected path missed, walk the whole response for productId values.
    if (!$ids) {
        array_walk_recursive($r['data'], function ($v, $k) use (&$ids) {
            if ($k === 'productId' && is_scalar($v) && $v !== '') $ids[(string) $v] = true;
        });
    }
    return array('ok' => true, 'ids' => array_keys($ids), 'count' => count($ids), 'request' => $r['request']);
}

/**
 * Brands to skip entirely, if any. Empty by default, and that is deliberate.
 *
 * This used to ship a list of "brands S&S carries" — Gildan, Hanes, New Era
 * and so on — and skip every SanMar style in them. That over-excluded badly.
 * The brief was to skip SanMar styles S&S ALREADY HAS, which
 * bt_cat_sanmar_ss_has() does exactly, style number by style number. Skipping
 * a whole brand also threw away the styles in it that S&S does not carry —
 * every New Era cap, for one.
 *
 * So it is now an opt-in override for a brand you never want from SanMar at
 * all. Deduplication is the per-style check's job, not this list's.
 */
function bt_cat_sanmar_denylist() {
    bt_cat_sanmar_retire_legacy_denylist();
    $raw = (string) get_option('bt_cat_sanmar_denylist', '');
    $out = array();
    foreach (preg_split('/[\r\n,]+/', $raw) as $b) { $b = trim($b); if ($b !== '') $out[] = bt_cat_brand_norm($b); }
    return $out;
}
/**
 * Clear a stored copy of the old shipped default — it was never a deliberate
 * choice. A list containing anything outside that default has been edited by
 * hand, so it is left alone.
 */
function bt_cat_sanmar_retire_legacy_denylist() {
    if (get_option('bt_cat_denylist_retired_v1')) return;

    $legacy = array('gildan','hanes','jerzees','fruitoftheloom','bellacanvas','nextlevel',
                    'comfortcolors','champion','americanapparel','anvil','newera','gildanhammer');

    $raw = (string) get_option('bt_cat_sanmar_denylist', '');
    if (trim($raw) !== '') {
        $saved = array();
        foreach (preg_split('/[\r\n,]+/', $raw) as $b) {
            $b = trim($b);
            if ($b !== '') $saved[] = bt_cat_brand_norm($b);
        }
        if ($saved && !array_diff($saved, $legacy)) update_option('bt_cat_sanmar_denylist', '');
    }

    update_option('bt_cat_denylist_retired_v1', '1');
}

function bt_cat_sanmar_is_shared($brand) {
    return in_array(bt_cat_brand_norm($brand), bt_cat_sanmar_denylist(), true);
}

/** Normalize a style number for cross-supplier comparison. */
function bt_cat_sanmar_numnorm($s) {
    return function_exists('bt_cat_style_norm')
        ? bt_cat_style_norm($s)
        : strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $s));
}

/** Build an index of S&S styles already in the catalog: numnorm => set of brand_norms. */
function bt_cat_sanmar_ss_index() {
    static $idx = null;
    if ($idx !== null) return $idx;
    global $wpdb;
    $t = bt_cat_table();
    $rows = $wpdb->get_results("SELECT brand, style_no FROM $t WHERE supplier='ss'", ARRAY_A);
    $idx = array();
    foreach ((array) $rows as $r) {
        $num = bt_cat_sanmar_numnorm($r['style_no']);
        if ($num === '') continue;
        $bn = bt_cat_brand_norm($r['brand']);
        if (!isset($idx[$num])) $idx[$num] = array();
        $idx[$num][$bn] = true;
    }
    return $idx;
}

/** Does S&S already carry this brand + style number? (brand match is fuzzy: equal or either-contains). */
function bt_cat_sanmar_ss_has($brand, $style) {
    $idx = bt_cat_sanmar_ss_index();
    $num = bt_cat_sanmar_numnorm($style);
    if ($num === '' || !isset($idx[$num])) return false;
    $bn = bt_cat_brand_norm($brand);
    if ($bn === '') return isset($idx[$num]); // no brand to compare — number alone
    foreach (array_keys($idx[$num]) as $ssb) {
        if ($ssb === $bn) return true;
        if ($ssb !== '' && (strpos($ssb, $bn) !== false || strpos($bn, $ssb) !== false)) return true;
    }
    return false;
}

/**
 * What to write when a pricing or media call fails on import.
 *
 * $old is the stored row (cost, colors) or null for a new style. A failed call
 * keeps the stored value instead of writing $0 or blank photos over it. A style
 * with no price at all is written as detail_done=3, which no storefront query
 * matches; the re-price sets it to 1 once SanMar returns a price.
 */
function bt_cat_sanmar_keep_stored($old, $cost, $colors, $media_ok) {
    $cost = (float) $cost;
    if ($cost <= 0 && $old && (float) $old['cost'] > 0) $cost = (float) $old['cost'];

    if (!$media_ok && $old) {
        $was = array();
        foreach ((array) json_decode((string) $old['colors'], true) as $c) {
            if (isset($c['name'])) $was[$c['name']] = $c;
        }
        foreach ($colors as $i => $c) {
            foreach (array('img', 'swatch') as $k) {
                if ($c[$k] === '' && !empty($was[$c['name']][$k])) $colors[$i][$k] = $was[$c['name']][$k];
            }
        }
    }
    return array('cost' => $cost, 'colors' => $colors, 'detail_done' => $cost > 0 ? 1 : 3);
}

/**
 * Import one style: product first, then media + pricing, then upsert.
 *
 * A style S&S also carries is only skipped when S&S is the preferred
 * supplier. With SanMar preferred it is imported, and
 * bt_cat_apply_supplier_preference() hides the S&S copy once the run ends -
 * the SanMar row has to exist before anything can be hidden in its favour.
 * The brand denylist is checked whichever way round the preference is: those
 * brands are re-coded by SanMar and cannot be matched on style number at all,
 * so importing them would duplicate rather than replace.
 */
function bt_cat_sanmar_import_one($style) {
    $prod = bt_cat_sanmar_product($style);
    if (empty($prod['ok'])) return array('status' => 'error', 'msg' => isset($prod['error']) ? $prod['error'] : 'product failed');
    if (bt_cat_sanmar_is_shared($prod['brand'])) return array('status' => 'skipped', 'reason' => 'brand', 'brand' => $prod['brand']);
    if (bt_cat_prefer_supplier() !== 'sanmar' && bt_cat_sanmar_ss_has($prod['brand'], $style)) {
        return array('status' => 'skipped', 'reason' => 'dup', 'brand' => $prod['brand']);
    }

    // Keeper — now pull images + pricing.
    $media = bt_cat_sanmar_media($style);
    $price = bt_cat_sanmar_pricing($style);
    $images   = (!empty($media['ok'])) ? $media['images'] : array();
    $swatches = (!empty($media['ok']) && isset($media['swatches'])) ? $media['swatches'] : array();

    $colors = array();
    foreach ($prod['colors'] as $cn) {
        $colors[] = array(
            'name'   => $cn,
            // SanMar's feed carries no hex, so derive one from the name — the
            // chip used to fall through to catalog.js's grey default. A real
            // swatch image, when SanMar sends one, still wins over the hex.
            'hex'    => function_exists('bt_cat_color_hex') ? bt_cat_color_hex($cn) : '',
            'img'    => isset($images[$cn]) ? $images[$cn] : '',
            'swatch' => isset($swatches[$cn]) ? $swatches[$cn] : '',
        );
    }
    global $wpdb;
    $old = $wpdb->get_row($wpdb->prepare("SELECT cost, colors FROM " . bt_cat_table() . " WHERE supplier='sanmar' AND supplier_style_id=%s", $style), ARRAY_A);
    $keep = bt_cat_sanmar_keep_stored($old, (!empty($price['ok'])) ? $price['cost'] : 0, $colors, !empty($media['ok']));
    $cost = $keep['cost'];
    $colors = $keep['colors'];
    bt_cat_upsert(array(
        'supplier' => 'sanmar', 'supplier_style_id' => $style, 'style_no' => $style,
        'brand' => $prod['brand'], 'name' => $prod['name'], 'category' => $prod['category'], 'description' => $prod['desc'],
        'specs' => wp_json_encode(array()), 'colors' => wp_json_encode($colors), 'sizes' => implode(',', $prod['sizes']),
        'cost' => $cost, 'sale_cost' => 0, 'retail' => function_exists('bt_cat_autoprice') ? bt_cat_autoprice($cost) : round($cost * 2, 2),
        'detail_done' => $keep['detail_done'], 'active' => 1,
    ));
    return array('status' => 'imported', 'brand' => $prod['brand'], 'colors' => count($colors), 'cost' => $cost);
}

/**
 * Re-apply the rules to already-imported SanMar rows.
 *
 * A brand on the denylist is still DELETED: it was never meant to be here,
 * SanMar re-codes it so it can never be matched against the S&S copy, and
 * leaving it would duplicate the brand on the storefront.
 *
 * An overlap with S&S is no longer deleted. Which of the two is offered is
 * the supplier preference, and that is applied here by flagging rather than
 * by throwing a row away - so the decision can be reversed without a
 * two-hour re-import.
 */
function bt_cat_sanmar_cleanup() {
    global $wpdb;
    $t = bt_cat_table();
    $rows = $wpdb->get_results("SELECT id, supplier_style_id, brand FROM $t WHERE supplier='sanmar'", ARRAY_A);
    $removed = 0;
    foreach ((array) $rows as $r) {
        if (bt_cat_sanmar_is_shared($r['brand'])) {
            $wpdb->delete($t, array('id' => $r['id']));
            $removed++;
        }
    }
    $pref = function_exists('bt_cat_apply_supplier_preference') ? bt_cat_apply_supplier_preference() : array();
    return array('removed' => $removed, 'pref' => $pref);
}

function bt_cat_sanmar_stats() {
    $s = json_decode((string) get_option('bt_cat_sanmar_stats', '{}'), true);
    return is_array($s) ? $s : array();
}

/**
 * Move every not-yet-processed style whose number starts with $prefix to the
 * front of the remaining queue.
 *
 * A full SanMar run is ~3,100 styles at 25/min, so roughly two hours before a
 * brand sitting late in the alphabet appears. Nothing about the queue order
 * matters, so wanted styles can simply jump it — New Era is NE*, Richardson
 * is R*, and so on. Styles already processed are left where they are, and
 * anything that jumps but turns out to be another brand imports normally, so
 * a loose prefix costs nothing but its place in line.
 */
function bt_cat_sanmar_prioritize($prefix) {
    $prefix = strtoupper(trim(preg_replace('/[^A-Za-z0-9]/', '', (string) $prefix)));
    if ($prefix === '') return array('moved' => 0, 'prefix' => '');

    $queue = json_decode((string) get_option('bt_cat_sanmar_queue', '[]'), true);
    if (!is_array($queue) || !$queue) return array('moved' => 0, 'prefix' => $prefix);

    $pos  = (int) get_option('bt_cat_sanmar_pos', 0);
    if ($pos < 0) $pos = 0;
    if ($pos >= count($queue)) return array('moved' => 0, 'prefix' => $prefix);

    $done = array_slice($queue, 0, $pos);
    $rest = array_slice($queue, $pos);

    $hit = array();
    $miss = array();
    foreach ($rest as $style) {
        if (strpos(strtoupper((string) $style), $prefix) === 0) $hit[] = $style;
        else $miss[] = $style;
    }

    if ($hit) update_option('bt_cat_sanmar_queue', wp_json_encode(array_merge($done, $hit, $miss)), false);
    return array('moved' => count($hit), 'prefix' => $prefix);
}

/** Process the next $n styles from the discovered queue. */
function bt_cat_sanmar_run_batch($n = 20) {
    $queue = json_decode((string) get_option('bt_cat_sanmar_queue', '[]'), true);
    if (!is_array($queue)) $queue = array();
    $pos   = (int) get_option('bt_cat_sanmar_pos', 0);
    $stats = bt_cat_sanmar_stats();
    $total = count($queue);
    $done  = 0;
    while ($done < $n && $pos < $total) {
        $style = $queue[$pos];
        $pos++; $done++;
        $r = bt_cat_sanmar_import_one($style);
        $stats['processed'] = (isset($stats['processed']) ? $stats['processed'] : 0) + 1;
        if ($r['status'] === 'imported') {
            $stats['imported'] = (isset($stats['imported']) ? $stats['imported'] : 0) + 1;
            if (!empty($r['brand'])) { if (!isset($stats['brands_in'])) $stats['brands_in'] = array(); $stats['brands_in'][$r['brand']] = (isset($stats['brands_in'][$r['brand']]) ? $stats['brands_in'][$r['brand']] : 0) + 1; }
        } elseif ($r['status'] === 'skipped') {
            $stats['skipped'] = (isset($stats['skipped']) ? $stats['skipped'] : 0) + 1;
            $reason = isset($r['reason']) ? $r['reason'] : 'brand';
            if ($reason === 'dup') {
                $stats['skipped_dup'] = (isset($stats['skipped_dup']) ? $stats['skipped_dup'] : 0) + 1;
            } else {
                $stats['skipped_brand'] = (isset($stats['skipped_brand']) ? $stats['skipped_brand'] : 0) + 1;
                if (!empty($r['brand'])) { if (!isset($stats['brands_out'])) $stats['brands_out'] = array(); $stats['brands_out'][$r['brand']] = (isset($stats['brands_out'][$r['brand']]) ? $stats['brands_out'][$r['brand']] : 0) + 1; }
            }
        } else { $stats['errors'] = (isset($stats['errors']) ? $stats['errors'] : 0) + 1; $stats['last_error'] = $style . ': ' . (isset($r['msg']) ? $r['msg'] : ''); }
        usleep(120000); // gentle throttle (~8/sec max of 3-call assemblies)
    }
    update_option('bt_cat_sanmar_pos', $pos, false);
    $stats['total']   = $total;
    $stats['running'] = ($pos < $total);
    // The queue has just drained: every SanMar row that is ever going to exist
    // now does, so this is the moment to settle which copy of an overlapping
    // style the storefront offers. Doing it per import would be wrong as well
    // as slow - the S&S copy cannot be hidden before its SanMar opposite
    // number has been written.
    if (!$stats['running'] && $total > 0 && function_exists('bt_cat_apply_supplier_preference')) {
        $pf = bt_cat_apply_supplier_preference();
        $stats['pref_hidden'] = (int) $pf['hidden'];
        $stats['pref_shown']  = (int) $pf['shown'];
        $stats['pref']        = $pf['prefer'];
    }
    update_option('bt_cat_sanmar_stats', wp_json_encode($stats), false);
    return $stats;
}

/** Background cron tick — keeps the import going until the queue is drained. */
add_action('bt_cat_sanmar_tick', function () {
    $stats = bt_cat_sanmar_run_batch(25);
    if (!empty($stats['running']) && !wp_next_scheduled('bt_cat_sanmar_tick')) {
        wp_schedule_single_event(time() + 60, 'bt_cat_sanmar_tick');
    }
});
