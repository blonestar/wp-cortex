<?php
/**
 * Administrator-authored visitor knowledge and repeatable test cases.
 *
 * @package WPCortex
 */

namespace WPCortex\Knowledge;

use WPCortex\Chat\Tools\Public\ContactConsent;
use WPCortex\Search\SearchService;
use WPCortex\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Small, non-autoloaded collections. Never put drafts or instructions into site search.
 */
final class Library {

	public const ENTRIES = 'wp_cortex_knowledge';
	public const TESTS   = 'wp_cortex_knowledge_tests';

	/**
	 * Rows keyed by UUID. Writes are serialized by the knowledge controller.
	 */
	public static function rows( string $option = self::ENTRIES ): array {
		return (array) get_option( $option, array() );
	}

	/**
	 * Validate plain text. Never truncate an instruction or change its meaning silently.
	 */
	public static function text( array $input, string $field ): string {
		return is_string( $input[ $field ] ?? null ) ? trim( sanitize_textarea_field( $input[ $field ] ) ) : '';
	}

	/**
	 * Save, delete, or record a test result. Reject stale edits from another tab.
	 *
	 * @return array|WP_Error
	 */
	public static function save( string $option, array $data, bool $delete = false, ?array $result = null ) {
		$rows = self::rows( $option );
		$id   = self::text( $data, 'id' );
		$old  = $rows[ $id ] ?? null;
		if ( ( '' !== $id || $delete || $result ) && ( ! $old || $old['revision'] !== ( $data['revision'] ?? null ) ) ) {
			return new WP_Error( 'stale', __( 'This item changed. Reload before editing it again.', 'wp-cortex' ), array( 'status' => 409 ) );
		}

		if ( $delete ) {
			unset( $rows[ $id ] );
		} else {
			if ( ! $old && count( $rows ) >= 200 ) {
				return new WP_Error( 'full', __( 'This collection is limited to 200 items.', 'wp-cortex' ), array( 'status' => 409 ) );
			}
			$id  = $old ? $id : wp_generate_uuid4();
			$row = array(
				'id'       => $id,
				'title'    => self::text( $data, 'title' ),
				'updated'  => current_time( 'mysql' ),
				'revision' => wp_generate_uuid4(),
			);
			if ( '' === $row['title'] || mb_strlen( $row['title'] ) > 160 ) {
				return new WP_Error( 'title', __( 'Enter a title of up to 160 characters.', 'wp-cortex' ), array( 'status' => 400 ) );
			}
			if ( self::ENTRIES === $option ) {
				$row['type']   = self::text( $data, 'type' );
				$row['text']   = self::text( $data, 'text' );
				$row['active'] = true === ( $data['active'] ?? false );
				if ( ! in_array( $row['type'], array( 'information', 'instruction', 'rule' ), true ) || '' === $row['text'] || mb_strlen( $row['text'] ) > 4000 ) {
					return new WP_Error( 'entry', __( 'Choose a type and enter up to 4,000 characters.', 'wp-cortex' ), array( 'status' => 400 ) );
				}
			} else {
				foreach ( array( 'question' => 500, 'expected' => 300, 'forbidden' => 300, 'source' => 500 ) as $key => $limit ) {
					$row[ $key ] = self::text( $data, $key );
					if ( mb_strlen( $row[ $key ] ) > $limit ) {
						return new WP_Error( 'length', __( 'Shorten the test fields.', 'wp-cortex' ), array( 'status' => 400 ) );
					}
				}
				if ( '' === $row['question'] || '' === $row['expected'] ) {
					return new WP_Error( 'case', __( 'Enter a question and an expected phrase.', 'wp-cortex' ), array( 'status' => 400 ) );
				}
				if ( $result ) {
					$row['previous'] = $old['latest'] ?? null;
					$row['latest']   = $result;
				}
			}
			$rows[ $id ] = $row;
			if ( self::ENTRIES === $option && mb_strlen( implode( "\n", array_column( self::rules( $rows ), 'text' ) ) ) > 12000 ) {
				return new WP_Error( 'length', __( 'Active instructions and business rules exceed 12,000 characters. Shorten or deactivate an entry.', 'wp-cortex' ), array( 'status' => 400 ) );
			}
		}

		if ( ! update_option( $option, $rows, false ) ) {
			return new WP_Error( 'write', __( 'Could not save changes.', 'wp-cortex' ), array( 'status' => 503 ) );
		}

		if ( self::ENTRIES === $option && $old ) {
			$cache = get_option( 'wp_cortex_knowledge_vectors', array() );
			if ( isset( $cache[ $id ] ) ) {
				unset( $cache[ $id ] );
				update_option( 'wp_cortex_knowledge_vectors', $cache, false );
			}
		}

		return $rows[ $id ] ?? array( 'deleted' => true );
	}

	/**
	 * Select only active entries of one kind.
	 */
	public static function active( array $entries, string $type ): array {
		return array_filter( $entries, static fn( $entry ) => $entry['active'] && $type === $entry['type'] );
	}

	/**
	 * Standing guidance is never returned as a factual search result.
	 */
	public static function rules( array $rows ): array {
		return self::active( $rows, 'instruction' ) + self::active( $rows, 'rule' );
	}

