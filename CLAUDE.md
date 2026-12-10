# BT Catalog

Boomer T's unified blank-apparel catalog. Ingests three suppliers into one cache table and
renders a BT-branded storefront with a quote flow: browse blanks, pick sizes, pick
decoration, send to the quote desk. No checkout. Retail is cost times markup; **cost is
never exposed to customers**.

- Live: boomerts.com/catalog/ via the `[bt_catalog]` shortcode
- Current version: **0.32.0**. Constant `BT_CAT_VERSION`, function prefix `bt_cat_`.
- Repo: `strummer95/bt-catalog`

`HANDOFF.md` in this repo is a long historical record of how each feature was built and why.
It is accurate but stale on version numbers. Read it when you need the reasoning behind a
design; trust the code and this file for current state.

## Environment

**Boomer T's Ink & Thread is a separate company from Duck and Rabbit Co.** Dillon's dad's
shop. **AWS Lightsail Bitnami WordPress + Elementor, NOT IONOS.** Boomer T's is or would be
a dealer on PresStora, but the two are not affiliated and BT must never depend on PresStora
at runtime.

**Dillon works only through the WordPress dashboard.** No SSH, no SFTP. Everything ships as
a plugin update.

Brand: navy `#27267e`, pink/magenta `#e535ab`, Oswald.

## Release process

