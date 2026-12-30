<?php
/**
 * Synthetic search checks on disposable WordPress with WooCommerce.
 *
 * @package WPCortex
 */

use WPCortex\Indexing\Indexer;
use WPCortex\Indexing\IndexRun;
use WPCortex\Search\Normalizer;
use WPCortex\Search\Optimization;
use WPCortex\Search\Relevance;
use WPCortex\Search\Rules;
use WPCortex\Search\SearchIndex;
use WPCortex\Search\Signals;
use WPCortex\Search\SiteSearch;
use WPCortex\Settings;
use WPCortex\Storage\Database;
use WPCortex\Storage\Storage;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'WP_CORTEX_DISPOSABLE' ) || 'http://cortex.invalid' !== home_url() || ! class_exists( 'WooCommerce' ) ) {
	throw new RuntimeException( 'Use disposable WP-CLI with WooCommerce at http://cortex.invalid.' );
}

$check = static function ( $condition, string $name ) {
	if ( ! $condition ) {
		throw new RuntimeException( $name );
	}
	WP_CLI::log( 'PASS ' . $name );
};
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline', 'Offline test' ) );
delete_option( Rules::OPTION );
delete_option( Rules::EDITOR );
delete_option( IndexRun::OPTION );
delete_option( 'wp_cortex_search_stats' );
foreach ( Storage::SCOPES as $scope ) {
	Storage::delete_db( $scope );
}
$settings = array(
	'public_post_types'  => array( 'product', 'page' ),
	'admin_post_types'   => array( 'product', 'page' ),
	'embeddings_enabled' => false,
	'auto_sync'          => false,
	'field_scopes'       => array( 'woocommerce:sku' => 'both', 'woocommerce:variations' => 'public', 'woocommerce:attributes' => 'public', 'woocommerce:featured' => 'public', 'woocommerce:popularity' => 'public' ),
);
update_option( Settings::OPTION, $settings );
$make = static function ( $title, $code, $visibility = 'visible', $variable = false ) {
	$product = $variable ? new WC_Product_Variable() : new WC_Product_Simple();
	$product->set_name( $title );
	$product->set_status( 'publish' );
	$product->set_catalog_visibility( $visibility );
	$product->set_sku( $code );
	if ( ! $variable ) {
		$product->set_regular_price( '10' );
	}
	$product->save();
	return $product;
};
$suffix = wp_rand( 1000, 9999 );
$small  = $make( 'Gumeni točkić Ø50mm', "NX $suffix" );
$big    = $make( 'Gumeni točkić 65 mm', "NX-$suffix" );
$model  = $make( 'Atlas 2', "M$suffix", 'search' );
$hidden = $make( 'Hidden example', "H$suffix", 'hidden' );
$other  = $make( 'Catalog example', "C$suffix", 'catalog' );
$parent = $make( 'Convertible desk', "V$suffix", 'visible', true );
$part   = $make( 'Naslon za stolicu', "P$suffix" );
$chair  = $make( 'Radna stolica', "R$suffix" );
$first  = $make( 'Original', "AB $suffix" );
$second = $make( 'Second', "A B$suffix" );
$edition = $make( 'Radio ZX 64Pro', "ED$suffix" );
$basic   = $make( 'Radio ZX 64', "BA$suffix" );
$kit     = $make( 'Dečija slagalica', "KI$suffix" );
$device  = $make( 'Zoom objektiv', "OB$suffix" );
$edition->set_description( 'Optional accessories include a digital tuner.' );
$edition->save();
$basic->set_description( 'Digital tuner included.' );
$basic->save();
$kit->set_description( 'Zoom objektiv, optika. Dete u plavoj kapi.' );
$kit->save();
wp_set_object_terms( $part->get_id(), 'Spare parts', 'product_cat' );
$variation = new WC_Product_Variation();
$variation->set_parent_id( $parent->get_id() );
$variation->set_status( 'publish' );
$variation->set_regular_price( '12' );
$variation->set_sku( "VAR $suffix" );
$variation->save();
WC_Product_Variable::sync( $parent );
$page = wp_insert_post( array( 'post_title' => 'Repair service', 'post_type' => 'page', 'post_status' => 'publish' ) );
$ids  = array_map( static fn( $p ) => $p->get_id(), array( $small, $big, $model, $hidden, $other, $parent, $part, $chair, $first, $second, $edition, $basic, $kit, $device ) );
$ids[] = $page;
// A separate catalog of unseen queries outside the development examples.
$holdout = array(
	'Bušilica T18 G3'       => array( 'бушилица т18', 'busilica t 18', 'T18 G3' ),
	'Navlaka za kauč'       => array( 'navlaka kauč', 'навлака за кауч' ),
	'Kauč Modena'           => array( 'kauč', 'modena' ),
	'Bela lampa Orion'      => array( 'bele lampe', 'бела лампа' ),
	'Platno 180 × 90 cm'    => array( 'platno 1800x900 mm', 'platno 180x90' ),
	'Paket čaja 250 g'      => array( 'paket 0,25 kg', 'čaja 250g' ),
);
$targets = array();
foreach ( $holdout as $name => $phrases ) {
	$id = $make( $name, 'independent-' . count( $ids ) . '-' . $suffix )->get_id();
	$ids[] = $id;
	foreach ( $phrases as $phrase ) {
		$targets[ $phrase ] = $id;
	}
}
$fixtures = array(
	'desk'   => 'Radni sto 120x60 cm',
	'bench'  => 'Klupa 140x70',
	'model'  => 'Radni sto Orion 120',
	'paper'  => 'Fotokopir papir A4 500 listova',
	'caster' => 'Točkići za stolice',
	'seat'   => 'Stolica Luna crna',
	'table'  => 'Klub stolić',
	'pc'     => 'Lenovo V15 G2',
	'laptop' => 'HP 250 G8',
	'phone'  => 'Samsung A 50 105 mm',
	'brake'  => 'Kočnica Ultra 230 mm',
	'coat'   => 'Kaput',
	'wild'   => 'Jakna',
	'simple' => 'Majica',
	'galaxy' => 'Galaxy A54 5G',
	'tea'    => 'Čaj 5 g',
	'coffee' => 'KAFA TURSKA 5G',
	'parcel' => 'Paket Alfa',
	'bolt'   => 'Vijak 3,5x35 mm',
	'wrong'  => 'Vijak 5x35 mm 3 kom',
	'cable'  => 'Kabl 3x1,5 mm',
	'thread' => 'Vijak M8x40 mm',
	'box'    => 'Kutija 23 cm',
	'square' => 'Panel',
	'other'  => 'Laptop V17 15 inca',
	'sheets' => 'Blok A3 4 kom',
	'ios'    => 'iPhone 14 crni',
	'cpu'    => 'Laptop Ryzen 7',
	'hp'     => 'HP laptop 250 G8',
	'vit'    => 'Vitamin C kapsule 1000',
	'tv'     => 'TV Samsung 55 inča',
	'usb'    => 'Kabl USB-C punjač 60W',
	'line'   => 'Printer Q31 G',
	'panel'  => 'Ploča Alfa 120x60 cm',
	'large'  => 'Duks',
	'hat'    => 'Kačket Alfa',
	'star'   => 'Kačket Beta',
);
foreach ( $fixtures as $key => $title ) {
	$fixture = $make( $title, "fixture-$key-$suffix", 'visible', in_array( $key, array( 'coat', 'wild', 'large' ), true ) );
	$fixtures[ $key ] = $fixture->get_id();
	$ids[] = $fixture->get_id();
}
$desk = wc_get_product( $fixtures['desk'] );
$height = new WC_Product_Attribute();
$height->set_name( 'Height' );
$height->set_options( array( '75 cm' ) );
$height->set_visible( true );
$desk->set_attributes( array( $height ) );
$desk->set_description( 'Nosivost 90 kg' );
$desk->save();
$coat = wc_get_product( $fixtures['coat'] );
$axes = array();
foreach ( array( 'Color' => array( 'zelena', 'plava' ), 'Size' => array( '50 mm', '65 mm' ) ) as $label => $values ) {
	$axis = new WC_Product_Attribute();
	$axis->set_name( $label );
	$axis->set_options( $values );
	$axis->set_visible( true );
	$axis->set_variation( true );
	$axes[] = $axis;
}
$coat->set_attributes( $axes );
$coat->save();
foreach ( array( 'zelena' => '50 mm', 'plava' => '65 mm' ) as $color => $size ) {
	$child = new WC_Product_Variation();
	$child->set_parent_id( $coat->get_id() );
	$child->set_status( 'publish' );
	$child->set_regular_price( '15' );
	$child->set_attributes( array( 'color' => $color, 'size' => $size ) );
	$child->save();
}
WC_Product_Variable::sync( $coat );
$simple = wc_get_product( $fixtures['simple'] );
$simple->set_attributes( array( $axes[0] ) );
$simple->save();
$wild = wc_get_product( $fixtures['wild'] );
$axes[1]->set_options( array( 'XL', '50 mm' ) );
$wild->set_attributes( $axes );
$wild->save();
foreach ( array( '50 mm', 'XL' ) as $option ) {
	$any = new WC_Product_Variation();
	$any->set_parent_id( $wild->get_id() );
	$any->set_status( 'publish' );
	$any->set_regular_price( '10' );
	$any->set_attributes( array( 'color' => '', 'size' => $option ) );
	$any->save();
}
WC_Product_Variable::sync( $wild );
$square = wc_get_product( $fixtures['square'] );
$width = clone $height;
$width->set_name( 'Width' );
$width->set_options( array( '120 cm' ) );
$parcel = wc_get_product( $fixtures['parcel'] );
$package = clone $width;
$package->set_name( 'Package width' );
$parcel->set_attributes( array( $width, $package ) );
$parcel->save();
$depth = clone $width;
$depth->set_name( 'Depth' );
$square->set_attributes( array( $width, $depth ) );
$square->save();
foreach ( array( 'ios' => 'Punjač 15 W', 'cpu' => '5 portova' ) as $key => $description ) {
	$item = wc_get_product( $fixtures[ $key ] );
	$item->set_description( $description );
	$item->save();
}
$star = wc_get_product( $fixtures['star'] );
$star->set_featured( true );
$star->set_total_sales( 150 );
$star->save();
$panel = wc_get_product( $fixtures['panel'] );
$dimensions = array();
foreach ( array( 'sirina' => '120 cm', 'dubina' => '60 cm' ) as $label => $size ) {
	$taxonomy = 'pa_' . $label;
	$attribute_id = wc_create_attribute( array( 'name' => $label, 'slug' => $label, 'has_archives' => true ) );
	register_taxonomy( $taxonomy, 'product', array( 'public' => true ) );
	$term = wp_insert_term( $size, $taxonomy );
	$dimension = new WC_Product_Attribute();
	$dimension->set_id( $attribute_id );
	$dimension->set_name( $taxonomy );
	$dimension->set_options( array( $term['term_id'] ) );
	$dimension->set_visible( true );
	$dimensions[] = $dimension;
}
$panel->set_attributes( $dimensions );
$panel->save();
$large = wc_get_product( $fixtures['large'] );
$palette = clone $axes[0];
$palette->set_options( array_merge( array( 'crvena', 'plava', 'tamno siva', 'svetlo žuta' ), array_map( static fn( $n ) => "boja$n", range( 1, 20 ) ) ) );
$lining = clone $palette;
$lining->set_name( 'Lining' );
$lining->set_options( array_merge( array( 'plava', 'crna' ), array_map( static fn( $n ) => "postava$n", range( 1, 20 ) ) ) );
$large->set_attributes( array( $palette, $lining ) );
$large->save();
$combo = new WC_Product_Variation();
$combo->set_parent_id( $large->get_id() );
$combo->set_status( 'publish' );
$combo->set_regular_price( '15' );
$combo->set_attributes( array( 'color' => '', 'lining' => '' ) );
$combo->save();
WC_Product_Variable::sync( $large );
$index = static function () use ( $ids, $check ) {
	$stats = ( new Indexer() )->index_posts( $ids, null, true );
	$check( ! $stats['failed'] && ! $stats['tokens'] && SearchIndex::ready(), 'Local scoped index' );
};
$index();
$find = static fn( $q, $config = array() ) => array_column( Relevance::search( $q, Rules::clean( $config ) ), 'id' );
$rule = static fn( $query, $action, $id ) => compact( 'query', 'action', 'id' );
foreach ( array( '5g', '5G' ) as $source ) {
	foreach ( array( '5g', '5G' ) as $target ) {
		$exclude = array( 'rules' => array( $rule( "galaxy $source", 'exclude', $fixtures['galaxy'] ) ) );
		$check( ! $find( "galaxy $target", $exclude ), "Generation exclusion $source / $target" );
		foreach ( array( 'pin', 'alias' ) as $action ) {
			$config = array( 'rules' => array( $rule( "mreža $source", $action, $fixtures['galaxy'] ) ) );
			$check( array( $fixtures['galaxy'] ) === $find( "mreža $target", $config ), "Generation $action $source / $target" );
		}
		$config = array( 'synonyms' => array( array( 'action' => 'one', 'query' => "telefon $source", 'target' => 'galaxy a54' ) ) );
		$check( array( $fixtures['galaxy'] ) === $find( "telefon $target", $config ), "Generation synonym $source / $target" );
	}
}
$check( ! Rules::matching( Normalizer::text( 'čaj 5G' ), array( $rule( 'čaj 5 g', 'exclude', $fixtures['tea'] ) ) ), 'Spaced mass rule stays distinct' );
try {
	Rules::clean( array( 'rules' => array( $rule( 'test 5G', 'pin', 10 ), $rule( 'test 5g', 'pin', 20 ) ) ) );
	$check( false, 'Conflicting compact rules accepted' );
} catch ( InvalidArgumentException $error ) {
	$check( true, 'Overlapping generation pins rejected' );
}
foreach ( array( 'iphone 15', 'laptop ryzen 5', 'paket alfa 120x120 cm', 'galaxy 5 g', 'ploča 120x120 cm', 'ploča 60x60', 'duks tamno žuta', 'duks boja7 boja8', 'duks postava21' ) as $phrase ) {
	$check( ! $find( $phrase ), "No borrowed number, dimension or option for $phrase" );
}
$check( ! $find( 'ploča 120x120 cm', array( 'rules' => array( $rule( 'ploča 120x120 cm', 'pin', $fixtures['panel'] ) ) ) ), 'A taxonomy copy cannot qualify a conflicting pin' );
$check( $fixtures['hat'] === $find( 'kačket' )[0], 'No business bonus by default' );
foreach ( array( 'featured', 'popularity' ) as $bonus ) {
	$check( $fixtures['star'] === $find( 'kačket', array( $bonus => true ) )[0] && ! $find( 'absent', array( $bonus => true ) ), "Only relevant products receive $bonus" );
}
$loads = 0;
$count_live = static function ( $visible ) use ( &$loads ) {
	++$loads;
	return $visible;
};
add_filter( 'woocommerce_variation_is_visible', $count_live );
$find( 'kapilar' );
remove_filter( 'woocommerce_variation_is_visible', $count_live );
$check( ! $loads, 'Unrelated prefix candidates do not load live variations' );
$check( $any->get_id() === WC_Data_Store::load( 'product' )->find_matching_product_variation( wc_get_product( $wild->get_id() ), array( 'attribute_color' => 'zelena', 'attribute_size' => 'XL' ) ), 'WooCommerce accepts wildcard color' );
$check( ! $find( 'čaj 6g', array( 'rules' => array( $rule( 'čaj 6g', 'pin', $fixtures['tea'] ) ) ) ), 'Network interpretation cannot bypass a conflicting weight' );
$check( ! $find( 'jakna zelena plava' ), 'Wildcard choices do not form impossible combinations' );
$pin = Relevance::search( 'jakna 50 mm', Rules::clean( array( 'rules' => array( $rule( 'jakna 50 mm', 'pin', $wild->get_id() ) ) ) ) );
$check( $pin && ! in_array( 'unknown_size', $pin[0]['why'], true ), 'A verified variation beats a later unmeasured option' );
foreach ( array( 'one', 'correct' ) as $action ) {
	$config = array( 'synonyms' => array( array( 'query' => 'pisaci sto', 'target' => 'radni sto', 'action' => $action ) ) );
	foreach ( array( '120x60', '120x60 cm' ) as $size ) {
		$check( array( $fixtures['desk'] ) === $find( "pisaci sto $size", $config ), "Dimensions survive $action with $size" );
	}
	$check( ! $find( 'pisaci sto 120x80', $config ), 'Synonyms retain size constraints' );
}
$check( Normalizer::dimensions( Normalizer::text( '1.200x600' ) )[0] === Normalizer::text( '1200x600 mm' ), 'Grouped unitless dimensions' );
$check( $find( 'čaja 250 gr' ) === $find( 'čaja 250g' ), 'Gram abbreviation' );
$chairs = Relevance::search( 'stolice', Rules::current() );
$points = array_column( $chairs, 'score', 'id' );
$check( $points[ $chair->get_id() ] > ( $points[ $fixtures['table'] ] ?? 0 ), 'Regular plural outranks a folded diminutive independently of ID' );
foreach ( $targets as $phrase => $id ) {
	$check( ( $find( $phrase )[0] ?? 0 ) === $id, "Independent first match for $phrase" );
}
foreach ( array( 'bušilica T19', 'platno 180x180', 'paket 500g', 'navlaka za krevet' ) as $phrase ) {
	$check( ! $find( $phrase ), "Independent empty query for $phrase" );
}
$check( Normalizer::text( 'točkić' ) === Normalizer::text( "toc\u{030C}kic\u{0301}" ), 'Decomposed accents' );
$check( Normalizer::text( '1.200 mm' ) === Normalizer::text( '1200 mm' ) && Normalizer::text( '0.125 mm' ) !== Normalizer::text( '125 mm' ), 'Grouped millimeters and decimals' );
$check( Normalizer::text( '2 m²' ) === Normalizer::text( '2 m2' ) && Normalizer::text( '5G' ) !== Normalizer::text( '5 g' ), 'Area and network generations' );
foreach ( array(
	'laptop hp 250'        => 'hp',
	'vitamin c 1000'       => 'vit',
	'samsung tv 55'        => 'tv',
	'kabl usb c 60w'       => 'usb',
	'printer q31'          => 'line',
	'ploča 120x60'         => 'panel',
	'duks boja7'           => 'large',
	'duks crvena plava'    => 'large',
	'duks plava crvena'    => 'large',
	'duks boja7 postava9'  => 'large',
	'jakna zelena XL'      => 'wild',
	'majica zelena'        => 'simple',
	'galaxy 5g'            => 'galaxy',
	'galaxy a54 5g'        => 'galaxy',
	'čaj 5g'               => 'tea',
	'ČAJ 5G'               => 'tea',
	'kafa turska 5 g'      => 'coffee',
	'vijak 3,5x35'         => 'bolt',
	'kabl 3x1.5'           => 'cable',
	'vijak m8'             => 'thread',
	'vijak m8x40'          => 'thread',
	'panel 120x120 cm'     => 'square',
	'sto 120 cm x 60 cm'   => 'desk',
	'lenovo v15'           => 'pc',
	'hp 250'               => 'laptop',
	'sto 120'              => 'model',
	'papir 500'            => 'paper',
	'točkići stolice'      => 'caster',
	'crne stolice'         => 'seat',
	'stolići'              => 'table',
	'radni sto 120x60'     => 'desk',
	'radni sto 120x60 cm'  => 'desk',
	'radni sto 75 cm'      => 'desk',
	'sto 120x60x75 cm'     => 'desk',
	'sto 120 cm 90 kg'     => 'desk',
	'klupa 140x70 cm'      => 'bench',
	'kočnica 230'          => 'brake',
	'kaput zelena 50 mm'   => 'coat',
	'kaput plava 65 mm'    => 'coat',
) as $phrase => $key ) {
	$check( $fixtures[ $key ] === ( $find( $phrase )[0] ?? 0 ), "First match for $phrase" );
}
foreach ( array( 'kutija 230', 'laptop v15', 'blok a4', 'vijak 3,5x45', 'radni sto 120x120 cm', 'radni sto 120x80', 'kaput zelena 65 mm', 'samsung 105', 'lenovo v16', 'klupa 140x80 cm' ) as $phrase ) {
	$check( ! $find( $phrase ), "Reject $phrase" );
}
$combo->set_attributes( array( 'color' => 'crvena', 'lining' => '' ) );
$combo->save();
$check( ! $find( 'duks boja7' ), 'Wildcard narrowed to a fixed color before Sync' );
$any->set_status( 'private' );
$any->save();
$check( ! $find( 'jakna zelena XL' ) && $find( 'jakna plava 50 mm' ), 'Withdrawn wildcard option is rechecked before sync' );
$child->set_status( 'private' );
$child->save();
$check( $find( 'kaput zelena' ) && ! $find( 'kaput plava' ), 'One withdrawn sibling leaves other options available' );
$pin = Relevance::search( 'extra 83 cm', Rules::clean( array( 'rules' => array( $rule( 'extra 83 cm', 'pin', $model->get_id() ) ) ) ) );
$check( in_array( 'unknown_size', $pin[0]['why'] ?? array(), true ), 'Manual pin warns on unknown dimensions' );
$check( array( $small->get_id() ) === $find( "nx$suffix" ), 'Unique SKU ignores case and whitespace only' );
$check( array( $big->get_id() ) === $find( "nx-$suffix" ), 'SKU punctuation is significant' );
$check( array( $parent->get_id() ) === $find( "var$suffix" ), 'Visible child SKU returns parent' );
$check( $second->get_id() === $find( "A B$suffix" )[0], 'Literal wins a compact SKU collision' );
$ambiguous = Relevance::search( "ab$suffix", Rules::current() );
$check( 2 === count( $ambiguous ) && array( 'collision' ) === $ambiguous[0]['why'], 'Do not declare an ambiguous SKU unique' );
$check( $find( 'atlas2' ) === array( $model->get_id() ) && $find( 'Atlas 2' ) === $find( 'atlas2' ), 'Model spacing and search-only products' );
$check( ! $find( 'atlas3' ) && ! $find( 'za' ) && ! $find( 'unavailable za stolicu' ), 'No number substitution or connector-only matches' );
$check( 2 === count( $find( 'гумени точкин' ) ) && ! $find( 'гумени точкан' ) && $find( 'гумени точкић 5 cm' ) === array( $small->get_id() ), 'Cyrillic and exact measurements' );
$check( Normalizer::text( '1,2 × 0,6 m' ) === Normalizer::text( '1200x600 mm' ), 'Decimal measures' );
$check( 3 === count( $find( 'tockici' ) ) && 3 === count( $find( 'točkić' ) ), 'Inflections and accents' );
$check( in_array( $find( 'stolice' )[0], array( $chair->get_id(), $fixtures['seat'] ), true ), 'A part is not the main product' );
$check( ! $find( 'test 25x25 cm', array( 'rules' => array( $rule( 'test 25x25 cm', 'pin', $fixtures['bench'] ) ) ) ), 'Pin cannot bypass conflicting unitless dimensions' );
$check( ! $find( 'hidden' ) && ! $find( 'catalog' ), 'Woo search visibility' );
$check( ! $find( 'test', array( 'rules' => array( $rule( 'test', 'pin', $other->get_id() ) ) ) ), 'Pin cannot bypass visibility' );
$check( $small->get_id() === $find( "nx$suffix", array( 'rules' => array( $rule( "nx$suffix", 'pin', $big->get_id() ) ) ) )[0], 'Exact code outranks pin' );
$check( ! $find( 'naslon', array( 'rules' => array( $rule( 'naslon', 'pin', $part->get_id() ), array( 'query' => 'naslon', 'action' => 'exclude', 'category' => 'Spare parts' ) ) ) ), 'Category exclusion beats pin' );
$check( array( $page ) === $find( 'maintenance', array( 'rules' => array( $rule( 'maintenance', 'link', $page ) ) ) ), 'Public fallback link' );
$check( $find( 'atlas2' ) === $find( 'orbit', array( 'synonyms' => array( array( 'query' => 'atlas 2', 'target' => 'orbit', 'action' => 'both' ) ) ) ), 'Reverse synonyms' );
$check( ! $find( 'orbit', array( 'synonyms' => array( array( 'query' => 'atlas 2', 'target' => 'orbit', 'action' => 'one' ) ) ) ), 'One-way synonyms' );
$check( array( $basic->get_id(), $edition->get_id() ) === $find( 'zx64' ), 'Base model beats an earlier suffixed edition' );
$check( array( $basic->get_id(), $edition->get_id() ) === $find( 'digital radio' ), 'Earlier description evidence breaks a product score tie' );
$check( ! $find( 'digital radio', array( 'weights' => array( 'body' => 0 ) ) ), 'Disabled descriptions cannot break ties or admit products' );
$check( array( $edition->get_id() ) === $find( 'zx64pro' ) && ! $find( 'zx46' ), 'Requested suffix and digits remain significant' );
$check( array( $kit->get_id() ) === $find( 'дечје' ), 'Serbian adjective variants work without categories' );
$check( array( $kit->get_id() ) === $find( 'plava kapa' ) && ! $find( 'kapa' ), 'Short locative forms require another word' );
$check( array( $kit->get_id() ) === $find( 'slagailca' ) && ! $find( 'slagailcaa' ), 'Single adjacent typo inside a long word only' );
$check( ! $find( 'zomo abjektiv' ), 'Short words do not broaden by prefix alone' );
$check( array( $device->get_id() ) === $find( 'zomo oajektiv' ), 'A swapped short ending can retrieve a second mistyped word' );
$name_only = static fn( $q ) => array( 'rules' => array( $rule( $q, 'product_name', 0 ) ) );
$check( 2 === count( $find( 'objektiv' ) ) && array( $device->get_id() ) === $find( 'objektiv', $name_only( 'objektiv' ) ), 'Product name rule ignores mentions in another product' );
$check( ! $find( 'spare', $name_only( 'spare' ) ) && ! $find( 'optika', $name_only( 'optika' ) ), 'No category or body fallback under product name rule' );
$check( array( $parent->get_id() ) === $find( "var$suffix", $name_only( "var$suffix" ) ), 'Product name rule preserves exact child SKU' );
$check( array( $page ) === $find( 'repair', $name_only( 'repair' ) ), 'Product name rule leaves non-products alone' );
$restricted = $name_only( 'optika' );
$restricted['synonyms'][] = array( 'query' => 'optika', 'target' => 'objektiv', 'action' => 'one' );
$check( array( $device->get_id() ) === $find( 'optika', $restricted ), 'Approved synonyms still need product name evidence' );
$variation->set_status( 'private' );
$variation->save();
$check( ! $find( "var$suffix" ), 'Withdrawn variation blocked before sync' );
wp_update_post( array( 'ID' => $page, 'post_password' => 'locked' ) );
$check( ! $find( 'maintenance', array( 'rules' => array( $rule( 'maintenance', 'link', $page ) ) ) ), 'Withdrawn fallback blocked before sync' );
$settings['field_scopes']['woocommerce:featured'] = 'admin';
$settings['field_scopes']['woocommerce:popularity'] = 'admin';
$settings['field_scopes']['woocommerce:variations'] = 'admin';
$settings['field_scopes']['woocommerce:sku'] = 'admin';
update_option( Settings::OPTION, $settings );
$check( ! SearchIndex::ready() && ! $find( "nx$suffix" ), 'Invalidated public scope' );
$index();
$check( $fixtures['hat'] === $find( 'kačket', array( 'featured' => true, 'popularity' => true ) )[0], 'Private sales and featured flags cannot influence ranking' );
$check( ! $find( 'jakna zelena' ) && ! $find( 'kaput zelena' ) && $find( 'majica zelena' ), 'Private variation choices stay private when visible attributes are enabled' );
$check( ! $find( "nx$suffix" ) && Database::get( 'admin' )->pdo()->query( "SELECT COUNT(*) FROM fields WHERE name='sku'" )->fetchColumn(), 'Admin-only SKUs do not leak' );

