<?php
/**
 * WooCommerce integration checks. Run on a disposable site only.
 *
 * @package WPCortex
 */

use WPCortex\Abilities\Abilities;
use WPCortex\Chat\ChatAgent;
use WPCortex\Chat\DocumentPreview;
use WPCortex\Chat\PublicChatAgent;
use WPCortex\Chat\Tools\Public\AddToCart;
use WPCortex\Chat\Tools\Public\ApplyCoupon;
use WPCortex\Chat\Tools\Public\ClearCart;
use WPCortex\Chat\Tools\Public\EditCartItem;
use WPCortex\Chat\Tools\Public\GetPage;
use WPCortex\Chat\Tools\Public\GetShippingMethods;
use WPCortex\Chat\Tools\Public\GoToPage;
use WPCortex\Chat\Tools\Public\PublicContext;
use WPCortex\Chat\Tools\Public\RemoveCoupon;
use WPCortex\Chat\Tools\Public\SearchSite;
use WPCortex\Chat\Tools\Public\SelectShippingMethod;
use WPCortex\Chat\Tools\Public\SelectProductOptions;
use WPCortex\Chat\Tools\Public\UpdateCartQuantity;
use WPCortex\Chat\Tools\ToolRegistry;
use WPCortex\Indexing\Indexer;
use WPCortex\Indexing\PostSync;
use WPCortex\Knowledge\Evidence;
use WPCortex\Search\SearchService;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'WP_CORTEX_DISPOSABLE' ) || 'http://cortex.invalid' !== home_url() || ! function_exists( 'wc_get_product' ) ) {
	throw new RuntimeException( 'Use the disposable WooCommerce site in scripts/TESTING.md.' );
}

$check = static function ( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	WP_CLI::log( 'PASS ' . $label );
};

$settings = array(
	'admin_post_types'   => array( 'product', 'attachment', 'page' ),
	'public_post_types'  => array( 'product' ),
	'auto_sync'          => true,
	'embeddings_enabled' => false,
);
update_option( Settings::OPTION, $settings );
update_option( 'woocommerce_enable_reviews', 'yes' );
update_option( 'woocommerce_enable_review_rating', 'yes' );
$sync = new PostSync();
$sync->register();

$sku     = 'CORTEX-' . wp_rand();
$product = new WC_Product_Simple();
$product->set_name( 'Conference chair' );
$product->set_sku( $sku );
$product->set_length( '60' );
$product->set_width( '55' );
$product->set_regular_price( '90' );
$product->set_sale_price( '75' );
$product->set_reviews_allowed( true );
$product->set_status( 'publish' );
$id    = $product->save();
$media = wp_insert_attachment( array( 'post_title' => $sku, 'post_status' => 'inherit' ) );

$comment = array(
	'comment_post_ID'      => $id,
	'comment_type'         => 'comment',
	'comment_approved'     => 1,
	'comment_author'       => 'CortexReviewer',
	'comment_author_email' => 'private@example.org',
	'comment_content'      => 'LegacyReviewText',
);
$legacy  = wp_insert_comment( $comment );
add_comment_meta( $legacy, 'rating', 5 );
$comment['comment_type']    = 'review';
$comment['comment_content'] = 'ApprovedReviewText &lt;50 cm AfterComparison <40 cm LiteralComparison';
$approved                   = wp_insert_comment( $comment );
add_comment_meta( $approved, 'rating', 3 );
wp_insert_comment( array_merge( $comment, array( 'comment_content' => 'PrivateReviewText', 'comment_approved' => 0 ) ) );
wp_insert_comment( array_merge( $comment, array( 'comment_content' => 'UnrelatedComment', 'comment_type' => 'woodiscuz' ) ) );
wp_insert_comment( array_merge( $comment, array( 'comment_content' => 'ReplyText', 'comment_parent' => $approved ) ) );

