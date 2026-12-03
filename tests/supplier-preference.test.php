<?php
/**
 * When both suppliers carry a style, one copy is offered and the other hides.
 *
 *     php tests/supplier-preference.test.php
 *
 * No WordPress, no database. The matching rules are lifted out of db.php and
 * run against rows shaped like the real ones; the grouping pass is replayed
 * here against an in-memory table.
 *
 * The change this exists for: S&S won by default from the start - the SanMar
 * import simply refused any style S&S already carried. Dillon asked for
 * SanMar to be preferred. The risk in flipping it is not the flip, it is
 * showing BOTH copies (a duplicate style on the storefront) or NEITHER
 * (a style that silently disappears), so both are asserted below.
 */

$src = file_get_contents(dirname(__DIR__) . '/bt-catalog/includes/db.php');
if ($src === false) { fwrite(STDERR, "cannot read db.php\n"); exit(1); }

foreach (array('bt_cat_brand_norm', 'bt_cat_style_norm', 'bt_cat_brands_match') as $fn) {
    if (!preg_match('/\nfunction ' . $fn . '\(.*?\n\}\n/s', $src, $m)) {
        fwrite(STDERR, "could not lift $fn out of db.php\n"); exit(1);
    }
    eval($m[0]);
}

$fails = 0;
function ok($label, $cond, $extra = null) {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($extra !== null ? "   $extra" : '') . "\n";
    if (!$cond) $fails++;
}

/* ---- the brand test ----------------------------------------------------- */
ok('identical brands match',            bt_cat_brands_match('Port Authority', 'Port Authority'));
ok('punctuation and case are ignored',  bt_cat_brands_match('Bella+Canvas', 'bella canvas'));
ok('a shorter name inside a longer one matches', bt_cat_brands_match('Port & Co', 'Port & Company'));
ok('unrelated brands do not match',     !bt_cat_brands_match('Richardson', 'Port Authority'));
ok('Nike and New Era do not match',     !bt_cat_brands_match('Nike', 'New Era'));
ok('an empty brand matches anything',   bt_cat_brands_match('', 'Port Authority'));

/* ---- the style number test ---------------------------------------------- */
ok('style numbers normalize',           bt_cat_style_norm('PC-61') === bt_cat_style_norm('pc61'));
ok('different numbers stay different',  bt_cat_style_norm('112') !== bt_cat_style_norm('168'));

/* ---- replay the pass over an in-memory table ---------------------------- */
// Mirrors bt_cat_apply_supplier_preference()'s grouping, which cannot be
// lifted because it talks to $wpdb.
function apply_pref(array $rows, $prefer) {
    $loser = $prefer === 'sanmar' ? 'ss' : 'sanmar';
    $byNum = array();
    foreach ($rows as $r) {
        $num = bt_cat_style_norm($r['style_no']);
        if ($num === '') continue;
        $byNum[$num][] = $r;
    }
    $out = array();
    foreach ($rows as $i => $r) {
        $num = bt_cat_style_norm($r['style_no']);
        $hidden = 0;
        if ($num !== '' && $r['supplier'] === $loser) {
            foreach ($byNum[$num] as $other) {
                if ($other['supplier'] !== $prefer) continue;
                if (bt_cat_brands_match($r['brand'], $other['brand'])) { $hidden = 1; break; }
            }
        }
        $out[$i] = $r + array('dup_hidden' => $hidden);
    }
    return $out;
}
$visible = function ($rows) {
    $v = array();
    foreach ($rows as $r) if (!$r['dup_hidden']) $v[] = $r['supplier'] . ' ' . $r['brand'] . ' ' . $r['style_no'];
    return $v;
};

$table = array(
    array('supplier' => 'ss',     'brand' => 'Port Authority', 'style_no' => 'K500'),   // both carry it
    array('supplier' => 'sanmar', 'brand' => 'Port Authority', 'style_no' => 'K500'),
    array('supplier' => 'ss',     'brand' => 'Richardson',     'style_no' => '112'),    // S&S only
    array('supplier' => 'sanmar', 'brand' => 'Richardson',     'style_no' => '168'),    // SanMar only
    array('supplier' => 'ss',     'brand' => 'Gildan',         'style_no' => '5000'),   // denylisted brand,
    array('supplier' => 'ss',     'brand' => 'Nike',           'style_no' => 'NKDC1963'),
    array('supplier' => 'sanmar', 'brand' => 'Port & Co',      'style_no' => 'PC-61'),  // punctuation + brand shorthand
    array('supplier' => 'ss',     'brand' => 'Port & Company', 'style_no' => 'PC61'),
);

