<?php
/**
 * Bounded document responses for the admin and visitor tools.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * Format a document already read from the caller's own index.
 */
final class DocumentPreview {

	/**
	 * Keep product facts ahead of repeated fields. Fit whole rows within the
	 * admin agent's JSON limit so a partial number cannot look like a price.
	 */
	public static function build( array $doc, array $metadata, bool $public ): array {
		$product   = 'product' === $doc['subtype'];
		$result    = $metadata + array(
			'fields'    => array(),
			'content'   => array(),
			'truncated' => false,
		);
		$remaining = $public ? 5000 : 6000;
		$counts    = array();
		if ( $product ) {
			$bytes = ChatAgent::MAX_PAYLOAD_CHARS - strlen( (string) wp_json_encode( $result ) );
			$first = array( 'sku', 'price', 'currency', 'regular_price', 'sale_price', 'stock_status', 'dimensions', 'weight', 'average_rating', 'review_count' );
			$facts = array();
			$other = array();
			foreach ( $doc['fields'] as $field ) {
				if ( 'woocommerce' === $field['source'] && in_array( $field['name'], $first, true ) ) {
					$facts[] = $field;
				} else {
					$other[] = $field;
				}
			}
			$doc['fields'] = array_merge( $facts, $other );

			// Reserve the first complete content row before optional fields consume the budget.
			$reserve = 0;
			$chunk   = $doc['chunks'][0] ?? null;
			if ( $chunk && mb_strlen( $chunk['content'] ) <= $remaining ) {
				$reserve = strlen( (string) wp_json_encode( self::content_row( $chunk['heading'], $chunk['content'], $public ) ) ) + 1;
			}
		}

		foreach ( $doc['fields'] as $index => $field ) {
			$name = $field['name'];
			if ( $public ) {
				unset( $field['source'] );
			}
			if ( $product ) {
				$counts[ $name ] = ( $counts[ $name ] ?? 0 ) + 1;
				if ( $counts[ $name ] > 10 && in_array( $name, array( 'review', 'review_author', 'question_answer' ), true ) ) {
					$result['truncated'] = true;
					continue;
				}
				if ( count( $result['fields'] ) >= 80 ) {
					$result['truncated'] = true;
					break;
				}
				$size      = strlen( (string) wp_json_encode( $field ) ) + 1;
				$available = $index >= count( $facts ) && $reserve <= $bytes ? $bytes - $reserve : $bytes;
				if ( $size > $available ) {
					$result['truncated'] = true;
					continue;
				}
				$bytes -= $size;
			} elseif ( $public && mb_strlen( $field['value'] ) > 300 ) {
				$field['value']      = mb_substr( $field['value'], 0, 300 );
				$result['truncated'] = true;
			}
			$result['fields'][] = $field;
		}

		foreach ( $doc['chunks'] as $chunk ) {
			$text = (string) $chunk['content'];
			if ( $remaining <= 0 || ( $product && mb_strlen( $text ) > $remaining ) ) {
				$result['truncated'] = true;
				break;
			}
			if ( mb_strlen( $text ) > $remaining ) {
				$text                = mb_substr( $text, 0, $remaining );
				$result['truncated'] = true;
			}
			$row = self::content_row( $chunk['heading'], $text, $public );
			if ( $product ) {
				$bytes -= strlen( (string) wp_json_encode( $row ) ) + 1;
				if ( $bytes < 0 ) {
					$result['truncated'] = true;
					break;
				}
			}
			$remaining          -= mb_strlen( $text );
			$result['content'][] = $row;
		}

		return $result;
	}

	/**
	 * Use the same keys for the byte estimate and the actual tool response.
	 */
	private static function content_row( string $heading, string $text, bool $public ): array {
		return array(
			( $public ? 'section' : 'heading' ) => $heading,
			( $public ? 'text' : 'content' )    => $text,
		);
	}
}
