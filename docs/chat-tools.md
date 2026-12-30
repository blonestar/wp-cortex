# Chat tools

The admin chat and the visitor chat answer by calling **tools** (functions the model can call). Each chat has its own set:

| Chat | Built-in tools | Classes | Theme folder | Filter |
|---|---|---|---|---|
| Admin | the `wp-cortex/*` abilities, `open_post`, `open_admin_page`, `select_tab`, `reload_page`, `create_post`, the editor tools `edit_post`, `create_terms`, `edit_seo`, `edit_fields`, `get_editor_content`, `list_block_types`, `edit_content`, `save_post`, `publish_post`, `set_post_status`, `preview_post`, `clear_cache`, `propose_skill`, `use_skill` | `src/Chat/Tools/Admin/` | `wp-cortex/tools/admin/` | `wp_cortex_admin_chat_tools` |
| Visitor | `search_site`, `get_page`, `go_to_page`, `save_contact_details`, `report_issue`, [eleven WooCommerce cart tools](#visitor-cart-cards), [five product tools](#product-page-tools) | `src/Chat/Tools/Public/` | `wp-cortex/tools/public/` | `wp_cortex_public_chat_tools` |

A theme or a plugin can add tools, change parts of a built-in tool (for example its description or its system prompt lines) or remove a tool.

Administrators manage tools under **Tools & limits** in **Settings > Admin chat** and **Settings > Visitor chat**. Each tool from Cortex, the theme or a plugin has a switch and a per-message call limit. Administrators can also allow abilities registered by WordPress and other plugins in the admin chat (see [Abilities of other plugins](#abilities-of-other-plugins)).

## How a turn uses tools

The visitor prompt includes the approved behavior profile, active instructions and business rules, and up to four locally matched facts. The assistant may label a turn with goal, preference, refusal, dispute, open or resolved. Only these labels are accepted, and none changes the contact decision. Contact refusal detection uses the same bounded history as the model. A general refusal or two declined channels remove `save_contact_details`. A single declined channel leaves the other available for details volunteered by the visitor. The registry omits declined phone or email fields from the declaration and filters model arguments before execution, including overrides. The registry matches proposed channels to visitor text. A first message consisting only of an explicit first-person channel statement can be handled locally. A local check compares the proposed values with the same conversation’s saved contact. Only matching historical channels can be skipped on a topic update. The check returns flags and matching field names without exposing stored values to the verifier. Other proposed channels, timing corrections and uncertain numeric data share at most one additional visitor-model check per turn. It has no tools and must quote visitor evidence. It considers the current message and up to six previous turns. Only messages after a refusal can establish renewed permission. A timing restriction alone never reopens contact. The number and permission may arrive in separate messages. Only explicitly submitted values can be saved, even when the verifier identifies a second channel for a later tool call. Numeric details are classified without rewriting the source values. Unknown fields and copies of contact values are filtered before overrides run. The built-in store keeps the verified calling restriction in the existing contact JSON under the conversation lock. With a saved phone, the same check distinguishes a first timing reply from a topic update. Later topic edits retain the restriction, including when a budget or delivery date changes. A replacement or explicit removal requires current visitor evidence. Timing-only changes require a saved phone and preserve the topic. A combined edit takes the new topic from the sanitized request. If the timing check fails, the chat reports the failure and leaves the request unchanged. The internal key is omitted from tool responses, list views and CRM payloads, which show the combined request. When the optional stock rule is active, `search_site` accepts `recommend=true` to require a public product with an indexed WooCommerce stock status of `instock`. The tool never reads private inventory data. Unfiltered `search_site` queries can supply additional active facts in `information`. Facts have no post ID and cannot be linked as pages. Private Knowledge previews bypass theme tool definitions and filters, allowing only the built-in `search_site` and `get_page` tools subject to the visitor tool settings.

1. The agent creates the turn context: `AdminContext` (screen, current post, posts seen, UI actions, skills) or `PublicContext` (the visitor's conversation, current page, pages seen, navigation). `$context->search()` reads the admin index in the admin chat and **only the public index** in the visitor chat.
2. `ToolRegistry::build()` takes the built-in tools (in the admin chat also the allowed abilities of other plugins), applies the theme files, then the filter, leaves out the tools switched off under Settings > Admin chat or Visitor chat > Tools & limits and keeps the tools whose `is_available()` returns true.
3. The model gets each tool's name, `description()` and `parameters()` (JSON schema); the system prompt gets each tool's `instructions()` lines.
4. `AgentLoop` runs the model and calls `execute( $args, $context )` for every function call until the model answers. A call beyond the tool's per-message limit gets an error instead; calls that return an `error` do not count.

Tools are created for each turn, so a tool can keep state of that turn in its properties.

## Theme files

Put one PHP file per tool in the theme:

```
wp-content/themes/my-theme/wp-cortex/tools/
├── admin/                       Admin chat (administrators)
│   └── open_crm_record.php
└── public/                      Visitor chat (anyone on the site)
    ├── opening_hours.php        New tool
    ├── report_issue.php         Changes the built-in report_issue
    ├── go_to_page.php           Removes the built-in go_to_page
    └── _helpers.php             Not loaded (starts with "_")
```

- The file name is the tool name: letters, digits, `_` and `-`, up to 64 characters.
- A child theme file replaces the parent theme file with the same name.
- The file returns a **definition array**, a **`Tool` object** or **`false`** (remove the tool).

### New tool

```php
<?php
// wp-cortex/tools/public/opening_hours.php
return array(
	'label'        => 'Opening hours',
	'description'  => 'Returns the opening hours of the office. Call it when the visitor asks when the office is open.',
	'parameters'   => array(
		'type'       => 'object',
		'properties' => array(
			'day' => array(
				'type'        => 'string',
				'description' => 'Optional. Day of the week in English, for example "monday".',
			),
		),
	),
	'instructions' => 'When the visitor asks about opening hours, call opening_hours instead of searching the site.',
	'available'    => static fn( $context ) => (bool) get_option( 'my_office_hours' ),
	'callback'     => static function ( array $args, $context ) {
		return array( 'hours' => get_option( 'my_office_hours' ) );
	},
);
```

`description` and `callback` are required for a new tool.

### Changing a built-in tool

Give only the keys to change; the others stay as they are.

```php
<?php
// wp-cortex/tools/public/report_issue.php
return array(
	// A Closure gets the context and the built-in value.
	'description'  => static fn( $context, $inherited ) => $inherited . ' Also use it for problems with the online shop.',
	'instructions' => static function ( $context, array $inherited ) {
		$inherited[] = 'Before reporting a shop problem, ask which product it is about.';
		return $inherited;
	},
);
```

```php
<?php
// wp-cortex/tools/admin/open_post.php: log every post opened by the assistant.
return array(
	'callback' => static function ( array $args, $context, $base ) {
		$result = $base->execute( $args, $context );
		error_log( 'Cortex opened post ' . (int) ( $args['post_id'] ?? 0 ) );
		return $result;
	},
);
```

To change an ability, use its function name, for example `wpab__wp-cortex__list-fields.php`.

### Definition keys

| Key | Type | Notes |
|---|---|---|
| `label` | string | Name shown in the admin. |
| `note` | string | What else decides whether the tool is offered (for example a setting), shown under Settings > Admin chat or Visitor chat > Tools & limits. |
| `description` | string or `Closure( $context, string $inherited )` | What the model reads to decide when to call the tool. |
| `parameters` | array, null or `Closure( $context, ?array $inherited )` | JSON schema of the arguments (`type: object`). |
| `instructions` | string, string[] or `Closure( $context, array $inherited )` | Lines added to the system prompt while the tool is offered. |
| `available` | bool or callable `( $context )` | When overriding a built-in tool it can only hide the tool, never offer a tool the plugin does not offer (for example when its setting is off). |
| `callback` | callable `( array $args, $context, ?Tool $base )` | Returns the response for the model, usually an array. Return `array( 'error' => '...' )` on failure. `$base` is the built-in tool being overridden, or null. |

Only Closures (and invokable objects) are called for `description`, `parameters` and `instructions`. Strings and arrays are used as they are, even if they happen to name a function.

## Tool classes

For larger tools, return an object implementing `WPCortex\Chat\Tools\Tool`. Extending `AbstractTool` gives defaults for `label()`, `is_available()`, `parameters()` and `instructions()`:

```php
<?php
// wp-cortex/tools/admin/open_crm_record.php
use WPCortex\Chat\Tools\AbstractTool;
use WPCortex\Chat\Tools\ToolContext;

final class My_Open_Crm_Record extends AbstractTool {
	public function name(): string {
		return 'open_crm_record';
	}

	public function description( ToolContext $context ): string {
		return 'Opens the CRM record of a customer by email address.';
	}

	public function parameters( ToolContext $context ): ?array {
		return array(
			'type'       => 'object',
			'properties' => array( 'email' => array( 'type' => 'string' ) ),
			'required'   => array( 'email' ),
		);
	}

	public function execute( array $args, ToolContext $context ) {
		$url = my_crm_url( sanitize_email( $args['email'] ?? '' ) );

		if ( ! $url ) {
			return array( 'error' => 'No record for this email address.' );
		}

		$context->navigate( array( 'url' => $url, 'title' => 'CRM record' ) ); // AdminContext.

		return array( 'ok' => true );
	}
}

return new My_Open_Crm_Record();
```

## Filters

```php
add_filter(
	'wp_cortex_public_chat_tools',
	static function ( array $tools, $context ) {
		unset( $tools['go_to_page'] );                                     // Remove.
		$tools['get_page'] = array( 'description' => 'Reads one page.' );  // Change (merged with the built-in tool).
		$tools['opening_hours'] = new My_Opening_Hours_Tool();              // Add.

		return $tools;
	},
	10,
	2
);
```

`wp_cortex_admin_chat_tools` works the same way for the admin chat. Filters run after the theme files.

## What the context offers

Both contexts:

- `scope()`: `admin` or `public`.
- `search()`: `SearchService` over the index of the scope (`search()`, `get_document()`, `find_authors()`, ...).
- `set_item( $key, $item )`: a transcript item shown after the answer, for example `array( 'role' => 'notice', 'text' => '...' )`. A later item with the same key replaces the earlier one.

`AdminContext`: `screen()`, `is_frontend()`, `post_id()`, `user_id()`, `admin_pages()`, `tabs()`, `editor()` (the post open in the block editor as it is in the editor, sanitized by `EditorState`: `title`, `excerpt`, `slug`, `terms`, `seo`, `blocks`, `fields`; null on other screens), `skills()`, `is_known_post()`, `add_known_posts()`, `navigate( array( 'url', 'title', ... ) )`, `add_action()`. Responses of every admin tool are scanned for posts (`results`, `groups`, or a single `id` with a `title`), so posts a custom tool returns can be cited as `#ID` cards and opened with `open_post`.

`PublicContext`: `chat_id()`, `post_id()`, `page_url()`, `image_name()`, `current()`, `post_types()`, `get_public_document()`, `public_authors()`, `remember( $id, $title, $url, $snippet )` (lets the answer link the page as `[label](#ID)`), `navigate( $id, $title, $url )`, `reload()` (reloads the page the visitor is on).

## Editor tools

While the block editor of a post is open, the chat panel sends the post as it is in the editor (including unsaved changes) with every message: title, excerpt, slug, status, template, parent, order, author and featured image (those the post type has and the user can change), term IDs of the taxonomies the user can assign, the Yoast SEO title, meta description and focus keyphrase (when Yoast SEO is active), the blocks (client ID, block name, depth, the inline HTML of text blocks, the field values of ACF blocks and a few simple attributes of other blocks), the block types the editor allows at the top level of the post (name and title) and the ACF fields of a simple type. `EditorState::sanitize()` cleans it (and drops it when the user cannot edit the post); ACF field types, labels and choices come from ACF, and only top-level fields of the field groups shown for the post are kept.

| Tool | Changes |
|---|---|
| `edit_post` | title, excerpt, slug, terms (existing terms only, by name; the list replaces the current terms of that taxonomy), template (one of the templates the editor offers for the post), parent (a post of the same type, by ID) and order of hierarchical post types, author (an existing user who can write posts of that type, by display name or username; only when the user can edit others' posts), featured image (an image already in the Media Library, by ID or by words from its title or file name; when several match the model gets the list and asks) |
| `create_terms` | nothing in the editor until confirmed: an action card for up to 10 new terms of one taxonomy (optionally under an existing parent term). The only editor tool that writes to the database, so it is a `ConfirmableTool`: `run_confirmed()` creates the terms (`wp_insert_term()`, with the capability the editor asks for: `edit_terms` for hierarchical taxonomies, `assign_terms` for the others) and returns an `edit_post` UI action that adds them to the post in the editor |
| `edit_seo` | Yoast SEO title, meta description, focus keyphrase (only with Yoast SEO) |
| `edit_fields` | ACF fields: text, textarea, number, email, URL, select, radio, true/false, range (by field key) |
| `get_editor_content` | nothing: returns the blocks in pages of about 10,000 characters |
| `list_block_types` | nothing: returns the block types the editor allows in the post and the block patterns registered for its post type; with `search` also their descriptions, the fields of ACF blocks that can be filled and the text blocks of patterns |
| `edit_content` | `replace` the text of a paragraph, heading, list item, preformatted, verse or button block (inline HTML), `insert_before` / `insert_after` HTML (converted to blocks by the editor), `insert_block` a block by its type (with `fields` for an ACF block and `html` for the blocks inside it), `insert_pattern` a block pattern (with `texts` for its text blocks), `move` a block before, after or inside another one, `duplicate` a block, `set_fields` of an ACF block, `remove` a block, `select` a block (selects it and scrolls to it, changes nothing), `recover` a block the editor found invalid (`get_editor_content` marks it `invalid`; rebuilt from its attributes like "Attempt recovery"). Invalid blocks of inserted patterns and block markup are recovered automatically, and an insert whose inner blocks the parent does not allow (`allowedBlocks`, `parent`; for example HTML directly in `core/columns`) is skipped |

Apart from `create_terms` after its confirmation, the editor tools never write to the database. They only validate the change and add a UI action (`edit_post`, `edit_seo`, `edit_fields`, `edit_content`); `assets/js/chat.js` applies it in the editor (`core/editor` `editPost()`, the Yoast SEO store, the ACF JS API, `core/block-editor`), so the post is marked as changed and the user saves it or undoes the change. They need no confirmation card for that reason.

While the editor finds blocks of the post invalid ("Block contains unexpected or invalid content", `invalid` in `get_editor_content`), nothing that puts the post online is saved from the chat: `publish_post`, and `save_post` on a published or scheduled post, return an error with the invalid blocks instead of an action card (`EditorSave::invalid_blocks()`, which leaves out blocks an `edit_content` call of the same reply recovers or removes), and `chat.js` checks the editor again before `savePost()` and refuses a published or scheduled save even from a confirmed card. A draft or pending save, switching a post to draft and a preview still run, with a warning for the model. The assistant offers to recover, remove or show the blocks and changes them only after the user picks one. The user can still publish with the editor's own button. The block text attributes (`EditorState::TEXT_BLOCKS`) and ACF field types (`EditorState::FIELD_TYPES`) are listed in both files and must be kept in sync.

Blocks and patterns (`Chat\Tools\Admin\BlockCatalog`): a block can only be inserted when its type is in the list the editor reported, and the browser checks again that the editor allows it in that place (`canInsertBlockType()`, and `supports.multiple`), so locked templates and allowed block lists keep working; a change the editor refuses is skipped and the user is told. Patterns come from `WP_Block_Patterns_Registry` (those shown in the inserter for the post type, without template patterns); the tool sends the pattern's markup to the browser, which parses it. The text blocks of a pattern are counted in document order on both sides (`BlockCatalog::pattern_texts()`, `fillTexts()` in `chat.js`). For an ACF block the chat fills top-level fields of a simple type or WYSIWYG fields (`BlockCatalog::FIELD_TYPES`) from the field groups assigned to the block, written to the block's `data` attribute as ACF stores it (value by field name, field key under `_name`); repeaters, groups, images and other complex fields are left to the user. A block inserted in a reply gets its client ID in the browser, so the model fills it in the same operation and can address it only from the next message on.

### Saving, publishing and previewing

If an edit fails, review any partial changes before requesting a new save. That reply skips saving, preview and navigation.

On request the chat can also save the post open in the editor. These tools do not write to the database either: they add a `save_post` UI action (`Chat\Tools\Admin\EditorSave`) and `chat.js` saves the post through the editor (`core/editor` `editPost()` for the status and date, then `savePost()`), exactly as the editor's own buttons do, so the user's capabilities, revisions, meta boxes and save hooks all apply.

| Tool | Does | Confirmation card |
|---|---|---|
| `save_post` | saves the post with the status it has in the editor (Save draft / Update) | when the post is published, private or scheduled, or its status was changed to one of those in the editor |
| `publish_post` | publishes the post, or schedules it with `date` (`YYYY-MM-DD HH:MM`, site time, at least two minutes ahead when confirmed); needs `publish_post` for the post, and refuses a post that is already published | always |
| `set_post_status` | switches the post to `draft` (also unpublish, unschedule) or `pending` and saves it | when the post is published, private or scheduled |
| `preview_post` | prepares a preview like the Preview button (`__unstableSaveForPreview()`: a draft is saved, changes of a published post are autosaved) and shows a link in the chat | never |

A save that changes what visitors see never runs on the model's call. The tool adds an action card (`ConfirmableTool`, see below) and its `run_confirmed()` checks the user's capabilities again and returns the UI action in the `ui_action` key of its result; `ChatAgent::resolve_action()` takes it out and returns it with the UI actions of the reply. Only that action has `confirmed: true`, and `chat.js` refuses to save a post that is or would become published without it. The card of such a tool is marked `client` and shows "Sent to the editor" instead of "Done", because the save itself happens in the browser.

The browser saves after the changes of the same reply ("change the title and save" works in one message) and before a navigation or reload, which are skipped when the save fails. It refuses when the post is no longer open, is locked by another user, is being saved or is empty. The outcome is shown in the chat ("The draft is saved.", or the error of the editor); when the save fails, the status and date it set are put back, so a later manual save does not publish by accident. The model does not see the outcome in the same reply: it sees the saved status and whether the editor has unsaved changes with the next message. Publishing now also clears a later date set in the editor.

The chat never saves or publishes a post that is not open in the editor, and has no tool to trash or delete posts. The only post it creates outside the editor is a new draft from `create_post`, after the user confirms its card (see below).

## Creating posts

`create_post` creates a new draft of any post type the user can create: post types with an admin screen in the menu (`show_ui` and `show_in_menu`, not attachments) for which the user has the post type's `create_posts` capability, so custom post types are offered without any configuration. Its description lists them with their name, singular and plural label and editor (block or classic), and `post_type` is an enum of those names, so the model matches a request such as "create a new testimonial" to the post type by its labels and asks when several match. It takes a `title` and optionally `content` (paragraphs separated by a blank line, inline HTML only, cleaned with `EditorState::inline_html()`; stored as paragraph blocks for the block editor and as plain paragraphs for the classic editor; left out when the post type does not support the editor) and an `excerpt` (when the post type supports excerpts).

It writes to the database, so it is a `ConfirmableTool`: the call only adds an action card, and `run_confirmed()` checks the capability again and creates the post with `wp_insert_post()` as a **draft** by the current user. It never publishes or schedules. Its result carries a `navigate` UI action to the editor of the new draft; the editor tools then work on it from the user's next message (ACF fields with `edit_fields`, terms, featured image and template with `edit_post`, blocks with `edit_content`). The editor tools need the block editor, so for post types that use the classic editor only the title, content and excerpt are filled. The tool refuses while the current page has unsaved changes (or an editor tool changed the post in the same reply), because opening the draft leaves the page.

## Clearing the cache

`reload_page` reloads the page the user is on (admin screen, editor or front end) with the chat panel kept open; it takes no arguments and opens nothing else. The chat panel reports whether the page has unsaved changes (`unsaved` in the screen context: the post in the block editor is dirty, or ACF fields changed), and the tool refuses to reload while it does, or after an editor tool changed the post in the same reply. The browser checks again right before reloading. A navigation in the same reply wins over the reload.

`clear_cache` clears the WordPress caches. With `scope: "post"` (the given post, or the post being edited or viewed) it runs `clean_post_cache()` right away; the user must be able to edit the post. With `scope: "site"` it flushes the object cache (`wp_cache_flush()`) and deletes expired transients; `also` can add `all_transients` (every transient in the options table, also unexpired ones) and `rewrite_rules` (`flush_rewrite_rules( false )`, without rewriting `.htaccess`). A site-wide clear requires a site administrator with `manage_options` and never runs on the model's call: it adds an action card like an ability that may change the site, and runs after the user confirms it (see below). The result tells the model whether a persistent object cache is in use, because without one only the database transients and rewrite rules have a lasting effect. It does not clear page caches of caching plugins, the host or a CDN.

Built-in tools confirm calls the same way as abilities by implementing `Chat\Tools\Admin\ConfirmableTool`: the card has a `tool` key (the function name) instead of `ability`, and `ChatAgent::resolve_action()` calls the tool's `run_confirmed()` with the input stored in the card, if the tool is still switched on, within an hour and only once. A result with a `ui_action` key hands that action to the browser (the save tools above).

## Abilities of other plugins

Settings > Admin chat > WordPress abilities lists every ability registered with the WordPress Abilities API (except the plugin's own `wp-cortex/*` abilities, which are built-in admin chat tools) with its category and kind. A checked ability becomes an admin chat tool named after the ability (`wpab__<namespace>__<name>`), with the ability's label, description and input schema; its permission callback still decides whether the current user may run it. Abilities whose function name is longer than 64 characters cannot be offered to models.

Abilities annotated as read-only (`meta.annotations.readonly = true`) run when the model calls them. **Every other ability may change the site and never runs on the model's call**: `AbilityTool` validates the input and the permissions, then adds an action card (transcript item `ability_action`, with the ability, its input and `status: pending`) and tells the model to ask the user. The card shows the ability and its arguments with **Run** and **Cancel** buttons (destructive abilities are marked). The ability runs only when the user clicks Run (`POST /wp-cortex/v1/chat/conversations/<id>/actions/<action>`, `ChatAgent::resolve_action()`), with the input stored with the card (never values sent by the browser), if the ability is still allowed, within an hour of the proposal and only once; the assistant then answers with the outcome.

The visitor chat never gets abilities.

## Visitor cart cards

Enable WooCommerce, visitor chat and its **Assistant actions > WooCommerce cart** setting. Each operation is a public tool with the existing per-message limits. An old widget that omits the `cart` parameter receives no cart tools. A compatible widget initially sends an empty list.

| Tool | Input and result |
|---|---|
| `get_cart` | Render the current shopper's items, choices, quantities and totals locally. |
| `get_cart_totals` | Show the breakdown, including unavailable shipping when applicable. |
| `add_to_cart` | A public product `post_id` seen in this turn and the positive integer `quantity` to add. For a supported current product, optional `choices` configure the page and omitting quantity uses the current form quantity. Otherwise require a plain product and explicit quantity. |
| `update_cart_quantity` | An absolute positive integer `quantity` and an optional temporary `line` or choice label `option`. |
| `remove_cart_item` | An optional temporary `line` or choice label `option`. A missing reference opens a local picker. |
| `clear_cart` | Review all lines and explicitly confirm clearing the cart. |
| `edit_cart_item` | New `choices`, optional original `option` or `line`, and either a new whole-line `quantity` or the `split_quantity` to move. Omitting both keeps the quantity. |
| `apply_coupon` | No arguments. A local code input posts to `cart/apply-coupon`. |
| `remove_coupon` | No arguments. Pick an applied coupon locally and confirm `cart/remove-coupon`. |
| `get_shipping_methods` | No arguments. Show current rates including tax and the selected method per package. |
| `select_shipping_method` | No arguments. Choose a live package rate locally and confirm `cart/select-shipping-rate`. |

These five operations require `cart_version` 2 and their respective edit, coupon or shipping switch. Coupon attempts are limited to five per minute per loaded widget. The store's response supplies the discount, totals and any error. The browser keeps the code, error, destination and rate references out of chat history. A free pickup label can come from the indexed cart page when the package and rate match.

An edit requires a matching public product with public ThemeComplete options, page navigation and a classic cart. The widget validates the signed same-origin link, product, hidden edit key, quantity and preselected values. It supports select and radio changes. It submits one native edit after confirmation and checks the resulting line, including options, subtotal and unrelated quantities. Unsupported forms require manual review. A split requires add and quantity tools. Combining with an existing configuration requires add and removal tools. Both flows first add the replacement units, then offer a separate confirmed reduction or removal. An unchanged cart after a failed second write can be reviewed and corrected. No automatic rollback or retry runs.

With the same widget version, `go_to_page` accepts a `destination` of `cart` or `checkout` on explicit request. WooCommerce supplies page IDs. The public index supplies URLs. Both the checkout ID and the checkout destination yield a `checkout_review` card. The shopper confirms navigation after reviewing the current items, discount, shipping and taxes. There is no order or payment tool.

The message endpoint only returns a proposal in `cart_action`. The widget maps temporary references to keys in memory. For updates and removals, a short option label from the request takes precedence over a line number. The browser checks visible choice labels and swatch codes. Only a unique match within a cart containing one product ID can open a confirmation directly. Mixed products, ambiguous labels and missing matches open the picker.

For follow-ups on the same page the widget inserts a plain assistant status after the corresponding visitor message in the outgoing history. The status stays in memory and conveys no executable action, item details or credentials. It cannot authorize a change. A new turn, reset or navigation discards the card. Proposals expire after five minutes. The widget checks the cart again before submitting, verifies the resulting quantities, and reads back after an uncertain response without replaying a write. Concurrent external changes between the check and submission remain possible. A new turn uses current tool settings. Reload existing pages after disabling the feature to discard previously issued proposals.

## Product page tools

The widget advertises `product_form` version 1 alongside cart support. The current product must be in the public index. The server checks the current field policy for variations and ThemeComplete with each proposal. It sends only allowed operations to the browser. The model supplies requested labels, never form names, selectors, prices or submission values. Page reads and selections use the same transient card as cart tools. Only the browser sees the live list and the price. The shopper can choose manually if the model cannot express a selection.

| Tool | Behavior |
|---|---|
| `get_product_options` | Display current selections and visible choices. Optional `group` filters by label. An asterisk marks a required group. |
| `select_product_options` | Apply up to twelve `choices` in dependency order and optionally set `quantity`. Confirm page changes first if configured. |
| `set_product_quantity` | Set a positive whole `quantity` within form limits. Leaves the cart alone. |
| `get_product_price` | Display the current unit price, known surcharge, tax basis and subtotal before shipping. |
| `check_availability` | Check the current selection and quantity against the product and form. |

Native attributes resolve through WooCommerce. ThemeComplete forms use enabled select, radio and checkbox groups with supported fixed prices. For a checkbox group the labels specify the desired set. A configured add rechecks the form, store price and cart before a single Store API submission. ThemeComplete receives form-encoded fields from active controls. Variation forms use the resolved variation and its attributes. A changed or uncertain result requires review. Mixed variation and add-on forms, multiple active forms for the product, unsupported controls and missing totals require the native store.

## Rules for visitor tools

The visitor chat is open to anyone, so its tools must keep the plugin's guarantees:

- Read site data only through `$context->search()` (the public index) or data that is already public on the site. Never read drafts, private posts, users, orders, stored conversations or other visitors' data.
- Never let the visitor trigger privileged actions. Treat every argument as untrusted input written by the visitor.
- Only navigate to pages of the public index (`get_public_document()`).
- Keep responses small: they are sent to the model on every step.

The registry refuses abilities (`wpab__*`) and the plugin's admin tools in the visitor chat. A tool that throws an exception is left out (while being described) or answers with a generic error (while running), so a broken tool does not break the chat. Misconfigured tools are reported with `_doing_it_wrong()` (visible with `WP_DEBUG`).
