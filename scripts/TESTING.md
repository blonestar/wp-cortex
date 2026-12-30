# Regression checks

Run `node scripts/regression.js` from the repository root. Node runs editor, appearance preview and storage functions with local browser doubles. CI runs this check.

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