$admin  = SearchService::for_scope( 'admin' );
$public = SearchService::for_scope( 'public' );
$result = ( new Indexer() )->index_posts( array( $id, $media ) );
$check( ! $result['failed'], 'Index product and media' );
$check( $id === $admin->search( strtolower( $sku ), array( 'limit' => 1 ) )[0]['id'], 'Exact SKU outranks an identically named attachment' );
$check( $media === $admin->search( $sku, array( 'post_types' => array( 'attachment' ) ) )[0]['id'], 'SKU respects type filters' );
$check( $id === $public->search( $sku )[0]['id'], 'Public SKU match' );
$data = wp_json_encode( $admin->get_document( $id ) );
foreach ( array( 'LegacyReviewText', 'ApprovedReviewText', 'CortexReviewer' ) as $text ) {
	$check( str_contains( $data, $text ), 'Admin contains ' . $text );
}
foreach ( array( 'PrivateReviewText', 'UnrelatedComment', 'ReplyText', 'private@example.org' ) as $text ) {
	$check( ! str_contains( $data, $text ), 'Exclude ' . $text );
}
$fields = array_column( $public->get_document( $id )['fields'], 'value', 'name' );
$check( '2' === $fields['review_count'] && '4' === $fields['average_rating'] && '75' === $fields['price'], 'Public aggregates and active sale' );
$check( str_contains( $fields['dimensions'], '60 × 55' ) && $admin->search( 'AfterComparison' ) && $admin->search( 'LiteralComparison' ), 'Decode dimensions and preserve review text after a comparison' );
$check( ! $public->search( 'LegacyReviewText' ) && ! $public->search( 'CortexReviewer' ), 'Review text and author private by default' );

$visitor = new PublicContext( 0, 0, '', '' );
$visitor->behavior['stock'] = true;
$matches = ( new SearchSite() )->execute( array( 'query' => $sku, 'recommend' => true ), $visitor );
$check( array( $id ) === array_column( $matches['results'], 'id' ), 'Recommendation search respects the actual public WooCommerce stock field' );
( new GetPage() )->execute( array( 'post_id' => $id ), $visitor );
$case = array(
	'kind'     => 'turn',
	'question' => 'Any reviews?',
	'answer'   => 'No reviews.',
	'signals'  => array( 'absence' ),
	'local'    => 'behavior',
	'trace'    => $visitor->trace(),
);
$evidence = new Evidence( 'changed' );
$detail = $evidence->exchange( $case, true );
$check( 'scope' === $detail['diagnostics'][ $id ] && ! str_contains( wp_json_encode( $detail ), 'LegacyReviewText' ), 'Diagnose private reviews without reading their text into a finding' );
$check( in_array( true, array_column( $detail['sources'], 'read' ), true ) && str_contains( wp_json_encode( $detail ), 'review_count: 2' ), 'Verify the actual get_page delivery of a review count' );
$check( ! isset( $evidence->exchange( $case, false )['diagnostics'] ), 'Keep admin field presence local' );

// Cart tools propose one ephemeral action. WP-CLI has no shopper session.
$cart_tools = array( 'get_cart', 'get_cart_totals', 'add_to_cart', 'update_cart_quantity', 'remove_cart_item', 'clear_cart' );
$context    = new PublicContext( 0, $id, '', '', array() );
$add        = new AddToCart();
$check( ! array_diff( $cart_tools, array_keys( PublicChatAgent::tool_catalog() ) ), 'List all cart tools in settings' );
$check( ! $add->is_available( $context ), 'Cart support starts off' );
$shopping = array_merge( $settings, array( 'public_chat_enabled' => true, 'public_chat_cart' => true ) );
update_option( Settings::OPTION, $shopping );
$check( ! $add->is_available( new PublicContext( 0, $id, '', '' ) ), 'Older widgets cannot receive cart tools' );
$check( $add->is_available( $context ), 'Cart tools work without a conversation log' );
$preview = ToolRegistry::build( $context, array( $add, new ClearCart() ), true );
$check( $preview->has( 'search_site' ) && $preview->has( 'get_page' ) && ! $preview->has( 'add_to_cart' ) && ! $preview->has( 'clear_cart' ), 'Knowledge previews exclude enabled shopping actions' );
$unseen = new PublicContext( 0, 0, '', '', array() );
$input  = array( 'post_id' => $id, 'quantity' => 2, 'price' => 0, 'key' => 'forged' );
$check( isset( $add->execute( $input, $unseen )['error'] ), 'Refuse unseen products' );
$check( isset( $add->execute( array( 'post_id' => $id, 'quantity' => 0 ), $context )['error'] ), 'Never interpret zero as removal' );
$add->execute( $input, $context );
$check( isset( ( new ClearCart() )->execute( array(), $context )['error'] ), 'Reject a second action in the same turn' );
$check( array( 'name' => 'add_to_cart', 'quantity' => 2, 'id' => $id ) === $context->cart_action() && ! $context->items(), 'No prices, keys or actions in the transcript' );
$lines  = array( array( 'id' => $id, 'quantity' => 2 ) );
$change = new UpdateCartQuantity();
$turn   = new PublicContext( 0, 0, '', '', $lines );
$change->execute( array( 'line' => 1, 'quantity' => 4 ), $turn );
$check( 1 === $turn->cart_action()['line'], 'Resolve a public cart reference' );
$turn = new PublicContext( 0, 0, '', '', $lines );
$change->execute( array( 'line' => 1, 'option' => 'Black', 'quantity' => 3 ), $turn );
$check( array( 'name' => 'update_cart_quantity', 'quantity' => 3, 'option' => 'Black' ) === $turn->cart_action() && ! $turn->items(), 'Match the option locally instead of guessing a line' );
$turn = new PublicContext( 0, 0, '', '', $lines );
$change->execute( array( 'line' => 1, 'option' => '<img>', 'quantity' => 3 ), $turn );
$check( array( 'name' => 'update_cart_quantity', 'quantity' => 3 ) === $turn->cart_action(), 'Invalid options fall back to the picker' );
$shopping['chat_tools'] = array( 'public' => array( 'off' => array( 'get_cart', 'clear_cart' ) ) );
update_option( Settings::OPTION, $shopping );
$turn = new PublicContext( 0, 0, '', '', $lines );
$change->execute( array( 'line' => 1, 'quantity' => 4 ), $turn );
$check( ! isset( $turn->cart_action()['line'] ) && ! ToolRegistry::build( $turn, array( new ClearCart() ) )->has( 'clear_cart' ), 'Honor disabled cart tools and fall back to a local picker' );

