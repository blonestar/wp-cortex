# Regression checks

Run `node scripts/regression.js` from the repository root. Node runs editor, appearance preview and storage functions with local browser doubles. CI runs this check.

Use an isolated, disposable WordPress installation at `http://cortex.invalid` for the integration suite. Install WP Cortex as `wp-cortex`, use empty default settings with no provider keys or CRM connections, and disable automatic cron. The test replaces index state, creates posts and conversations, and deliberately causes SQL errors. Discard the installation afterward.

Run from the disposable WordPress root with the plugin active.

```sh
WP_CORTEX_DISPOSABLE=1 wp eval 'require WP_PLUGIN_DIR . "/wp-cortex/scripts/regression.php";'
wp cortex index
wp cortex status
```

Use separate WP-CLI processes for concurrency checks. A writer holding the index lock must prevent a second process from starting a rebuild. Concurrent saves from the same transcript snapshot must have one winner. Independent message appends to a visitor conversation must all survive.

## WooCommerce

On a fresh disposable site with WP Cortex and WooCommerce active, automatic cron disabled and no external credentials, finish the initial scan before running the product tests. Keep ThemeComplete and YITH inactive for this run so the script can supply controlled fixtures. The fixtures cover decimal commas, shared template edits and product descriptions with large option lists. These checks replace settings and the sync queue and create products, media, discussions, comments and a test tax rate.

```sh
wp cortex index
WP_CORTEX_DISPOSABLE=1 wp eval 'require WP_PLUGIN_DIR . "/wp-cortex/scripts/woocommerce-regression.php";'
```

On a separate disposable copy with YITH and ThemeComplete active, also compare two products with different material forms. Check the same choice with different surcharges, a swatch conditioned on the selected material, and an answer under an unpublished question. Enable the optional fields in the public index, sync and verify that the selected data appears only on its own product. Remove those fields and sync again to check both document fields and search results.
