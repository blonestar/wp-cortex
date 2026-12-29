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

	/**
	 * Do not offer hidden catalog items, including during a pending sync.
	 */
	public static function visible( int $id ): bool {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return true;
		}

		$user = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			$product = wc_get_product( $id );
			// Core is_visible() selects either catalog or search using the current request.
			// Workers and REST requests serve both. Keep the stock and extension vetoes.
			if ( ! $product || 'publish' !== $product->get_status() || 'hidden' === $product->get_catalog_visibility()
				|| ( method_exists( $product, 'is_publicly_viewable' ) && ! $product->is_publicly_viewable() )
				|| ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) && ! $product->is_in_stock() ) ) {
				return false;
			}
			return (bool) apply_filters( 'woocommerce_product_is_visible', true, $id );
		} finally {
			wp_set_current_user( $user );
		}
	}

	public function fields_label(): string {
		return __( 'WooCommerce', 'wp-cortex' );
	}

	public function fields(): array {
		$labels = array(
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
		if ( $product->is_type( 'variable' ) ) {
			$prices = array();
			foreach ( $product->get_available_variations( 'objects' ) as $variation ) {
				if ( ! $variation->variation_is_visible() || '' !== get_post_field( 'post_password', $variation->get_id() ) ) {
					continue;
				}
				$price    = wc_get_price_to_display( $variation );
				$prices[] = $price;
				$sku      = wc_product_sku_enabled() && '' !== $variation->get_sku( 'edit' ) ? $variation->get_sku() : '';
				if ( '' !== $sku ) {
					// Inherits the variations field policy, including its private default.
					$doc->add_field( 'woocommerce', 'variations.sku', $sku );
				}
				$details = array(
					Chunker::html_to_text( wc_get_formatted_variation( $variation, true ) ),
					'' !== $sku ? 'SKU ' . $sku : '',
					$price . ' ' . get_woocommerce_currency(),
					$variation->get_stock_status(),
				);
				$this->add( $doc, 'variations', implode( ' | ', array_filter( $details ) ) );
			}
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

		foreach ( $product->get_attributes() as $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute && $attribute->get_visible() ) {
				$name = $attribute->get_name();
				$this->add( $doc, 'attributes', wc_attribute_label( $name, $product ) . ': ' . $product->get_attribute( $name ) );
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
			$parts[] = $this->discussion_text( $comment->comment_content );
			$this->add( $doc, 'review', implode( ' | ', $parts ) );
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
