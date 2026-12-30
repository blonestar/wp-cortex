# Regression checks

Run `node scripts/regression.js` from the repository root. Node runs editor, appearance preview, search grading and storage functions with local browser doubles. CI runs this check.

Use an isolated, disposable WordPress installation at `http://cortex.invalid` for the integration suite. Install WP Cortex as `wp-cortex`, use empty default settings with no provider keys or CRM connections, and disable automatic cron. The test replaces index state, creates posts and conversations, and deliberately causes SQL errors. Discard the installation afterward.

Run from the disposable WordPress root with the plugin active.

```sh
WP_CORTEX_DISPOSABLE=1 wp eval 'require WP_PLUGIN_DIR . "/wp-cortex/scripts/regression.php";'
wp cortex index
wp cortex status
```

Run the additional provider and budget checks in a fresh disposable database, with no external credentials. They install a prompt double for that CLI process only and block network requests. The tests distinguish outages from malformed decisions, check recovery on the regular schedule and verify that later contact masking preserves cached verdicts. The weekly schedule tests verify one-minute continuations after isolated rejections, the monthly limit, a synthetic control after three rejected calls, mixed batches with up to six adjacent rejections and manual recovery. They also cover individual exchanges in a group, lazy source checks for empty searches, isolation of rejected inputs, rolling transcripts and disputed answers. A simulated model tries to submit both contact channels through the visitor tool loop to verify that only the allowed field is saved. Cases include a bare email in a later message, qualified contact refusals and a change of mind after both channels were refused. The independent contact check uses a second model double. Test mismatched quotes, other owners, missing evidence, transport errors and repeated calls in the same turn. Verify both orders of separate phone and email calls, restricted callback times, alternate formats, numeric details with and without contact channels, preservation of explicit conditions across topic changes, subsequent corrections without contact creation, consent after the latest refusal, first-person statements without a second call, automatic recovery with a rejected input in every group and attempts to copy rejected values into other fields or theme overrides.

```sh
WP_CORTEX_DISPOSABLE=1 wp eval 'require WP_PLUGIN_DIR . "/wp-cortex/scripts/knowledge-regression.php";'
```

The suite includes visitor profile permissions, private previews, contact refusals, rule evidence, long conversation review, masked excerpts and public stock filtering. Contact tests cover unsaved and repeated channels, short answers about the first callback time, dated calling windows, changes to budgets and delivery dates, combined topic and timing edits, explicit removal of a time limit and failure of the timing check. Stock tests register a temporary product type and synthetic extractor. Use a clean WordPress fixture without WooCommerce. AI verdict tests use local message doubles and make no provider requests.

Use separate WP-CLI processes for concurrency checks. A writer holding the index lock must prevent a second process from starting a rebuild. Concurrent saves from the same transcript snapshot must have one winner. Independent message appends to a visitor conversation must all survive.

## WooCommerce

On a fresh disposable site with WP Cortex and WooCommerce active, automatic cron disabled and no external credentials, finish the initial scan before running the product tests. Keep ThemeComplete and YITH inactive for this run so the script can supply controlled fixtures. The fixtures cover decimal commas, shared template edits and product descriptions with large option lists. These checks replace settings and the sync queue and create products, media, discussions, comments and a test tax rate.

```sh
wp cortex index
WP_CORTEX_DISPOSABLE=1 wp eval 'require WP_PLUGIN_DIR . "/wp-cortex/scripts/woocommerce-regression.php";'
```

For cart checks, enable the visitor chat and its WooCommerce cart switch on the disposable site. Test with logging on and off, a guest, a customer, a second independent session, a classic cart and Cart Blocks. Check these scenarios in the browser.

