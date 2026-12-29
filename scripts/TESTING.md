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
