<?php
/**
 * WooCommerce catalog data and product discussions.
 *
 * @package WPCortex
 */

namespace WPCortex\Indexing\Extractors;

use WC_Product;
use WP_Post;
use WPCortex\Indexing\Chunker;
use WPCortex\Indexing\Document;

defined( 'ABSPATH' ) || exit;

/**
 * Keep product facts on the product, including when the source is a child object.
 */
final class WooCommerceExtractor implements Extractor, DescribesFields {

	private const PUBLIC_FIELDS = array( 'sku', 'price', 'regular_price', 'sale_price', 'currency', 'stock_status', 'attributes', 'dimensions', 'weight', 'average_rating', 'review_count' );

	public function is_available(): bool {
		return function_exists( 'wc_get_product' );
	}

	/** Shared public eligibility. Catalog-only items are additionally vetoed by site search. */
	public static function visible( int $id, &$product = null ): bool {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return true;
		}
		$user = get_current_user_id();
		if ( $user ) {
			wp_set_current_user( 0 );
		}
		try {
			$product = wc_get_product( $id );
			return $product && 'publish' === $product->get_status()
				&& 'hidden' !== $product->get_catalog_visibility()
				&& ( ! method_exists( $product, 'is_publicly_viewable' ) || $product->is_publicly_viewable() )
				&& ( 'yes' !== get_option( 'woocommerce_hide_out_of_stock_items' ) || $product->is_in_stock() )
				&& apply_filters( 'woocommerce_product_is_visible', true, $id );
		} finally {
			if ( $user ) {
				wp_set_current_user( $user );
			}
		}
	}

	/** An independently hidden or password-protected variation must never contribute a hit. */
	public static function variations( $product, bool $catalog = false ): array {
		$rows = array();
		if ( ! $product->is_type( 'variable' ) ) {
			return $rows;
		}
		// WooCommerce materializes all available children in one call. Check headroom first.
		$limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		if ( $limit > 0 && memory_get_usage( true ) + 16 * MB_IN_BYTES + count( $product->get_children() ) * 64 * KB_IN_BYTES >= $limit ) {
			throw new \RuntimeException( 'Insufficient memory for variations.' );
		}
		foreach ( $product->get_available_variations( 'objects' ) as $variation ) {
			$id = $variation->get_id();
			if ( 'publish' !== $variation->get_status() || ! $variation->variation_is_visible()
				|| '' !== get_post_field( 'post_password', $id, 'raw' )
				|| ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) && ! $variation->is_in_stock() ) ) {
				continue;
			}
			$rows[ $id ] = array(
				'sku'     => wc_product_sku_enabled() ? $variation->get_sku( 'edit' ) : '',
				'options' => wp_strip_all_tags( wc_get_formatted_variation( $variation, true ) ),
				'any'     => array_keys( $variation->get_attributes(), '', true ),
			);
			if ( $catalog ) {
				$rows[ $id ]['price'] = wc_get_price_to_display( $variation );
				$rows[ $id ]['stock'] = $variation->get_stock_status();
			}
		}
		return $rows;
	}

	/** Store the offered values once per wildcard axis, independently of child count. */
	public static function choices( $product, array $rows ): array {
		$needed = array();
		foreach ( $rows as $row ) {
			foreach ( $row['any'] as $name ) {
				$needed[ $name ] = true;
			}
		}
		if ( ! $needed ) {
			return array();
		}
		$choices = array();
		foreach ( $product->get_variation_attributes() as $label => $values ) {
			$name = sanitize_title( $label );
			if ( isset( $needed[ $name ] ) ) {
				foreach ( $values as $value ) {
					$choices[ $name ][] = wp_strip_all_tags( wc_get_formatted_variation( array( $name => $value ), true ) );
				}
			}
		}
		return $choices;
	}

	public function fields_label(): string {
		return __( 'WooCommerce', 'wp-cortex' );
	}

	public function fields(): array {
		$labels = array(
			'popularity'     => __( 'Sales popularity band', 'wp-cortex' ),
			'featured'       => __( 'Featured product', 'wp-cortex' ),
			'sku'            => __( 'SKU', 'wp-cortex' ),
			'price'          => __( 'Current price', 'wp-cortex' ),
			'regular_price'  => __( 'Regular price', 'wp-cortex' ),
			'sale_price'     => __( 'Active sale price', 'wp-cortex' ),
			'currency'       => __( 'Currency', 'wp-cortex' ),
			'stock_status'   => __( 'Stock status', 'wp-cortex' ),
			'attributes'     => __( 'Visible attributes', 'wp-cortex' ),
			'dimensions'     => __( 'Dimensions', 'wp-cortex' ),
			'weight'         => __( 'Weight', 'wp-cortex' ),
			'variations'     => __( 'Visible variations with SKU, price and stock status', 'wp-cortex' ),
			'average_rating' => __( 'Average rating', 'wp-cortex' ),
			'review_count'   => __( 'Review count', 'wp-cortex' ),
			'review'         => __( 'Approved reviews, ratings and verified purchase labels', 'wp-cortex' ),
			'review_author'  => __( 'Review display names', 'wp-cortex' ),
		);
		if ( defined( 'YITH_YWQA_SLUG' ) ) {
			$labels['question_answer'] = __( 'YITH published questions and answers', 'wp-cortex' );
		}

		$fields = array();
		foreach ( $labels as $name => $label ) {
			$fields[ 'woocommerce:' . $name ] = array(
				'label'      => $label,
				'public'     => in_array( $name, self::PUBLIC_FIELDS, true ),
				'post_types' => array( 'product' ),
			);
		}
		return $fields;
	}

	/**
	 * Resolve catalog filters in the guest context, including role-dependent options.
	 */
	public function extract( WP_Post $post, Document $doc ): void {
		if ( 'product' !== $post->post_type ) {
			return;
		}

		$user = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			$product = wc_get_product( $post->ID );
			if ( ! $product ) {
				return;
			}

			$this->catalog( $product, $doc );
			$this->reviews( $product, $doc );
			if ( defined( 'YITH_YWQA_SLUG' ) ) {
				$this->questions( $post->ID, $doc );
			}
		} finally {
			wp_set_current_user( $user );
		}
	}

	/**
	 * Keep exact filter values and searchable text under the same scope control.
	 */
	private function add( Document $doc, string $name, string $value ): void {
		if ( '' === $value ) {
			return;
		}

		$public = in_array( $name, self::PUBLIC_FIELDS, true );
		$doc->add_field( 'woocommerce', $name, $value, $public );
		$doc->add_section( 'WooCommerce ' . str_replace( '_', ' ', $name ), htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ), $public, 'woocommerce:' . $name );
	}

	/**
	 * Use the shop display tax basis. A variable product has a range, not a single price.
	 */
	private function catalog( WC_Product $product, Document $doc ): void {
		if ( wc_product_sku_enabled() ) {
			$this->add( $doc, 'sku', $product->get_sku() );
		}
		$this->add( $doc, 'stock_status', $product->get_stock_status() );
		$this->add( $doc, 'currency', get_woocommerce_currency() );
		$doc->add_field( 'woocommerce', 'popularity', (int) log10( 1 + max( 0, $product->get_total_sales() ) ) );
		$doc->add_field( 'woocommerce', 'featured', $product->get_featured() );
		if ( $product->is_type( 'variable' ) ) {
			$rows = self::variations( $product, true );
			foreach ( $rows as $id => $row ) {
				if ( '' !== $row['sku'] ) {
					$doc->add_field( 'woocommerce', 'variations.sku', $row['sku'] );
					$doc->fields[ array_key_last( $doc->fields ) ]['child'] = $id;
				}
				$details = array(
					$row['options'],
					'' !== $row['sku'] ? 'SKU ' . $row['sku'] : '',
					$row['price'] . ' ' . get_woocommerce_currency(),
					$row['stock'],
				);
				$this->add( $doc, 'variations', implode( ' | ', array_filter( $details ) ) );
				// Only choice text is evidence for matching. Price and stock remain structured catalog data.
				$doc->fields[ array_key_last( $doc->fields ) ] += array( 'child' => $id, 'any' => $row['any'], 'options' => $row['options'] );
			}
			foreach ( self::choices( $product, $rows ) as $axis => $values ) {
				foreach ( $values as $value ) {
					$doc->add_field( 'woocommerce', 'variations.axes', $value );
					$doc->fields[ array_key_last( $doc->fields ) ]['axis'] = $axis;
				}
			}
			$prices = array_column( $rows, 'price' );
			if ( $prices ) {
				$this->add( $doc, 'price', implode( ' - ', array_unique( array( min( $prices ), max( $prices ) ) ) ) );
			}
		} elseif ( ! $product->is_type( 'grouped' ) && '' !== $product->get_price( 'edit' ) && is_numeric( $product->get_price() ) ) {
			// Display filters can turn a missing price into zero. Keep explicit zero prices.
			$this->add( $doc, 'price', (string) wc_get_price_to_display( $product ) );
			if ( '' !== $product->get_regular_price() ) {
				$this->add( $doc, 'regular_price', (string) wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) ) );
			}
			if ( $product->is_on_sale() ) {
				$this->add( $doc, 'sale_price', (string) wc_get_price_to_display( $product, array( 'price' => $product->get_sale_price() ) ) );
			}
		}

		// Preserve taxonomy fields for their configured scopes, but not as independent choices in ranking.
		$attributes = $product->get_attributes();
		$variable   = $product->is_type( 'variable' );
		foreach ( $doc->fields as $i => $field ) {
			$attribute = $attributes[ $field['name'] ] ?? null;
			if ( $variable && 'taxonomy' === $field['source'] && $attribute instanceof \WC_Product_Attribute && $attribute->get_variation() ) {
				$doc->fields[ $i ]['variation_axis'] = true;
			}
		}
		foreach ( $attributes as $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute && $attribute->get_visible() ) {
				$name = $attribute->get_name();
				if ( '' === $name ) {
					continue;
				}
				$this->add( $doc, 'attributes', wc_attribute_label( $name, $product ) . ': ' . $product->get_attribute( $name ) );
				$doc->fields[ array_key_last( $doc->fields ) ] += array( 'attribute_name' => $name, 'variation_axis' => $variable && $attribute->get_variation() );
			}
		}
		if ( wc_product_dimensions_enabled() && $product->has_dimensions() ) {
			$this->add( $doc, 'dimensions', Chunker::html_to_text( wc_format_dimensions( $product->get_dimensions( false ) ) ) );
		}
		if ( wc_product_weight_enabled() && $product->has_weight() ) {
			$this->add( $doc, 'weight', Chunker::html_to_text( wc_format_weight( $product->get_weight() ) ) );
		}
	}

	/**
	 * Preserve literal measurements such as "<50 cm" when stripping markup.
	 */
	private function discussion_text( string $html ): string {
		return Chunker::html_to_text( (string) preg_replace( '/<(?=[0-9])/', '&lt;', $html ) );
	}

	/**
	 * Include rated legacy comments, never replies, order notes or unrelated discussions.
	 * Join names to reviews by comment ID without attaching account or contact details.
	 */
	private function reviews( WC_Product $product, Document $doc ): void {
		if ( 'yes' !== get_option( 'woocommerce_enable_reviews' ) || ! $product->get_reviews_allowed() ) {
			return;
		}
		$comments = get_comments(
			array(
				'post_id'  => $product->get_id(),
				'status'   => 'approve',
				'parent'   => 0,
				'type__in' => array( 'review', 'comment', '' ),
				'orderby'  => 'comment_ID',
				'order'    => 'ASC',
			)
		);
		$count   = 0;
		$ratings = array();
		foreach ( $comments as $comment ) {
			$id     = (int) $comment->comment_ID;
			$rating = (int) get_comment_meta( $id, 'rating', true );
			if ( 'review' !== $comment->comment_type && ( ! in_array( $comment->comment_type, array( '', 'comment' ), true ) || $rating < 1 || $rating > 5 ) ) {
				continue;
			}
			++$count;
			$parts = array( 'Review ' . $id, substr( $comment->comment_date, 0, 10 ) );
			if ( wc_review_ratings_enabled() && $rating >= 1 && $rating <= 5 ) {
				$ratings[] = $rating;
				$parts[]   = $rating . '/5';
			}
			if ( 'yes' === get_option( 'woocommerce_review_rating_verification_label' ) && get_comment_meta( $id, 'verified', true ) ) {
				$parts[] = 'Verified purchase';
			}
			$text    = $this->discussion_text( $comment->comment_content );
			$parts[] = $text;
			$this->add( $doc, 'review', implode( ' | ', $parts ) );
			$doc->fields[ array_key_last( $doc->fields ) ]['review_text'] = $text;
			$name = trim( wp_strip_all_tags( get_comment_author( $comment ) ) );
			if ( '' !== $name && ! str_contains( $name, '@' ) ) {
				$this->add( $doc, 'review_author', 'Review ' . $id . ': ' . $name );
			}
		}
		$this->add( $doc, 'review_count', (string) $count );
		if ( $ratings ) {
			$this->add( $doc, 'average_rating', (string) round( array_sum( $ratings ) / count( $ratings ), 2 ) );
		}
	}

	/**
	 * Only link answers beneath a published question on this same product.
	 */
	private function questions( int $product_id, Document $doc ): void {
		$args = array(
			'post_type'      => 'question_answer',
			'post_status'    => 'publish',
			'has_password'   => false,
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		);
		$questions = array();
		foreach ( get_posts( $args + array( 'post_parent' => $product_id ) ) as $question ) {
			if ( 'question' === get_post_meta( $question->ID, '_ywqa_type', true ) ) {
				$questions[ $question->ID ] = $this->discussion_text( $question->post_content );
			}
		}
		if ( ! $questions ) {
			return;
		}

		// YITH reads by parent. The copied product ID on replies can lag behind a moved question.
		$answers = array();
		foreach ( get_posts( $args + array( 'post_parent__in' => array_keys( $questions ) ) ) as $answer ) {
			if ( 'answer' === get_post_meta( $answer->ID, '_ywqa_type', true ) ) {
				$answers[ $answer->post_parent ][] = $this->discussion_text( $answer->post_content );
			}
		}
		foreach ( $questions as $id => $question ) {
			$text = 'Q: ' . $question;
			foreach ( $answers[ $id ] ?? array() as $answer ) {
				$text .= "\nA: " . $answer;
			}
			$this->add( $doc, 'question_answer', $text );
		}
	}
}