- View an empty cart and totals. Add two units, set four, remove one line, then add two different products and empty the cart. Cancel each change first. Compare quantities, tax, shipping and totals with the store and mini-cart.
- Change the cart in a second tab before confirmation. Double-click a confirm button, reload a pending card and simulate a lost response after a successful write. Check for stale confirmations, duplicate writes and replayed actions.
- Verify the message body, storage, transcript and lead payload contain no Store API credentials, addresses, cart keys, raw option data or executable cards. Disable cart tools, then disable WooCommerce and confirm ordinary chat remains available.
- On the ThemeComplete copy, refuse a direct add for a required material form. Add two colors of the same product manually. Ask for one color by name. Verify the correct preview, then confirm that the other color survives a quantity update and removal. Ask for a choice shared by both lines or a missing color and verify that the picker opens.
- In one conversation ask to see the empty cart, add two units, change the quantity to five, then ask for the total with tax and delivery. Verify the model receives a short assistant status between requests and the last turn only displays totals. Cancel a change and check the next status. Check that only the visitor text survives a reload for these turns. On a Serbian site check the card buttons, totals and tax note.

With product configuration enabled, repeat the following on a disposable store.

- Enable the variation field for a variable product with an available and a sold-out variation. Check incomplete attributes, stock limits, the matched variation ID and the actual variation in the cart. Disable the field and repeat without a resync.
- Enable ThemeComplete choices on a test copy. Compare manual and chat selections for KS2 Urban U1 at quantity four. Verify base, surcharge, unit price, subtotal and actual cart line. Add F5 and F1 separately. Check an invalid dependent choice restores the previous values. Check a checkbox group with minimum and maximum limits.
- Test mobile and desktop. Check no change events on reads, form confirmation on and off, cancel, changed choices between review and submission, repeated clicks, a disabled quantity tool, an unsupported upload field and a restored transcript. Repeat with the product switch off. Live field values must stay out of outgoing chat requests.

For version 2 cards, repeat with the new switches off and on. Confirm that older widgets receive no advanced actions.

- Change two black KS2 units from Mikrofiber F5 to Urban U1. Check cancellation, an expired card, another color and a matching line. Split four units into two plus two. Interrupt the reduction and check the actual cart before confirming recovery. Never remove the source first.
- Test a valid, duplicate, invalid, expired, excluded, minimum-spend and individual-use coupon on a coupon-enabled fixture. Remove a coupon and compare the discount and totals. Check the sixth attempt within a minute. Inspect outgoing history, logs and leads for codes and store errors.
- Check an unknown address, multiple packages, a free method, changed zone, delivery and pickup. Add a pickup-only item while a delivery card is pending. The stale rate must fail. Compare the pickup label and price with WooCommerce.
- Request checkout explicitly. Check exclusion from the public index, a changed cart, cancellation and confirmed navigation. Compare all totals and stop before placing an order.

On a separate disposable copy with YITH and ThemeComplete active, also compare two products with different material forms. Check the same choice with different surcharges, a swatch conditioned on the selected material, and an answer under an unpublished question. Enable the optional fields in the public index, sync and verify that the selected data appears only on its own product. Remove those fields and sync again to check both document fields and search results.

## Search & Relevance

Use another fresh disposable installation at the same test URL with WooCommerce and WP Cortex active. Disable cron, use no credentials, and leave the WP Consent API plugin inactive so the test can supply both consent outcomes. The test replaces both indexes and settings, creates products, variations and a synthetic order, and blocks mail and external HTTP.

```sh
WP_CORTEX_DISPOSABLE=1 wp eval 'require WP_PLUGIN_DIR . "/wp-cortex/scripts/search-regression.php";'
wp cortex index
wp cortex status
```

Check both administrator languages, the published and draft columns, and the weighted comparison. Confirm that the main search keeps its theme template and that secondary queries are unchanged. Do not use customer data in fixtures.

For Search Playground, change the query, product scope and missing-item lookup before applying an action. Verify that stale candidates disappear. Pin a model using two equivalent spellings, cancel and then confirm replacement. Undo must recompute the comparison. At 390 px switch between columns, then select several visible results and apply a shared rating.

In Quality tests, edit by name, check the empty expectation conflict, and run more than 15 queries with one unrated test and one intentional empty list. Verify progress, pagination, both empty transitions and metric denominators. A positive match replacing an acceptable alternative must not be marked as a regression. Test hidden and withdrawn items using the private titles operation. Compare the WordPress top five with an equivalent guest query. Check the product filter separately for each test. Confirm that a move of the first unwanted item toward the top and a reduction in expected coverage both count as regressions.