// Current product controls require a separate opt-in, client support and current public policy.
$form_tools = array( 'get_product_options', 'select_product_options', 'set_product_quantity', 'get_product_price', 'check_availability' );
$check( ! array_diff( $form_tools, array_keys( PublicChatAgent::tool_catalog() ) ), 'List all product tools without a current product' );
$select = new SelectProductOptions();
$form   = new PublicContext( 0, $id, '', '', array(), true );
$check( ! $select->is_available( $form ), 'Cart assistance alone never enables form changes' );
$shopping['public_chat_product'] = true;
update_option( Settings::OPTION, $shopping );
$check( ! $select->is_available( $context ) && ! $select->is_available( new PublicContext( 0, 0, '', '', array(), true ) ), 'Reject older widgets and missing public products' );
$check( isset( $select->execute( array( 'choices' => array( '<form>' ) ), $form )['error'] ), 'Reject markup in product choices' );
$check( isset( $select->execute( array( 'choices' => array_fill( 0, 13, 'Red' ) ), $form )['error'] ), 'Bound choice count' );
$select->execute( array( 'choices' => array( 'Blue' ), 'quantity' => 2, 'url' => 'forged' ), $form );
$action = $form->cart_action();
$check( $id === $action['id'] && ! $action['form']['extras'] && ! $action['form']['variations'] && ! isset( $action['url'] ) && ! $form->items(), 'Default-private form groups and no action in history' );
$shopping['field_scopes']                = array( 'themecomplete:options' => 'public', 'woocommerce:variations' => 'both' );
$shopping['public_chat_product_confirm'] = true;
update_option( Settings::OPTION, $shopping );
$form = new PublicContext( 0, $id, '', '', array(), true );
$add->execute( array( 'post_id' => $id, 'choices' => array( 'Urban', 'U1' ), 'price' => 1 ), $form );
$action = $form->cart_action();
$check( $action['form']['extras'] && $action['form']['variations'] && $action['form']['confirm'] && ! isset( $action['price'] ) && ! isset( $action['quantity'] ), 'Configured add uses the live quantity and price' );
$shopping['field_scopes'] = array();
$shopping['chat_tools']   = array( 'public' => array( 'off' => array( 'select_product_options', 'set_product_quantity' ) ) );
update_option( Settings::OPTION, $shopping );
$form = new PublicContext( 0, $id, '', '', array(), true );
$check( isset( $add->execute( array( 'post_id' => $id, 'choices' => array( 'Blue' ) ), $form )['error'] ), 'Add cannot bypass disabled option changes' );
$add->execute( array( 'post_id' => $id ), $form );
$permissions = $form->cart_action()['form'];
$check( ! $permissions['extras'] && ! $permissions['variations'] && ! $permissions['quantity'], 'Revoke form permissions without a resync' );