$request = static function ( $op, $body = array() ) {
	$request = new WP_REST_Request( 'POST', '/wp-cortex/v1/search-relevance/' . $op );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $body ) );
	return rest_do_request( $request );
};
wp_set_current_user( 0 );
$check( 401 === $request( 'state' )->get_status(), 'Private workspace' );
$check( 401 === $request( 'titles', array( 'ids' => $ids ) )->get_status(), 'Saved label names are private' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
$names = $request( 'titles', array( 'ids' => array( $model->get_id(), $hidden->get_id(), $other->get_id(), $page ) ) )->get_data();
$check( array( $model->get_id() => 'Atlas 2' ) === $names && current_user_can( 'manage_options' ), 'Names respect guest visibility and restore the administrator' );
$preview = $request(
	'preview',
	array(
		'query' => 'atlas2',
		'draft' => array( 'rules' => array( $rule( 'other', 'pin', $part->get_id() ), $rule( 'Atlas 2', 'pin', $chair->get_id() ) ) ),
	)
)->get_data();
$check( array( 1 ) === $preview['rules'], 'Normalized rule positions include only the matching query' );
$lookup = $request( 'preview', array( 'query' => 'atlas2', 'lookup' => true ) )->get_data();
$check( array( $model->get_id() ) === array_column( $lookup, 'id' ), 'Title picker uses local public matches' );
$scoped = $request( 'evaluate', array( 'tests' => array( array( 'query' => 'Repair', 'products' => true ) ) ) )->get_data();
$check( ! $scoped[0]['before'] && ! $scoped[0]['wordpress'], 'Product-only comparison hides pages' );
$native = $request( 'preview', array( 'query' => 'Lenovo' ) )->get_data();
$check( array( $fixtures['pc'] ) === $native['wordpress'], 'Native WordPress comparison as a guest' );
$native_ids = static fn() => array( $other->get_id(), $model->get_id() );
add_filter( 'posts_pre_query', $native_ids );
$native = $request( 'preview', array( 'query' => 'native ranking' ) )->get_data();
remove_filter( 'posts_pre_query', $native_ids );
$check( array( null, $model->get_id() ) === $native['wordpress'] && ! isset( $native['titles'][ $other->get_id() ] ), 'Native ranks survive a guest visibility veto without revealing the item' );
$wide = array( 'query' => 'orbit', 'expected' => range( 1, 500 ), 'share' => true );
$check( 200 === $request( 'evaluate', array( 'tests' => array( $wide ) ) )->get_status(), 'Wide product judgments fit without truncation' );
$wide['expected'][] = 501;
$check( 400 === $request( 'evaluate', array( 'tests' => array( $wide ) ) )->get_status(), 'Reject oversized lists' );
array_pop( $wide['expected'] );
$body = array(
	'revision' => 0,
	'draft'    => array( 'enabled' => true, 'rules' => array( $rule( 'orbit', 'add', $model->get_id() ), $rule( 'maintenance', 'link', $page ) ) ),
	'tests'    => array( array( 'query' => 'orbit', 'expected' => array( $model->get_id() ), 'weight' => 5 ), array_merge( $wide, array( 'query' => 'collection' ) ) ),
);
$check( 200 === $request( 'draft', $body )->get_status() && ! Rules::current()['enabled'], 'Saving never publishes' );
$check( 400 === $request( 'publish', $body )->get_status(), 'Stale publish rejected' );
$comparison = $request( 'evaluate', $body )->get_data();
$check( ! $comparison[0]['before'] && $comparison[0]['after'] === array( $model->get_id() ), 'Repeatable comparison' );
$check( 'Atlas 2' === $comparison[0]['titles'][ $model->get_id() ], 'Top five include public display names' );
$check( ! Optimization::sample(), 'No unapproved analysis input' );
$body['revision'] = 1;
$state = $request( 'publish', $body )->get_data();
$check( $state['live']['enabled'] && ! $state['history'][0]['config']['enabled'], 'Publish with rollback copy' );
$check( array( 'live' ) === array_keys( get_option( Rules::OPTION ) ) && 2 === count( Rules::workspace()['tests'] ), 'Visitor settings exclude draft and judgments' );
$check( ! Signals::safe( 'person@example.org' ) && ! Signals::safe( '+1 222 333 4444' ), 'Drop likely personal details' );
$check( ! Optimization::parse( '[{"action":"pin","query":"orbit","id":1}]', $state['tests'] ), 'Unapproved AI actions rejected' );
$proposals = array( array( 'action' => 'one', 'query' => 'orbit', 'target' => str_repeat( 'a', 121 ) ), array( 'action' => 'gap', 'query' => 'orbit' ) );
$check( 'gap' === Optimization::parse( wp_json_encode( $proposals ), $state['tests'] )[0]['action'], 'A bad synonym does not discard valid suggestions' );
wp_set_current_user( 0 );
global $wp_the_query, $wp_query;
$main = static function ( $term, $page_number = 1 ) use ( &$wp_the_query, &$wp_query ) {
	$wp_the_query = new WP_Query();
	$wp_query = $wp_the_query;
	$wp_the_query->query( array( 's' => $term, 'posts_per_page' => 1, 'paged' => $page_number, 'post_type' => 'product' ) );
	return wp_list_pluck( $wp_the_query->posts, 'ID' );
};
$check( ! $main( 'orbit' ), 'Disabled adapter preserves native search' );
( new SiteSearch() )->register();
$check( array( $model->get_id() ) === $main( 'orbit' ), 'Main query applies public IDs' );
$check( ! ( new WP_Query( array( 's' => 'orbit' ) ) )->posts, 'Secondary queries unaffected' );
$original_limit = ini_get( 'memory_limit' );
try {
	ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 12 * MB_IN_BYTES ) );
	$check( ! $main( 'orbit' ) && $main( 'Atlas' ), 'Memory pressure leaves the native search predicate intact' );
} finally {
	ini_set( 'memory_limit', $original_limit );
}
$check( array( $model->get_id() ) === $main( 'orbit' ), 'Cortex resumes after memory pressure' );
$check( $main( 'tockici', 1 ) !== $main( 'tockici', 2 ) && 3 === $wp_the_query->max_num_pages, 'WordPress pagination' );
$outside = wp_insert_post( array( 'post_title' => 'Externalfixture', 'post_type' => 'post', 'post_status' => 'publish' ) );
foreach ( array( '', 'post', array( 'post', 'product' ) ) as $types ) {
	$wp_the_query = new WP_Query();
	$wp_query = $wp_the_query;
	$wp_query->query( array( 's' => 'Externalfixture', 'post_type' => $types ) );
	$check( array( $outside ) === wp_list_pluck( $wp_query->posts, 'ID' ), 'Unsupported or mixed types use native search' );
}
IndexRun::start( 'sync' );
$check( $main( 'orbit' ), 'Previously complete index survives ordinary sync' );
IndexRun::cancel();
$check( $main( 'orbit' ), 'Previously complete index survives cancellation' );
$failed = IndexRun::state();
$failed['status'] = 'failed';
$failed['failed'] = 1;
update_option( IndexRun::OPTION, $failed );
$check( $main( 'orbit' ), 'Failed incremental update preserves a previously complete index' );
foreach ( array( array( 'post_type' => 'any' ), array() ) as $args ) {
	$wp_the_query = new WP_Query();
	$wp_query = $wp_the_query;
	$wp_query->query( $args + array( 's' => 'orbit' ) );
	$check( array( $model->get_id() ) === wp_list_pluck( $wp_query->posts, 'ID' ), 'General search uses Cortex' );
}
$check( ! $main( 'za' ), 'Honest empty search' );
wp_update_post( array( 'ID' => $page, 'post_password' => '' ) );
$index();
$check( ! $main( 'maintenance' ), 'Do not pass a page to a product template' );
ob_start();
do_action( 'woocommerce_no_products_found' );
$check( str_contains( ob_get_clean(), 'Repair service' ), 'Service link on an empty WooCommerce loop' );
update_option( IndexRun::OPTION, array( 'status' => 'paused' ) );
$check( ! $main( 'orbit' ) && $main( 'Atlas' ), 'Native fallback during incomplete index' );
delete_option( IndexRun::OPTION );
$check( ! Database::get( 'public' )->find_document( 'post', $hidden->get_id() ), 'Hidden products absent from public database' );
$check( array( $small->get_id() ) === $find( 'gumeni 50mm', array( 'rules' => array( $rule( 'gumeni 50mm', 'pin', $big->get_id() ) ) ) ), 'Pin cannot substitute an incompatible size' );
$check( array( $chair->get_id() ) === $find( 'radna stolicca', array( 'mode' => 'hybrid' ) ), 'No-key fallback with a misspelling' );
$check( array( $small->get_id() ) === $find( 'gumeni tockic 50 mm', array( 'mode' => 'semantic' ) ), 'Measurements use local results' );
$check( $find( 'atlas 2' ) === $find( 'obrit', array( 'synonyms' => array( array( 'query' => 'obrit', 'action' => 'correct', 'target' => 'atlas 2' ) ) ) ), 'Approved correction' );
$check( array( $chair->get_id() ) === $find( 'armchair', array( 'rules' => array( $rule( 'armchair', 'alias', $chair->get_id() ) ) ) ), 'Alternative name' );
$check( $big->get_id() === $find( 'gumeni', array( 'rules' => array( $rule( 'gumeni', 'demote', $small->get_id() ) ) ) )[0], 'Demote within relevant results' );
$check( ! $find( 'absent', array( 'rules' => array( $rule( 'absent', 'boost', $small->get_id() ) ) ) ), 'Boost cannot introduce unrelated results' );
$check( ! Signals::overview(), 'No collection by default' );