Every version bump touches four places, and **they must all match** or WordPress loops
forever. This has bitten this repo before (see the commit "Fix version mismatch, zip
declared the old version, causing an update loop").

1. `Version:` in `bt-catalog/bt-catalog.php`
2. `BT_CAT_VERSION` in the same file
3. `version` in `manifest.json`
4. The version inside the zip

Run `php tests/release.test.php` before you commit. It checks all four spots agree, that
both zips exist and declare the right version inside, that `download_url` is the versioned
raw URL, and that the manifest still parses.

**`changelog` in `manifest.json` is ONE HTML STRING, not a list.** The 0.32.0 release
prepended an entry to it as though it were a list, which exploded the whole history into
13,190 single-character entries and took the file from 14 KB to 120 KB. The version and the
download URL were still right, so the update itself worked and nothing looked wrong until
somebody opened the Updates panel. Prepend with string concatenation:
`m['changelog'] = new_entry + m['changelog']`. The release test fails on that shape.
bt-portal and bt-halftoner were hit by the same mistake on the same day.

Steps:

1. Edit files under `bt-catalog/`.
2. Bump the header `Version:` and `BT_CAT_VERSION` together.
3. `node --check` all touched JS and `php -l` all touched PHP. The container does now
   carry PHP 8.4, so lint rather than brace-auditing by hand.
4. Build `bt-catalog-X.Y.Z.zip` and plain `bt-catalog.zip` at the repo root. Zip the
   `bt-catalog/` folder itself, excluding `.DS_Store`.
5. Update `manifest.json`: version, `download_url` at the **versioned** raw URL, changelog.
6. Commit and push to `main`.
7. Dillon: **BT Catalog → Check for updates** (the panel at the bottom of the BT Catalog
   page), then **Plugins → Update Now**.

`uploads.github.com` is blocked from the container, so GitHub Release assets can't be
attached. That is why releases use versioned raw zips. The updater reads `manifest.json`
through `api.github.com` with `Accept: application/vnd.github.raw`, so a push is live
instantly.

`includes/bt-admin.php` is byte-identical across bt-portal, bt-catalog, bt-quote,
bt-accounts and bt-dtf. Don't fork it; if it changes, re-copy into all five in the same
round.

**Where the update check lives is a fixed rule across the BT plugins:** the shared panel
is the last thing on the plugin's own top-level admin page. Never a separate Updates
submenu. BT Transfers was the one exception until 0.7.5 and it is not coming back.

**`updater.php`'s `bt_cat_update_info()` renders `changelog` through `bt_cat_changelog_html()`
(0.32.1), never hands it to `$o->sections['changelog']` directly.** `manifest.json`'s
`changelog` is one HTML string (see the release-test rule above) and the helper passes a
string straight through unchanged, so today this is a no-op. It also understands a
version-keyed `[{"version", "date", "notes": [...]}]` array shape, rendering each
well-formed entry to HTML and silently skipping anything that is not `{version, notes[]}` —
belt-and-suspenders against the 0.32.0 class of bug (a stray array landing in `changelog`
once exploded into ~13k single-character entries; bt-portal was hit by the same root cause
the same day), so a malformed or mis-shaped `changelog` degrades the "View version details"
popup instead of crashing the update check.

## Suppliers

**S&S Activewear** (`ingest.php`, `ss-admin.php`). Base `https://api.ssactivewear.com/V2/`,
HTTP Basic, username = account number, password = API key. Account **#11351**. Credentials
live in plugin settings, server-only, never in the repo. Styles:
`GET /V2/styles/?pageSize=10000` (~5,700). Colors and pricing:
`GET /V2/products/?style=<styleID>&pageSize=500`. `customerPrice` is YOUR cost. Image URLs
are `https://www.ssactivewear.com/` plus the path. **Rate limit 60 calls/min.**

**SanMar** (`sanmar.php`). Native PromoStandards SOAP on port 8080, no fee, no API key.
Auth is SanMar.com username plus password, customer **#108175**. Three services must all
agree: ProductData `getProduct` at **wsVersion 1.0.0** (1.1.0 returns error code 115),
MediaContent `getMediaContent` at 1.1.0, PricingAndConfiguration
`getConfigurationAndPricing` at 1.0.0 with `priceType` Customer. `getProduct` returns no
hex, no images and no price, which is why all three are needed. Customer pricing is the
current **effective net** price, so it returns sale pricing during a sale window and a
re-sync after the sale updates it back. Style cost is the lowest piece price carried by at least a
quarter as many parts as the biggest price group, **never plain MIN across parts** (one closeout part
priced PC78ZH under SanMar's own sale price). Expired/future-dated price rows are ignored.
`bt_cat_sanmar_reprice_*` re-pulls pricing only for every SanMar row: queued on each update, then nightly.

**Prices stay current on their own.** Nightly: S&S refresh 08:00 UTC, SanMar re-price 09:00, EG-PRO
re-import 10:00. The main BT Catalog page has a Prices panel (last-updated per supplier) and one
"Update all prices now" button. Every refresh leaves `retail_override` alone.

Requires on the live server: account onboarded for Web Services, boomerts.com server IP
whitelisted by SanMar, port 8080 outbound open, php-soap enabled. All confirmed working.
Cannot be tested from the container.

**EG-PRO** (`egpro.php`). Not a distributor. A house-brand manufacturer on Shopify, so the
catalog comes from the public feed `egpro.com/products.json?limit=250&page=N`, page-walked
server-side with a 40-page cap. No credentials, no dedup, everything they make is
exclusive. Representative cost is the **cheapest** variant so extended-size upcharges never
inflate the headline price. EG-PRO is always tier `best` by code rule, not by the map.

## The dedup model

**SanMar is the preferred supplier as of 0.32.0** (`bt_cat_prefer_supplier()`, option
`bt_cat_prefer_supplier`, filter of the same name, values `sanmar` | `ss`, default `sanmar`).
Dillon asked for it; it is an option, not a rewrite, because it is a trading decision that can
change again. Before this, S&S always won: the SanMar import simply refused any style S&S carried.

- `bt_cat_apply_supplier_preference()` in `db.php` is one pass over the table. It groups on the
  normalized style number (`bt_cat_style_norm`) with a fuzzy brand test (`bt_cat_brands_match`:
  equal, or either contains the other) and flags the losing copy `dup_hidden = 1`.
- **The loser is hidden, never deleted and never `active = 0`.** Deleting throws away
  `retail_override`, which is hand-set. `active = 0` would drop the row out of the nightly S&S
  reprice (that query reads `active=1`), so its cost would go stale and flipping the preference back
  would show a year-old price. Hidden rows keep syncing and repricing; they are simply not offered.
- It cannot run per row in `bt_cat_upsert()`: a new row cannot know whether its opposite number
  exists yet, and the two imports do not run together. It runs when a full S&S sync drains, when the
  SanMar queue drains, after the nightly refresh, on the version upgrade, and from the admin button.
- `dup_hidden=0` is in `bt_cat_filter_where()` so the list and the facet counts agree by
  construction, and in `bt_cat_featured_resolve()`, the export, and the admin featured/popular
  lookups. It is deliberately NOT in `pricing.php` (the override editor), so a hidden row can still
  be priced, nor in `bridge.php`, which answers PresStora by style number.
- **Flipping the preference is not enough on its own.** Earlier imports refused every overlapping
  style, so those SanMar rows do not exist and there is nothing to prefer until the SanMar import is
  re-run (~2 hours at 25/min). The admin page says so in as many words.
- The brand denylist is checked whichever way the preference points, and is unaffected by it.

Two mechanisms handle the overlap itself:

1. **Full-skip denylist** (`bt_cat_sanmar_denylist`): brands S&S stocks completely and
   SanMar re-codes, so style numbers can't be matched (Gildan G500 vs 5000, Hanes, Jerzees,
   Fruit of the Loom, Bella+Canvas, Next Level, Comfort Colors, Champion, Anvil, American
   Apparel, New Era).
2. **Per-style dedup** for every other brand: match on brand plus normalized style number.
   With SanMar preferred (the default since 0.32.0) the SanMar style is imported either way and
   the S&S copy is hidden; with S&S preferred the SanMar import skips it outright, as it always
   did. Richardson 112 overlaps, 168 is SanMar's alone.

The skip list must match **SanMar's** brand spellings, e.g. "Port & Co" not "Port &
Company". Dedup requires the S&S full sync to be complete, since the index is built from
catalog rows. `bt_cat_sanmar_cleanup()` re-applies the rules to already-imported rows.

## Derived attributes

Suppliers give a garment type and a marketing title and nothing else. Every shopping
dimension is derived **once at import** into real columns, never computed at query time:
`bucket`, `aud`, `neck`, `sleeve`, `closure`, `size_set`, `color_fams`, plus `tier` and
`perf`.

Rules that matter:

- Name and category are authoritative. **Description is marketing copy and stays out of
  it.**
  The one exception is `material` (0.29.0, cotton/poly/blend/other): fiber content exists nowhere else,
  so `bt_cat_derive_material()` reads specs + description, but only a percentage composition
  statement, first one wins (heather exceptions come after), 85%+ of one fiber names it. Partial
  callers of `bt_cat_derive_attrs()` that pass no description/specs get no `material` key, so they
  never blank it.
- An attribute that can't be determined stays `''`, and an empty value is never offered as
  a filter. That alone is what makes "no Sleeve Length on a hat" work.
- Detection order: bucket gate first, then explicit tokens, then a type default (unmarked
  tee = short sleeve crew, unmarked hoodie = long sleeve pullover). Layer pieces force long
  sleeve regardless.
- Use `bt_cat_attr_word()` for stems that are substrings of other words. Plain
  `strpos('snap')` tagged "**Snap**back Trucker Cap" as a snap-front garment.
- Sizes are canonicalized (`XXL`/`2X` → `2XL`, `Youth L` → `YL`, `One Size` → `OSFA`).
  Unrecognized tokens are stored but never offered as a chip.

**Every write path must go through `bt_cat_upsert()`.** Three paths once bypassed it and
left `bucket` empty, which makes a row invisible to every facet: `bt_cat_sync_seed()`,
`bt_cat_sync_batch()` and `bt_cat_refresh_batch()`. If you add a write path, merge
`bt_cat_derive_attrs()` into it.

Backfills are version-gated. Attrs run on **init** (not `admin_init` like tiers) because
the storefront filters on those columns and waiting for an admin page load would show
visitors an empty rail.

## Filters and facets

`bt_cat_read_params()` normalizes every filter once. `bt_cat_filter_where($p, $skip)`
builds the WHERE, and **both the list and the facet counts call it**, so counts cannot
drift from results by construction. `$skip` omits one filter so a facet never narrows
itself: picking Crew leaves V-Neck clickable.

A category filter must read the derived `bucket` column, never expand to LIKE substrings.
`LIKE '%tshirt%'` matches "Swea**tshirt**s", which is how sweatshirts once appeared under
T-Shirts while the count disagreed.

One `GROUPS` config in `catalog.js` drives both the header dropdowns and the sidebar rail,
so a filter can't exist in one and not the other. Since 0.29.3 a group is **never hidden**: a narrow
search used to leave every group under 2 options and blank the whole bar and rail. A group with zero
options for the current results gets class `dim` (greyed, menu won't open, rail says "None in these
results").

Quality tiers (`tiers.php`) are a static style-number map from the SanMar Navigator guides,
647 styles, matched across all suppliers by normalized style number. **Nike is intentionally
excluded from tiers**, though Nike performance items do still show under Performance.
Performance is detected from fabric and specs, not names, and is surfaced as a synthetic
category that overlaps others rather than as its own filter group.
**Long Sleeve Tees** (`BT_CAT_LS_TEES`, 0.28.0) is a second synthetic category, `bucket='T-Shirts' AND
sleeve='long'`, ordered right after T-Shirts, and hidden while a Sleeve filter is active (otherwise it shows the
same count as T-Shirts). An unrecognized supplier category no longer becomes the
bucket outright: `bt_cat_attr_bucket()` tries the title first and keeps the raw label only as a last resort.

## Structure

`bt-catalog.php` main · `includes/db.php` table `wp_bt_catalog` plus `bt_cat_upsert` ·
`ingest.php` S&S · `sanmar.php` · `egpro.php` · `sync.php` autoprice, cron, batch import,
429 handling · `attrs.php` derived attributes · `tiers.php` quality plus performance ·
`pricing.php` retail overrides · `rest.php` public `boomerts/v1` endpoints (`catalog`,
`catalog/item`, `catalog/facets`) · `export.php` export for PresStora import ·
`admin.php` / `ss-admin.php` / `bt-admin.php` · `assets/catalog.css` scoped to `#btcat-root`
· `assets/catalog.js` the storefront

Autoprice is cost times markup, rounded up to `.95`.

## Open items

- DONE 0.25.0: the drawer's Send step posts to BT Quote's `boomerts/v1/quote` (same
  endpoint and inbox as Quick Quote, params `your-name` / `your-email` /
  `your-organization` / `your-phone` / `your-message`). Before that, Send only flipped the
  drawer to "sent" client-side and every catalog quote request was silently lost. Never
  show a success state the server has not confirmed.
  0.29.5: `catalogSummary()` always writes `Decoration: PRINT - N locations` or `Decoration:
  EMBROIDERY - <type>` (print used to send only `Locations: N`), and one `Color:` / `Sizes:` / `Blank:`
  line per garment. Quote lines carry the product's own `sizeList`; `lineSizes()` drives the drawer
  inputs and the email, since the fixed XS-5XL `SIZES_ORDER` dropped 6XL, youth and OSFA.
- Verify Quick Quote price parity against the portal for a known combo, and decide whether
  `retail` should send the doubled retail (current) or raw cost. **Read the open
  `PRINT_TIERS` inversion in the bt-quote CLAUDE.md first.** Prices come from that engine,
  and the fix to those tiers is a business decision needing Dillon's real print costs and
  target margin. Report mismatches; don't change the tiers to make them agree.
- Price Point Premium tees are tagged whole-page `better` rather than split good/better,
  pending Dillon.
- **Next up for Boomer T's**: the Bruce AI integration. Quote step feeds a Woo cart with
  quote meta, and a Bruce embed joins on quote ID. First step is an event-discovery probe
  to find the design-submitted event.

## PresStora bridge (0.26.0)

`includes/bridge.php` adds `GET /boomerts/v1/bridge/style`: one style by number, with
colors, sizes, specs **and cost**, so PresStora can use the SanMar styles this server
already imported and is already whitelisted for. The route is `__return_true` on purpose
because it checks a signature inside `bt_cat_bridge_auth()`; unsigned requests get 401.
Cost must never leave through the public catalog routes, only through this signed one.
This is PresStora reading from BT, not BT depending on PresStora.

## Secrets (this repo is public)

No key or password is ever written in this repo. `includes/secrets.php` reads each one from a
wp-config.php constant first (`BT_CAT_SS_APIKEY`, `BT_CAT_SANMAR_PW`, `BT_CAT_BRIDGE_KEY`), else
from the plugin option, which the admin pages save encrypted (`bt_cat_seal()`, keyed from the
site's AUTH salts). A value saved before that is plain text and still reads until saved again.
Saved keys are never echoed back into a form. `includes/updater.php` only accepts a
`download_url` on `raw.githubusercontent.com/<update repo>/`.

## Not in any repo

The spirit wear lead page (`[bt_spiritwear]`) and fundraiser page (`[bt_fundraiser]`) are
Code Snippets on the site, not part of this plugin or any repo.

## Working notes

- Compact, always. Text sizing errs UP: table body 15px or larger, badges 13px or larger.
- Terse and results-first. Ship the deliverable, not narration.