// Advanced cards use only the current widget and never accept store credentials or rate IDs.
$advanced = array( new ApplyCoupon(), new RemoveCoupon(), new GetShippingMethods(), new SelectShippingMethod(), new EditCartItem() );
$client   = static fn() => new PublicContext( 0, $id, '', '', array(), true, true );
foreach ( $advanced as $tool ) {
	$check( ! $tool->is_available( $client() ), $tool->name() . ' starts off' );
}
$shopping['public_chat_navigation'] = true;
$shopping['public_chat_shipping']   = true;
$shopping['public_chat_coupons']    = true;
$shopping['public_chat_edit']       = true;
$shopping['chat_tools']             = array();
update_option( Settings::OPTION, $shopping );
update_option( 'woocommerce_enable_coupons', 'no' );
$check( ! ( new ApplyCoupon() )->is_available( $client() ) && ! ( new RemoveCoupon() )->is_available( $client() ), 'Respect disabled store coupons' );
$edit = new EditCartItem();
$check( ! $edit->is_available( $client() ), 'Do not edit private choices' );
update_option( 'woocommerce_enable_coupons', 'yes' );
$shopping['field_scopes'] = array( 'themecomplete:options' => 'both' );
update_option( Settings::OPTION, $shopping );
foreach ( $advanced as $tool ) {
	$turn = $client();
	$check( $tool->is_available( $turn ) && ! $tool->is_available( $form ), $tool->name() . ' requires widget version 2' );
	if ( $tool instanceof EditCartItem ) {
		continue;
	}
	$tool->execute( array( 'code' => 'SECRET', 'rate_id' => 'forged', 'package_id' => 2, 'url' => 'forged' ), $turn );
	$check( null === $tool->parameters( $turn ) && array( 'name' => $tool->name() ) === $turn->cart_action() && ! $turn->items(), $tool->name() . ' takes no model input' );
}
$turn = $client();
$args = array( 'option' => 'F5', 'choices' => array( 'Urban', 'U1' ), 'split_quantity' => 2, 'key' => 'forged', 'url' => 'forged' );
$check( isset( $edit->execute( $args + array( 'quantity' => 4 ), $turn )['error'] ), 'Reject conflicting split quantities' );
$edit->execute( $args, $turn );
$action = $turn->cart_action();
$check( $action['split'] && 2 === $action['quantity'] && 'F5' === $action['option'] && $id === $action['id'] && ! isset( $action['key'] ) && ! isset( $action['url'] ), 'Propose a split without native keys or links' );
$shopping['chat_tools'] = array( 'public' => array( 'off' => array( 'add_to_cart' ) ) );
update_option( Settings::OPTION, $shopping );
$check( isset( $edit->execute( $args, $client() )['error'] ), 'Splitting requires addition permission' );
$go       = new GoToPage();
$checkout = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Fixture checkout' ) );
update_option( 'woocommerce_checkout_page_id', $checkout );
$check( isset( $go->execute( array( 'destination' => 'checkout' ), $client() )['error'] ), 'Never navigate to unindexed checkout' );
$shopping['public_post_types'][] = 'page';
update_option( Settings::OPTION, $shopping );
( new Indexer() )->index_posts( array( $checkout ) );
foreach ( array( array( 'destination' => 'checkout' ), array( 'post_id' => $checkout ) ) as $target ) {
	$turn = $client();
	$go->execute( $target, $turn );
	$check( array( 'name' => 'checkout_review', 'checkout' => get_permalink( $checkout ) ) === $turn->cart_action() && ! $turn->items(), 'Require checkout review for both navigation paths' );
}

update_option( Settings::OPTION, $settings );