For an offline scale check, use disposable catalogs of 2,000 and 10,000 simple products sharing one title word. Run a local rebuild first. Use a main product search for that word with 12 posts per page and query result caching disabled. Assert that all products are counted and that the query uses Cortex ordering. Repeat the same search twice in each of 20 fresh PHP processes. Report median and p95 by pass, database query counts and peak PHP memory. The second pass reuses the WordPress object cache. This measures the main query without template rendering or network latency.

For the variable product check, add 2,000 published variable products named Struna 1 through Struna 2000 with one priced, visible color variation each, plus a simple Stolica Luna. Enable public variation options and run Sync. Use the main product query with 12 results per page and result caching off. Count SQL queries, calls to the WooCommerce product and variation visibility filters, peak memory and elapsed time **around the main query only**. Use a fresh PHP process for each pair of passes. Check the SQL for Cortex ordering, not just the returned IDs.

- Search for stolica. The prefix retrieves the Struna rows but only one visible parent should be checked. No variation visibility checks should run.
- Search for struna. All 2,000 parents must be checked. A title-only match does not require reading option text again. At 256 MiB, query a color shared by all 2,000 variations. Expect live visibility checks for parents and children. Withdraw a variation before Sync to check the live veto.
- Repeat under a 128 MiB PHP limit with 10,000 additional simple products sharing another word. Confirm the full count and native fallback under memory pressure. Repeat with enough memory to verify Cortex ordering. Run with the front-end bootstrap to exclude WP-CLI memory overhead and verify the actual limit with ini_get.

### Local scale results for the normalization and variation fixes

One offline run used WordPress 7.2, WooCommerce 11.4.1 and PHP 8.4.18 with 12,001 synthetic products. The two passes in each fresh process used the same main query. The measurements exclude bootstrap time, template rendering and network latency. The memory column includes the front-end bootstrap. The pre-fix sample is small, so use query counts and live checks for regression assertions instead of machine-specific timings.

| Search (128 MiB unless noted) | Processes | First pass median | Second pass median | First / second SQL queries | Peak MiB | Matches |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| stolica before | 5 | 5,619 ms | 2,316 ms | 14,015 / 2,005 | 127 | 1 |
| stolica after | 20 | 37 ms | 29 ms | 16 / 5 | 83 | 1 |
| struna after | 5 | 668 ms | 508 ms | 53 / 15 | 111 | 2,000 |
| blue after (256 MiB) | 5 | 1,705 ms | 1,337 ms | 93 / 25 | 131 | 2,000 |

The post-fix p95 for stolica was 57 ms on the first pass and 47 ms on the second. The first pass checked one parent and no variations, down from 2,001 parent checks and 4,000 variation visibility callbacks. Both Struna passes checked 2,000 parents. Each blue pass checked 2,000 parents and triggered 4,000 variation visibility callbacks. Before bulk loading, a blue spot check made 14,017 SQL queries on its first pass. WooCommerce versions without the bulk transient helper may perform more queries. A separate 10,000-hit smoke test used the native predicate at 128 MiB and Cortex ordering at 256 MiB, with all hits counted in both cases.

### Large wildcard fixture

Use another fresh disposable WooCommerce installation with no products, the same blocked HTTP and mail setup, and WP Cortex active. Run from the WordPress root. The seed step replaces index data and creates one product with 300 children, each offering 16 colors and 16 sizes. Each step uses a separate PHP process. Use the Local PHP executable and its shared library path where necessary.

```sh
export WP_CORTEX_DISPOSABLE=1
CORTEX_VARIATION_STEP=seed wp eval 'require WP_PLUGIN_DIR . "/wp-cortex/scripts/search-variations.php";'
for step in index query; do
  CORTEX_VARIATION_STEP="$step" php -d opcache.enable_cli=1 -d memory_limit=128M -r '
    $_SERVER["HTTP_HOST"] = "cortex.invalid";
    $_SERVER["REQUEST_URI"] = "/";
    require "wp-load.php";
    require WP_PLUGIN_DIR . "/wp-cortex/scripts/search-variations.php";'
done
```

Check that the reported limit is 128M. The offline fixture indexed 76,800 possible combinations in 0.143 s and ran the four positive and negative searches together in 0.310 s. Each process peaked at 93 MiB on the same local PHP 8.4.18 installation. These figures exclude fixture creation and are not production latency estimates.