	/**
	 * Include the existing visitor rules in diagnostic views without duplicating the prompt.
	 */
	public static function with_custom_instructions( array $rows ): array {
		$custom = trim( (string) Settings::get( 'public_chat_instructions' ) );
		if ( '' !== $custom ) {
			$rows['custom'] = array(
				'id'       => 'custom',
				'active'   => true,
				'revision' => md5( $custom ),
				'title' => __( 'Visitor chat custom instructions', 'wp-cortex' ),
				'text'  => $custom,
				'type'  => 'instruction',
			);
		}
		return $rows;
	}

	/**
	 * Normalize accents, punctuation and case for local matches.
	 */
	public static function normalize( string $text ): string {
		return trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', mb_strtolower( remove_accents( $text ) ) ) );
	}

	/**
	 * Match common inflections without a language-specific dictionary.
	 */
	public static function words( string $text, bool $stem = true ): array {
		$words = array();
		$ignore = array( 'and', 'the', 'for', 'which', 'why', 'would', 'there', 'could', 'from', 'this', 'that', 'are', 'what', 'how', 'does', 'can', 'you', 'your', 'with', 'koji', 'kako', 'kada', 'koliko', 'sta', 'ima', 'ili', 'redacted' );
		foreach ( explode( ' ', self::normalize( $text ) ) as $word ) {
			if ( ( mb_strlen( $word ) >= 3 && ! in_array( $word, $ignore, true ) ) || is_numeric( $word ) ) {
				$words[ $stem ? mb_substr( $word, 0, 6 ) : $word ] = true;
			}
		}
		return $words;
	}

	/**
	 * Read only matching revisions and signatures. A changed entry cannot reuse stale facts.
	 */
	public static function vector( array $row ): ?string {
		if ( ! Settings::get( 'embeddings_enabled' ) ) {
			return null;
		}
		$cache = get_option( 'wp_cortex_knowledge_vectors', array() );
		$item  = $cache[ $row['id'] ] ?? null;
		return $item && $item['key'] === $row['revision'] . Settings::embedding_signature()
			? base64_decode( $item['data'] ) : null;
	}

	/**
	 * Rank approved facts separately from pages. Reuse the page query vector when available.
	 */
	public static function match( string $query, ?SearchService $service = null, string $mode = 'keyword', array &$terms_cache = array() ): array {
		$rows = self::active( self::rows(), 'information' );
		if ( ! $rows ) {
			return array();
		}
		$terms = self::words( $query );
		$ranks = array();
		$query_vector = null;
		foreach ( $rows as $id => $row ) {
			$vector = $service && 'keyword' !== $mode ? self::vector( $row ) : null;
			if ( $vector ) {
				$query_vector ??= $service->embed_query( $query );
			}
			$score = 0;
			if ( 'semantic' !== $mode || ! $vector || ! $query_vector ) {
				$terms_cache[ $id ] ??= array( self::words( $row['title'] ), self::words( $row['text'] ) );
				$score = 3 * count( array_intersect_key( $terms_cache[ $id ][0], $terms ) )
					+ count( array_intersect_key( $terms_cache[ $id ][1], $terms ) );
			}
			if ( $vector && $query_vector ) {
				$similarity = SearchService::similarity( $query_vector, $vector );
				if ( $similarity > 0.3 ) {
					$score += 3 * $similarity;
				}
			}
			if ( $score > 0 ) {
				$ranks[ $id ] = $score;
			}
		}
		arsort( $ranks );
		$result = array();
		foreach ( array_slice( $ranks, 0, 4, true ) as $id => $score ) {
			$result[ $id ] = $rows[ $id ];
		}
		return $result;
	}

	/**
	 * Redact common identifiers before conversation analysis or query tracing.
	 */
	public static function redact( string $text, array $contact = array() ): string {
		unset( $contact['request'] );
		foreach ( $contact as $field => $value ) {
			if ( is_string( $value ) && mb_strlen( $value ) > 1 ) {
				if ( in_array( $field, array( 'first_name', 'last_name' ), true ) ) {
					$text = preg_replace( '~(?<![\p{L}\p{M}\p{N}])' . preg_quote( $value, '~' ) . '(?![\p{L}\p{M}\p{N}])~iu', '[redacted]', $text );
				} else {
					$text = str_ireplace( $value, '[redacted]', $text );
				}
			}
		}
		$number   = ContactConsent::PHONE;
		$amount   = '[1-9]\d{0,2}(?:[. ]?\d{3})?';
		$price    = '\b' . $amount . '(?:\h*[-–—]\h*' . $amount . ')?\b';
		$currency = '(?:RSD|EUR|din(?:ara)?|дин(?:ара)?|€)';
		$priced   = '(?:' . $currency . '\h*' . $price . '|' . $price . '\h*' . $currency . ')';
		// A complete number can be followed directly by a separate price.
		$phone = '~' . $priced . '(*SKIP)(*F)|' . $number . '(?=\h+[1-9]\d{2}[. ]?\d{3}\h*' . $currency . ')|' . $number . '~iu';
		return (string) preg_replace(
			array(
				'~(?:https?://|www\.)\S+~iu',
				'/\S+@\S+/u',
				ContactConsent::EMAIL,
				$phone,
				'/\b(?:\d{1,3}\.){3}\d{1,3}\b/',
				'~\b(?:[\p{L}\p{N}][\p{L}\p{N}-]*\.(?!(?:koja|koji|koliko|kako|gde|šta|imate|која|који|колико|како|где|шта|имате)\s))+(?:xn--[a-z0-9-]+|\p{L}{2,63})\b(?::\d+)?(?:[/?#]\S*)?~iu',
			),
			'[redacted]',
			$text
		);
	}
}
