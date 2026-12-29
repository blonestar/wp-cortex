<?php
/**
 * Product-specific ThemeComplete Extra Product Options.
 *
 * @package WPCortex
 */

namespace WPCortex\Indexing\Extractors;

use WP_Post;
use WPCortex\Indexing\Chunker;
use WPCortex\Indexing\Document;

defined( 'ABSPATH' ) || exit;

/**
 * Use the plugin's resolved product and category assignments, not raw builder data.
 */
final class ThemeCompleteExtractor implements Extractor, DescribesFields {

	public function is_available(): bool {
		return function_exists( 'THEMECOMPLETE_EPO' ) && function_exists( 'wc_get_product' );
	}

	public function fields_label(): string {
		return __( 'ThemeComplete Extra Product Options', 'wp-cortex' );
	}

	public function fields(): array {
		return array(
			'themecomplete:options' => array(
				'label'      => __( 'Product choices, material descriptions and fixed surcharges', 'wp-cortex' ),
				'public'     => false,
				'post_types' => array( 'product' ),
			),
		);
	}

	/**
	 * Resolve forms as a guest with a separate cache key from the storefront.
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
			$epo = THEMECOMPLETE_EPO();
			if ( ! is_callable( array( $epo, 'get_product_tm_epos' ) ) || ! is_callable( array( $epo, 'set_tm_meta' ) ) ) {
				return;
			}
			// The plugin checks role overrides before loading the next product's settings.
			$epo->set_tm_meta( $post->ID );
			// Disabled controls still occupy their position in conditional rules.
			$data = $epo->get_product_tm_epos( $post->ID, 'cortex', true, false );
			foreach ( $data['global'] ?? array() as $forms ) {
				foreach ( $forms as $form ) {
					foreach ( $form['sections'] ?? array() as $section ) {
						if ( ! empty( $section['sections_logic'] ) ) {
							continue;
						}
						foreach ( $section['elements'] ?? array() as $element ) {
							$this->choices( $element, $section, $doc, $product );
						}
					}
				}
			}
		} finally {
			wp_set_current_user( $user );
		}
	}

	/**
	 * A swatch group may depend on one material selected in the same section.
	 * Omit conditions we cannot describe faithfully, including hidden choices.
	 */
	private function choices( array $element, array $section, Document $doc, \WC_Product $product ): void {
		if ( empty( $element['enabled'] ) || ! empty( $element['hide'] ) || empty( $element['options'] )
			|| ! in_array( $element['type'] ?? '', array( 'select', 'radio', 'checkbox' ), true ) ) {
			return;
		}

		$label = Chunker::html_to_text( (string) ( $element['label'] ?? '' ) );
		if ( ! empty( $element['logic'] ) ) {
			$logic  = json_decode( $element['logicrules'] ?? '', true );
			$groups = $logic['rules'] ?? array();
			$rule   = $groups[0][0] ?? array();
			if ( ! isset( $rule['element'], $rule['value'], $rule['section'], $section['sections_uniqid'] )
				|| 1 !== count( $groups ) || 1 !== count( $groups[0] ) || 'show' !== ( $logic['toggle'] ?? '' )
				|| 'is' !== ( $rule['operator'] ?? '' ) || $section['sections_uniqid'] !== $rule['section'] ) {
				return;
			}
			$parent = $section['elements'][ $rule['element'] ] ?? array();
			if ( empty( $parent['enabled'] ) || ! empty( $parent['hide'] ) || ! empty( $parent['logic'] ) || ! is_string( $rule['value'] ) ) {
				return;
			}

			$value = rawurldecode( $rule['value'] );
			$title = '';
			foreach ( $parent['options'] ?? array() as $key => $option ) {
				// ThemeComplete stores escaped_value_index => display label.
				$raw = preg_replace( '/_[0-9]+$/', '', (string) $key );
				if ( html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === $value ) {
					$title = Chunker::html_to_text( (string) $option );
					break;
				}
			}
			if ( '' === $title ) {
				return;
			}
			$label = $title . ' → ' . $label;
		}

		$choices = array();
		foreach ( $element['options'] as $key => $option ) {
			$text = Chunker::html_to_text( (string) $option );
			if ( '' === $text ) {
				continue;
			}

			// ThemeComplete localizes price_rules for display, but keeps raw amounts in rules.
			$prices = (array) ( $element['rules'][ $key ] ?? $element['rules'][0] ?? array() );
			$types  = (array) ( $element['price_rules_type'][ $key ] ?? $element['price_rules_type'][0] ?? array() );
			$price  = $prices[0] ?? '';
			// A variation override or a formula cannot be quoted as one fixed amount.
			if ( array_diff_key( $prices, array( 0 => true ) ) || array_filter( $types ) || ( '' !== $price && ! is_numeric( $price ) ) ) {
				$text .= ' (price depends on configuration)';
			} elseif ( 0.0 !== (float) $price ) {
				if ( ! empty( $element['hide_amount'] ) ) {
					$text .= ' (price not displayed)';
				} else {
					$amount = wc_get_price_to_display( $product, array( 'price' => abs( (float) $price ) ) );
					$text  .= ' (' . ( $price > 0 ? '+' : '-' ) . $amount . ' ' . get_woocommerce_currency() . ')';
				}
			}
			$choices[] = $text;
		}
		if ( $choices ) {
			$details = Chunker::html_to_text( (string) ( $element['description'] ?? '' ) );
			$value   = implode( '; ', $choices );
			$doc->add_field( 'themecomplete', 'options', $label . ': ' . $value );
			$doc->add_section( $label, htmlspecialchars( $details . "\n" . $value, ENT_QUOTES, 'UTF-8' ), false, 'themecomplete:options' );
		}
	}
}