$settings['field_scopes'] = array(
	'woocommerce:review' => 'both',
	'woocommerce:sku'    => 'admin',
);
update_option( Settings::OPTION, $settings );
( new Indexer() )->index_posts( array( $id ) );
$check( ! in_array( true, array_column( $evidence->exchange( $case, true )['sources'], 'read' ), true ), 'Changed payload cannot prove a historical page read' );
$check( ! $public->search( $sku ) && ! $public->search( 'CortexReviewer' ) && $public->search( 'LegacyReviewText' ), 'Independent SKU, text and reviewer scopes' );
$sync->flush();
delete_option( PostSync::QUEUE_OPTION );
wp_set_comment_status( $legacy, 'hold' );
$sync->flush();
$check( isset( get_option( PostSync::QUEUE_OPTION )[ $id ] ), 'Moderation queues the product' );
$sync->process_queue();
$check( ! $public->search( 'LegacyReviewText' ), 'Moderated review removed by the worker' );
$product->set_sale_price( '' );
$product->set_regular_price( '' );
$product->save();
$cast_empty = static fn( $price ) => '' === $price ? 0 : $price;
add_filter( 'woocommerce_product_get_price', $cast_empty );
( new Indexer() )->index_posts( array( $id ) );
remove_filter( 'woocommerce_product_get_price', $cast_empty );
$check( ! in_array( 'price', array_column( $public->get_document( $id )['fields'], 'name' ), true ), 'Missing price does not become free' );
$product->set_regular_price( '0' );
$product->save();
$sync->flush();
$sync->process_queue();
$fields = array_column( $public->get_document( $id )['fields'], 'value', 'name' );
$check( '0' === $fields['price'], 'Sync preserves a genuine zero price' );

foreach ( array( 'search', 'catalog' ) as $visibility ) {
	$product->set_catalog_visibility( $visibility );
	$product->save();
	( new Indexer() )->index_posts( array( $id ) );
	$check( null !== $public->get_document( $id ), 'Available to guests with visibility ' . $visibility );
}
add_filter( 'woocommerce_product_is_visible', '__return_false' );
$check( null === $public->get_document( $id ), 'Respect a visibility veto' );
remove_filter( 'woocommerce_product_is_visible', '__return_false' );
update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
$product->set_stock_status( 'outofstock' );
$product->save();
$check( null === $public->get_document( $id ), 'Hide unavailable products when the shop requires it' );
update_option( 'woocommerce_hide_out_of_stock_items', 'no' );
( new Indexer() )->index_posts( array( $id ) );
$search = new SearchSite();
$direct = $search->execute( array( 'query' => 'Conference' ), $visitor );
$recommended = $search->execute( array( 'query' => 'Conference', 'recommend' => true ), $visitor );
$check( in_array( $id, array_column( $direct['results'], 'id' ), true ) && ! $recommended['results'], 'A visible out-of-stock product remains available for direct lookup only' );
$product->set_catalog_visibility( 'hidden' );
$product->save();
$check( null === $public->get_document( $id ) && $admin->get_document( $id ), 'Hidden product blocked before the next sync' );

update_option( Settings::OPTION, $shopping );
$check( isset( $add->execute( $input, new PublicContext( 0, $id, '', '', array() ) )['error'] ), 'Hidden products cannot be added through chat' );
update_option( Settings::OPTION, $settings );

$parent = new WC_Product_Variable();
$parent->set_name( 'Adjustable chair' );
$parent->set_status( 'publish' );
$parent_id = $parent->save();
$child     = new WC_Product_Variation();
$child->set_parent_id( $parent_id );
$variation_sku = 'VAR-' . wp_rand();
$child->set_sku( $variation_sku );
$attachment = wp_insert_attachment( array( 'post_title' => $variation_sku, 'post_status' => 'inherit' ) );
$child->set_regular_price( '120' );
$child->set_status( 'publish' );
$child->save();
WC_Product_Variable::sync( $parent_id );
( new Indexer() )->index_posts( array( $parent_id, $attachment ) );
$check( $parent_id === $admin->search( $variation_sku )[0]['id'] && ! $public->search( $variation_sku ), 'Exact variation SKU prioritizes the parent only in the selected index' );
$settings['field_scopes']['woocommerce:variations'] = 'both';
update_option( Settings::OPTION, $settings );
( new Indexer() )->index_posts( array( $parent_id ) );
$check( $parent_id === $public->search( $variation_sku )[0]['id'], 'Variation scope includes its SKU' );
$check( in_array( 'variations', array_column( $admin->get_document( $parent_id )['fields'], 'name' ), true ), 'Variation indexed with parent' );
$sync->flush();
delete_option( PostSync::QUEUE_OPTION );
$child->set_stock_status( 'outofstock' );
$child->save();
$sync->flush();
$check( isset( get_option( PostSync::QUEUE_OPTION )[ $parent_id ] ), 'Variation stock change queues parent' );

