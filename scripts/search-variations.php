<?php
/**
 * Build or query a large variable product on a disposable, offline test installation.
 *
 * @package WPCortex
 */

use WPCortex\Indexing\Indexer;
use WPCortex\Search\Relevance;
use WPCortex\Search\Rules;
use WPCortex\Settings;
use WPCortex\Storage\Storage;

defined( 'ABSPATH' ) || exit;

if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'WP_CORTEX_DISPOSABLE' ) || 'http://cortex.invalid' !== home_url() || ! class_exists( 'WooCommerce' ) ) {
	throw new RuntimeException( 'Use a disposable offline WooCommerce site.' );
}
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline', 'Offline test' ) );
$step = getenv( 'CORTEX_VARIATION_STEP' );
if ( 'seed' === $step ) {
	foreach ( Storage::SCOPES as $scope ) {
		Storage::delete_db( $scope );
	}
	update_option(
		Settings::OPTION,
		array(
			'public_post_types'  => array( 'product' ),
			'admin_post_types'   => array(),
			'embeddings_enabled' => false,
			'auto_sync'          => false,
			'field_scopes'       => array( 'woocommerce:variations' => 'public' ),
		)
	);
	$product = new WC_Product_Variable();
	$product->set_name( 'Uniforma' );
	$product->set_status( 'publish' );
	$axes = array();
	foreach ( array( 'Color' => 16, 'Size' => 16, 'Finish' => 300 ) as $name => $count ) {
		$axis = new WC_Product_Attribute();
		$axis->set_name( $name );
		$axis->set_visible( true );
		$axis->set_variation( true );
		$axis->set_options( array_map( static fn( $i ) => $name . $i, range( 1, $count ) ) );
		$axes[] = $axis;
	}
	$product->set_attributes( $axes );
	$id = $product->save();
	foreach ( $axes[2]->get_options() as $finish ) {
		$child = new WC_Product_Variation();
		$child->set_parent_id( $id );
		$child->set_status( 'publish' );
		$child->set_regular_price( '12' );
		$child->set_attributes( array( 'color' => '', 'size' => '', 'finish' => $finish ) );
		$child->save();
	}
	WC_Product_Variable::sync( $product );
	echo "Seeded $id\n";
	return;
}
$ids = get_posts( array( 'post_type' => 'product', 'fields' => 'ids', 'numberposts' => -1 ) );
if ( 1 !== count( $ids ) ) {
	throw new RuntimeException( 'Expected only the scale fixture.' );
}
$start = microtime( true );
if ( 'index' === $step ) {
	$stats = ( new Indexer() )->index_posts( $ids, null, true );
	if ( $stats['failed'] || $stats['tokens'] || 1 !== $stats['indexed'] ) {
		throw new RuntimeException( wp_json_encode( $stats ) );
	}
} elseif ( 'query' === $step ) {
	foreach ( array( 'uniforma color7', 'uniforma color7 size16 finish300', 'uniforma color17', 'uniforma color7 color8' ) as $i => $phrase ) {
		$hits = array_column( Relevance::search( $phrase, Rules::current() ), 'id' );
		if ( $hits !== ( $i < 2 ? $ids : array() ) ) {
			throw new RuntimeException( $phrase );
		}
	}
} else {
	throw new RuntimeException( 'Select seed, index or query.' );
}
printf( "%s passed in %.3f s, peak %.1f MiB, PHP limit %s\n", $step, microtime( true ) - $start, memory_get_peak_usage( true ) / MB_IN_BYTES, ini_get( 'memory_limit' ) );