$state['live']['mode'] = 'hybrid';
$state['live']['budget'] = 2;
update_option( Rules::OPTION, array( 'live' => $state['live'] ), false );
delete_option( 'wp_cortex_search_usage' );
$settings['embeddings_enabled'] = true;
$settings['embedding_dimensions'] = 2;
update_option( Settings::OPTION, $settings );
add_filter( 'wp_cortex_openai_api_key', static fn() => 'offline-stub' );
$pdo = Database::get( 'public' )->pdo();
$stmt = $pdo->prepare( 'UPDATE chunks SET embedding = ?, embedding_model = ? WHERE document_id = ?' );
$stmt->bindValue( 1, WPCortex\Embeddings\VectorCodec::pack( array( 1, 0 ) ), PDO::PARAM_LOB );
$stmt->bindValue( 2, Settings::embedding_signature() );
$stmt->bindValue( 3, Database::get( 'public' )->find_document( 'post', $chair->get_id() )['id'] );
$stmt->execute();
$calls = 0;
$mock = static function ( $pre, $args, $url ) use ( &$calls ) {
	if ( str_ends_with( $url, '/embeddings' ) ) {
		++$calls;
		if ( 1 === $calls ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => '{"data":[{"index":0,"embedding":[1,0]}]}' );
		}
	}
	return new WP_Error( 'offline', 'Offline test' );
};
add_filter( 'pre_http_request', $mock, PHP_INT_MAX, 3 );
$check( array( $chair->get_id() ) === $find( 'quiet reading corner', $state['live'] ), 'Synthetic public vector retrieval' );
$check( ! $find( 'quiet reading 33mm', $state['live'] ) && 1 === $calls, 'No external request for measurements' );
$check( array( $chair->get_id() ) === $find( 'quiet reading corner', $state['live'] ) && 1 === $calls, 'Pagination reuses the visitor vector budget' );
$deny = static fn( $visible, $id ) => $id !== $chair->get_id() && $visible;
add_filter( 'woocommerce_product_is_visible', $deny, 10, 2 );
$check( ! $find( 'quiet reading corner', $state['live'] ) && 1 === $calls, 'Cached vector cannot override current guest visibility' );
remove_filter( 'woocommerce_product_is_visible', $deny, 10 );
$check( $find( 'different reading corner', $state['live'] ) === array() && 2 === $calls, 'Provider failure stays local' );
$check( ! $find( 'another descriptive phrase', $state['live'] ) && 2 === $calls, 'Daily embedding cap' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
$calls = 0;
$comparison = array(
	'draft' => array( 'mode' => 'hybrid', 'stock' => true ),
	'tests' => array( array( 'query' => 'quiet reading corner', 'share' => false ) ),
);
$request( 'evaluate', $comparison );
$request( 'preview', array( 'query' => 'quiet reading corner', 'draft' => $comparison['draft'] ) );
$comparison['vectors'] = true;
$comparison['tests'][0]['acceptable'] = range( 1, 21 );
$request( 'evaluate', $comparison );
$check( 0 === $calls, 'Preview and quality stay local by default and large tests always stay local' );
unset( $comparison['tests'][0]['acceptable'] );
$row = $request( 'evaluate', $comparison )->get_data()[0];
$check( 1 === $calls && $row['before'] === $row['after'] && $row['before'] && ! $row['unavailable'], 'Separate preview budget and one shared embedding' );
$row = $request( 'evaluate', $comparison )->get_data()[0];
$check( 2 === $calls && $row['unavailable'], 'Failed vector comparison is marked unavailable' );
wp_set_current_user( 0 );
remove_filter( 'pre_http_request', $mock, PHP_INT_MAX );
$settings['embeddings_enabled'] = false;
update_option( Settings::OPTION, $settings );
$state['live']['mode'] = 'keyword';
$state['live']['stats'] = true;
$state['live']['events'] = true;
update_option( Rules::OPTION, array( 'live' => $state['live'] ), false );
if ( ! function_exists( 'wp_has_consent' ) ) {
	/** Consent double for this isolated test process. */
	function wp_has_consent( $category ) {
		return 'statistics' === $category && ! empty( $GLOBALS['cortex_test_consent'] );
	}
}
Signals::record( 'denied', array() );
$check( ! Signals::overview(), 'Respect negative consent' );
$GLOBALS['cortex_test_consent'] = true;
Signals::record( 'person@example.org', array() );
Signals::record( 'sample', array( $chair->get_id() ) );
$check( 1 === count( Signals::overview() ) && 1 === Signals::overview()[0]['found'], 'Minimal daily counters' );
$wp_query->in_the_loop = true;
parse_str( wp_parse_url( get_permalink( $chair->get_id() ), PHP_URL_QUERY ), $params );
$wp_query->in_the_loop = false;
$check( isset( $params['cortex_ref'] ) && ! str_contains( $params['cortex_ref'], 'sample' ), 'Signed attribution carries no query text' );
$wp_query = new WP_Query( array( 'p' => $chair->get_id(), 'post_type' => 'product' ) );
$_GET['cortex_ref'] = $params['cortex_ref'] . 'x';
Signals::click();
$check( ! Signals::overview()[0]['clicks'], 'Ignore invalid attribution' );
$_GET['cortex_ref'] = $params['cortex_ref'];
if ( ! WC()->session ) {
	WC()->initialize_session();
}
Signals::click();
Signals::cart( 'fixture', $chair->get_id() );
Signals::cart( 'fixture', $chair->get_id() );
$order = wc_create_order();
$order->add_product( $chair );
$order->set_status( 'completed' );
$order->save();
Signals::purchase( $order->get_id() );
Signals::purchase( $order->get_id() );
$counts = Signals::overview()[0];
$check( 1 === $counts['clicks'] && 1 === $counts['carts'] && 1 === $counts['purchases'], 'Same-session conversions counted once' );
unset( $_GET['cortex_ref'] );
$day = gmdate( 'Y-m-d' );
$events = array( 'found:0' => 20, 'clicks:10' => 2, 'clicks:11' => 5 );
update_option( 'wp_cortex_search_stats', array( 'fixture' => array( $day => $events ) ), false );
$check( ! isset( Signals::overview()[0]['suggest'] ), 'Clicks alone never create a boost' );
$events += array( 'carts:10' => 6, 'purchases:11' => 2 );
update_option( 'wp_cortex_search_stats', array( 'fixture' => array( $day => $events ) ), false );
$check( 11 === Signals::overview()[0]['suggest'] && $state['live'] === Rules::current(), 'Click tie-break produces a reviewable suggestion without publication' );
$series = array_fill_keys( range( 1, 499 ), array( gmdate( 'Y-m-d' ) => array( 'found:0' => 1 ) ) );
update_option( 'wp_cortex_search_stats', array( 'popular' => reset( $series ) ) + $series, false );
Signals::record( 'popular', array() );
Signals::record( 'recent', array() );
$check( isset( get_option( 'wp_cortex_search_stats' )['popular'] ) && 500 === count( get_option( 'wp_cortex_search_stats' ) ), 'Recent repeat survives counter eviction' );
update_option( 'wp_cortex_search_stats', array( 'sample' => array( '2001-01-01' => array( 'found:0' => 2 ) ) ), false );
Signals::purge();
$check( ! get_option( 'wp_cortex_search_stats' ), 'Daily retention purge' );
delete_option( Rules::OPTION );
delete_option( Rules::EDITOR );
WP_CLI::success( 'Search regression complete.' );