$product->set_name( 'Radna stolica' );
$product->set_description( 'Fits under a desk. Keyword in the body only: sto.' );
$product->set_catalog_visibility( 'visible' );
$product->set_stock_status( 'instock' );
$product->save();
$page = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Sto', 'post_status' => 'publish' ) );
( new Indexer() )->index_posts( array( $id, $page ) );
$check( $page === $admin->search( 'sto', array( 'limit' => 1 ) )[0]['id'], 'A substring of a product title cannot outrank an exact page' );

if ( ! defined( 'YITH_YWQA_SLUG' ) ) {
	define( 'YITH_YWQA_SLUG', 'test' );
	register_post_type( 'question_answer' );
}
$discussion = static function ( string $type, int $parent, string $text ) use ( $id ): int {
	return wp_insert_post(
		array(
			'post_type'    => 'question_answer',
			'post_status'  => 'publish',
			'post_parent'  => $parent,
			'post_content' => $text,
			'meta_input'   => array( '_ywqa_type' => $type, '_ywqa_product_id' => $id ),
		)
	);
};
$question = $discussion( 'question', $id, 'QuestionText' );
$discussion( 'answer', $question, 'AnswerText' );
( new Indexer() )->index_posts( array( $id ) );
$check( $admin->search( 'AnswerText' ) && ! $public->search( 'AnswerText' ), 'Published discussions private by default' );
$sync->flush();
delete_option( PostSync::QUEUE_OPTION );
wp_update_post( array( 'ID' => $question, 'post_parent' => $parent_id ) );
$sync->flush();
$queue = get_option( PostSync::QUEUE_OPTION );
$check( isset( $queue[ $id ], $queue[ $parent_id ] ), 'Moving a question queues both products' );
$sync->process_queue();
$hits = $admin->search( 'AnswerText' );
$check( 1 === count( $hits ) && $parent_id === $hits[0]['id'], 'Answer follows the question despite a stale product ID' );
wp_update_post( array( 'ID' => $question, 'post_status' => 'draft' ) );
( new Indexer() )->index_posts( array( $parent_id ) );
$check( ! $admin->search( 'AnswerText' ), 'No answer under an unpublished question' );

