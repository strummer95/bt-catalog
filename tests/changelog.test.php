<?php
/**
 * manifest.json's changelog is a version-keyed array of {version, notes[]}
 * objects (since 0.32.0), not an HTML string. bt_cat_changelog_html() in
 * updater.php renders it for WordPress's "View version details" screen.
 *
 *     php tests/changelog.test.php
 *
 * No WordPress, no database. Stubs just enough (ABSPATH, esc_html, add_filter)
 * to load updater.php directly.
 *
 * The bug: the 0.32.0 release appended the old HTML-string changelog into the
 * new array with something str_split-shaped instead of treating it as one
 * legacy entry, leaving ~13k single-character array elements alongside the
 * real entry. $o->sections['changelog'] got that whole array handed to
 * WordPress, which expects a string there -- "View version details" could
 * come back blank or with a PHP warning instead of the changelog.
 * bt_cat_changelog_html() has to render the real entries and silently skip
 * anything that is not a well-formed {version, notes[]} entry.
 */

define('ABSPATH', __DIR__);
function esc_html($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
function add_filter(...$args) {}
require __DIR__ . '/../bt-catalog/includes/updater.php';

$pass = 0; $fail = 0;
function check($name, $cond) {
    global $pass, $fail;
    if ($cond) { echo "  PASS  $name\n"; $pass++; }
    else { echo "  FAIL  $name\n"; $fail++; }
}

check('legacy string passthrough', bt_cat_changelog_html('<h4>0.1</h4>') === '<h4>0.1</h4>');

$html = bt_cat_changelog_html([
    ['version' => '0.32.1', 'date' => '2026-12-04', 'notes' => ['Fixed a thing.', 'Also another thing.']],
]);
check('version header rendered', str_contains($html, '<h4>0.32.1</h4>'));
check('both notes rendered', str_contains($html, 'Fixed a thing.') && str_contains($html, 'Also another thing.'));

$corrupt = array_merge(
    [['version' => '0.32.0', 'date' => '2026-12-03', 'notes' => ['Real entry.']]],
    array_fill(0, 50, '<')
);
$html2 = bt_cat_changelog_html($corrupt);
check('malformed stray entries skipped, no crash', str_contains($html2, 'Real entry.') && !str_contains($html2, '<<<'));

check('non-array non-string input returns empty string', bt_cat_changelog_html(null) === '');
check('empty array returns empty string', bt_cat_changelog_html([]) === '');

echo $fail === 0 ? "\nall passed\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