$sm = apply_pref($table, 'sanmar');
$v  = $visible($sm);
ok('SanMar preferred: the overlapping K500 shows once',
   count(array_filter($v, function ($x) { return strpos($x, 'K500') !== false; })) === 1, implode(' | ', $v));
ok('SanMar preferred: it is SanMar\'s K500 that shows',  in_array('sanmar Port Authority K500', $v, true));
$pc = array_values(array_filter($sm, function ($r) { return bt_cat_style_norm($r['style_no']) === 'pc61' && !$r['dup_hidden']; }));
ok('SanMar preferred: PC-61 and PC61 are recognized as one style',
   count($pc) === 1, count($pc) . ' visible copies of pc61');
ok('SanMar preferred: the SanMar PC-61 is the one kept', in_array('sanmar Port & Co PC-61', $v, true));
ok('a style only S&S has is still offered',              in_array('ss Richardson 112', $v, true));
ok('a style only SanMar has is still offered',           in_array('sanmar Richardson 168', $v, true));
ok('a denylisted brand is untouched',                    in_array('ss Gildan 5000', $v, true));
ok('an unrelated S&S brand is untouched',                in_array('ss Nike NKDC1963', $v, true));
ok('nothing vanishes: every style number is still offered once',
   count($v) === 6, count($v) . ' visible: ' . implode(' | ', $v));

/* ---- and it reverses cleanly -------------------------------------------- */
$ss = apply_pref($table, 'ss');
$v2 = $visible($ss);
ok('S&S preferred: it is S&S\'s K500 that shows',  in_array('ss Port Authority K500', $v2, true));
ok('S&S preferred: SanMar\'s K500 hides',          !in_array('sanmar Port Authority K500', $v2, true));
ok('S&S preferred: the same number of styles show', count($v2) === count($v), count($v2) . ' vs ' . count($v));
ok('every row is still in the table either way',
   count($sm) === count($table) && count($ss) === count($table), 'nothing is deleted');

/* ---- a row is never hidden when it has no opposite number --------------- */
$solo = apply_pref(array(array('supplier' => 'ss', 'brand' => 'Richardson', 'style_no' => '112')), 'sanmar');
ok('a lone S&S row is not hidden just because SanMar is preferred', $solo[0]['dup_hidden'] === 0);

/* ---- the wiring, which the replay above cannot see ---------------------- */
$rest   = file_get_contents(dirname(__DIR__) . '/bt-catalog/includes/rest.php');
$sanmar = file_get_contents(dirname(__DIR__) . '/bt-catalog/includes/sanmar.php');
ok('the storefront WHERE excludes hidden rows', strpos($rest, "'dup_hidden=0'") !== false);
ok('the column exists in the table definition', strpos($src, 'dup_hidden TINYINT(1)') !== false);
ok('the column is indexed', strpos($src, 'KEY dup_hidden') !== false);
ok('the SanMar import no longer refuses an S&S style outright',
   preg_match("/bt_cat_prefer_supplier\(\)\s*!==\s*'sanmar'\s*&&\s*bt_cat_sanmar_ss_has/", $sanmar) === 1);
ok('cleanup still deletes denylisted brands',
   preg_match('/bt_cat_sanmar_is_shared\(\$r\[.brand.\]\)\)\s*\{\s*\$wpdb->delete/s', $sanmar) === 1);
ok('cleanup no longer deletes an S&S overlap',
   strpos($sanmar, "bt_cat_sanmar_ss_has(\$r['brand'], \$r['supplier_style_id'])") === false);
ok('the preference defaults to SanMar', strpos($src, "get_option('bt_cat_prefer_supplier', 'sanmar')") !== false);

echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