if ( ! function_exists( 'THEMECOMPLETE_EPO' ) ) {
	/**
	 * Fixture with a disabled field before the controlling material selector.
	 */
	function THEMECOMPLETE_EPO() {
		return new class() {
			/** No per-product overrides. */
			public function set_tm_meta( $id ) {}

			/** Return the same section structure as the plugin. */
			public function get_product_tm_epos( $id, $prefix, $no_cache, $no_disabled ) {
				$rule = array( 'element' => 1, 'operator' => 'is', 'section' => 's', 'value' => 'internal%26code' );
				$elements = array(
					array( 'enabled' => false ),
					array( 'enabled' => true, 'type' => 'select', 'options' => array( 'internal&amp;code_0' => 'Urban' ) ),
					array(
						'enabled'          => true,
						'type'             => 'radio',
						'label'            => 'Swatches',
						'logic'            => true,
						'logicrules'       => wp_json_encode( array( 'toggle' => 'show', 'rules' => array( array( $rule ) ) ) ),
						'options'          => array( 'a_0' => str_repeat( 'Blue ', 55 ) . 'Navy', 'b_1' => 'Green', 'c_2' => 'Tan' ),
						'rules'            => array( 'a_0' => array( '15000' ), 'b_1' => array( '5' ), 'c_2' => array( '1500.50' ) ),
						'price_rules'      => array( 'a_0' => array( '15000' ), 'b_1' => array( '5' ), 'c_2' => array( wc_format_localized_price( '1500.50' ) ) ),
						'price_rules_type' => array( 'b_1' => array( 'percent' ) ),
					),
				);
				$section = array( 'sections_uniqid' => 's', 'elements' => $no_disabled ? array_slice( $elements, 1 ) : $elements );
				$form    = array( 'sections' => array( $section ) );
				return array( 'global' => array( array( $form ) ) );
			}
		};
	}

	register_post_type( 'tm_template_cp' );
	$template = wp_insert_post( array( 'post_type' => 'tm_template_cp', 'post_title' => 'Fabric', 'post_status' => 'publish' ) );
	$sync->flush();
	delete_option( PostSync::QUEUE_OPTION );
	wp_update_post( array( 'ID' => $template, 'post_title' => 'Updated fabric' ) );
	$sync->flush();
	$queue = get_option( PostSync::QUEUE_OPTION );
	$check( isset( $queue[ $id ], $queue[ $parent_id ] ), 'A shared template edit queues products even when the template itself is not indexed' );

	update_option( 'woocommerce_currency', 'RSD' );
	update_option( 'woocommerce_price_decimal_sep', ',' );
	( new Indexer() )->index_posts( array( $id ) );
	$check( $admin->search( 'Swatches' ) && ! $public->search( 'Swatches' ), 'Swatches private by default' );
	$settings['field_scopes']['themecomplete:options'] = 'both';
	update_option( Settings::OPTION, $settings );
	for ( $i = 0; $i < 45; ++$i ) {
		wp_insert_comment( array_merge( $comment, array( 'comment_content' => 'AdditionalReview' . $i ) ) );
	}
	( new Indexer() )->index_posts( array( $id ) );
	$args    = array( 'post_id' => $id );
	$visitor = ( new GetPage() )->execute( $args, new PublicContext( 0, 0, '', '' ) );
	$manager = ( new Abilities() )->get_document( $args );
	foreach ( array( 'visitor' => $visitor, 'admin' => $manager ) as $scope => $preview ) {
		$values = array_column( $preview['fields'], 'value', 'name' );
		$counts = array_count_values( array_column( $preview['fields'], 'name' ) );
		$check( str_contains( $values['options'], 'Urban → Swatches' ) && str_contains( $values['options'], '+15000 RSD' ), $scope . ' resolves internal values and preserves the full surcharge' );
		$check( '1500,50' === wc_format_localized_price( '1500.50' ) && str_contains( $values['options'], 'Tan (+1500.5 RSD)' ), $scope . ' preserves a fixed surcharge with a decimal comma' );
		$check( str_contains( $values['options'], 'Green (price depends on configuration)' ), $scope . ' distinguishes dynamic charges' );
		$check( $preview['truncated'] && 10 === $counts['review'] && '46' === $values['review_count'] && strlen( wp_json_encode( $preview ) ) <= ChatAgent::MAX_PAYLOAD_CHARS, $scope . ' bounds repeated fields and retains totals' );
	}
	$check( $public->search( 'AdditionalReview44' ) && ! str_contains( wp_json_encode( $visitor ), 'CortexReviewer' ), 'Full review index remains searchable without disclosing names' );

	// Fill the response budget with choices that would otherwise displace the description.
	$doc           = $public->get_document( $id );
	$doc['chunks'] = array( array( 'heading' => 'Details', 'content' => str_repeat( 'Description ', 95 ) ) );
	$choice        = array( 'source' => 'themecomplete', 'name' => 'options', 'value' => str_repeat( 'Blue ', 95 ) . '(+1500.5 RSD)' );
	$doc['fields'] = array_merge( array_fill( 0, 30, $choice ), $doc['fields'] );
	foreach ( array( 'visitor' => true, 'admin' => false ) as $scope => $public_view ) {
		$preview = DocumentPreview::build( $doc, array(), $public_view );
		$text    = $preview['content'][0][ $public_view ? 'text' : 'content' ] ?? '';
		$check( $preview['truncated'] && $doc['chunks'][0]['content'] === $text && in_array( 'price', array_column( $preview['fields'], 'name' ), true ) && strlen( wp_json_encode( $preview ) ) <= ChatAgent::MAX_PAYLOAD_CHARS, $scope . ' retains price and first description chunk ahead of optional fields' );
	}

	// Store prices without tax and display them with a 20% tax.
	update_option( 'woocommerce_calc_taxes', 'yes' );
	update_option( 'woocommerce_prices_include_tax', 'no' );
	update_option( 'woocommerce_tax_display_shop', 'incl' );
	WC_Tax::_insert_tax_rate(
		array(
			'tax_rate'          => '20.0000',
			'tax_rate_name'     => 'VAT',
			'tax_rate_priority' => 1,
			'tax_rate_class'    => '',
		)
	);
	$product->set_regular_price( '100' );
	$product->save();
	( new Indexer() )->index_posts( array( $id ) );
	$fields = array_column( $public->get_document( $id )['fields'], 'value', 'name' );
	$check( '120' === $fields['price'] && str_contains( $fields['options'], '+18000 RSD' ), 'Use the same tax display for product and choices' );
}
