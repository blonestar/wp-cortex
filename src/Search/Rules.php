<?php
/**
 * Site-local search configuration and editorial judgments.
 *
 * @package WPCortex
 */

namespace WPCortex\Search;

defined( 'ABSPATH' ) || exit;

final class Rules {

	public const OPTION = 'wp_cortex_search';
	public const EDITOR = 'wp_cortex_search_editor';
	public const PROFILES = array(
		'shop'     => array( 100, 95, 90, 85, 75, 70, 40, 20, 5 ),
		'blog'     => array( 100, 95, 65, 80, 55, 35, 75, 60, 5 ),
		'docs'     => array( 100, 95, 85, 80, 50, 40, 60, 75, 0 ),
		'business' => array( 100, 95, 70, 85, 60, 55, 70, 45, 5 ),
	);
	public const FIELDS = array( 'sku', 'title', 'model', 'alias', 'category', 'attributes', 'excerpt', 'body', 'review' );
	public const ACTIONS = array( 'add', 'pin', 'boost', 'demote', 'exclude', 'link', 'alias', 'product_name' );

	/** Published configuration, independent of the private working copy. */
	public static function current(): array {
		return get_option( self::OPTION, array() )['live'] ?? self::clean( array() );
	}

	/** Keep large judgments off the front end. Read the original combined option until the next save. */
	public static function workspace(): array {
		return get_option( self::EDITOR, array() ) + get_option( self::OPTION, array() );
	}

	/** Preserve rule indices so the playground can replace exactly the targets used in ranking. */
	public static function matching( string $normalized, array $rules ): array {
		return array_filter( $rules, static fn( $rule ) => Normalizer::text( $rule['query'] ) === $normalized );
	}

	/** Reject ambiguous rules before saving them. Never retain arbitrary model output. */
	public static function clean( array $input ): array {
		$profile = sanitize_key( $input['profile'] ?? 'shop' );
		$profile = isset( self::PROFILES[ $profile ] ) ? $profile : 'shop';
		$config  = array(
			'profile'  => $profile,
			'mode'     => in_array( $input['mode'] ?? '', array( 'hybrid', 'semantic' ), true ) ? $input['mode'] : 'keyword',
			'days'     => min( 90, max( 1, (int) ( $input['days'] ?? 30 ) ) ),
			'budget'   => min( 500, max( 1, (int) ( $input['budget'] ?? 25 ) ) ),
			'weights'  => array(),
			'rules'    => array(),
			'synonyms' => array(),
		);
		foreach ( array( 'enabled', 'stats', 'events', 'ai', 'weekly', 'stock', 'popularity', 'featured' ) as $flag ) {
			$config[ $flag ] = true === ( $input[ $flag ] ?? false );
		}
		foreach ( self::FIELDS as $i => $field ) {
			$config['weights'][ $field ] = max( 0, min( 100, (int) ( $input['weights'][ $field ] ?? self::PROFILES[ $profile ][ $i ] ) ) );
		}
		$seen = array();
		foreach ( array( 'synonyms', 'rules' ) as $key ) {
			if ( ! is_array( $input[ $key ] ?? array() ) || count( $input[ $key ] ?? array() ) > 500 ) {
				throw new \InvalidArgumentException( __( 'Use up to 500 entries per list.', 'wp-cortex' ) );
			}
			foreach ( $input[ $key ] ?? array() as $row ) {
				$query  = self::phrase( $row['query'] ?? '' );
				$action = sanitize_key( $row['action'] ?? '' );
				if ( 'synonyms' === $key ) {
					$target = self::phrase( $row['target'] ?? '' );
					if ( ! in_array( $action, array( 'one', 'both', 'correct' ), true ) ) {
						throw new \InvalidArgumentException( __( 'Invalid synonym type.', 'wp-cortex' ) );
					}
					$config[ $key ][] = compact( 'query', 'action', 'target' );
					continue;
				}
				$id       = 'product_name' === $action ? 0 : absint( $row['id'] ?? 0 );
				$category = $id || 'product_name' === $action ? '' : self::phrase( $row['category'] ?? '' );
				$identity = Normalizer::text( $query ) . '|' . $id . '|' . Normalizer::text( $category );
				if ( ! in_array( $action, self::ACTIONS, true ) || ( ! $id && ! in_array( $action, array( 'boost', 'demote', 'exclude', 'product_name' ), true ) ) ) {
					throw new \InvalidArgumentException( __( 'Choose a valid target for this rule.', 'wp-cortex' ) );
				}
				if ( isset( $seen[ $identity ] ) || ( in_array( $action, array( 'pin', 'link' ), true ) && isset( $seen[ $action ][ Normalizer::text( $query ) ] ) ) ) {
					throw new \InvalidArgumentException( __( 'Conflicting rules. Use one action per target, one pin and one fallback per query.', 'wp-cortex' ) );
				}
				$seen[ $identity ] = true;
				$seen[ $action ][ Normalizer::text( $query ) ] = true;
				$config[ $key ][] = compact( 'query', 'action', 'id', 'category' );
			}
		}
		return $config;
	}

	/** Keep the original text for editing and exact SKU tests. */
	public static function phrase( string $text ): string {
		$text = trim( sanitize_text_field( $text ) );
		if ( '' === Normalizer::text( $text ) || mb_strlen( $text ) > 120 ) {
			throw new \InvalidArgumentException( __( 'Enter a search phrase of 1–120 characters.', 'wp-cortex' ) );
		}
		return $text;
	}

	/** Apply whole phrases in one pass. Never expand an expansion. */
	public static function variants( string $query, array $synonyms ): array {
		$variants = array( $query );
		foreach ( $synonyms as $row ) {
			$from  = Normalizer::text( $row['query'] );
			$to    = Normalizer::text( $row['target'] );
			$pairs = array( array( $from, $to ) );
			if ( 'both' === $row['action'] ) {
				$pairs[] = array( $to, $from );
			}
			foreach ( $pairs as list( $source, $target ) ) {
				if ( str_contains( " $query ", " $source " ) ) {
					$value = trim( str_replace( " $source ", " $target ", " $query " ) );
					if ( 'correct' === $row['action'] ) {
						return array( $value );
					}
					$variants[] = $value;
				}
			}
		}
		return array_slice( array_unique( $variants ), 0, 12 );
	}
}
