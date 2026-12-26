<?php
/**
 * A failed SanMar call on import must not overwrite a price or photos.
 *
 *     php tests/sanmar-keep.test.php
 *
 * No WordPress, no database.
 */
$src = file_get_contents(dirname(__DIR__) . '/bt-catalog/includes/sanmar.php');
if (!preg_match('/\nfunction bt_cat_sanmar_keep_stored\(.*?\n\}\n/s', $src, $m)) {
    fwrite(STDERR, "could not lift bt_cat_sanmar_keep_stored\n"); exit(1);
}
eval($m[0]);

$fails = 0;
function ok($label, $cond) {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) $fails++;
}

$old = array('cost' => '4.20', 'colors' => json_encode(array(array('name' => 'Navy', 'img' => 'n.jpg', 'swatch' => 's.jpg'))));
$new = array(array('name' => 'Navy', 'img' => '', 'swatch' => ''), array('name' => 'Red', 'img' => '', 'swatch' => ''));

$r = bt_cat_sanmar_keep_stored($old, 0, $new, false);
ok('failed pricing keeps the stored cost', $r['cost'] === 4.2 && $r['detail_done'] === 1);
ok('failed media keeps the stored photos', $r['colors'][0]['img'] === 'n.jpg' && $r['colors'][0]['swatch'] === 's.jpg');
ok('a color with no stored photo stays blank', $r['colors'][1]['img'] === '');

$r = bt_cat_sanmar_keep_stored($old, 3.5, $new, true);
ok('a new price wins', $r['cost'] === 3.5);
ok('a successful media call is taken as is', $r['colors'][0]['img'] === '');

$r = bt_cat_sanmar_keep_stored(null, 0, $new, false);
ok('a new style with no price is held off the storefront', $r['detail_done'] === 3);
$r = bt_cat_sanmar_keep_stored(null, 3.5, $new, true);
ok('a new style with a price is listed', $r['detail_done'] === 1);

echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
