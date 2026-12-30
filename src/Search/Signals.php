<?php
/**
 * Bounded local counters. Only short-lived signed references travel with result links.
 *
 * @package WPCortex
 */

namespace WPCortex\Search;

use WPCortex\Storage\Lock;

defined( 'ABSPATH' ) || exit;

final class Signals {

	private const OPTION = 'wp_cortex_search_stats';
	private const SESSION = 'wp_cortex_search_click';

	/** Optional attribution in the current WooCommerce session. */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'click' ) );
		add_action( 'woocommerce_add_to_cart', array( self::class, 'cart' ), 10, 2 );
		add_action( 'woocommerce_thankyou', array( self::class, 'purchase' ) );
	}

	/** Drop likely contact details before normalization, retention or external analysis. */
	public static function safe( string $query ): bool {
		return mb_strlen( $query ) <= 100 && ! preg_match( '~@|https?://|www\.|(?:\d[\s()+.-]*){7}|[/?=&]~iu', $query );
	}

	/** Individual interactions require affirmative consent from the site's consent API. */
	private static function consent(): bool {
		return ! is_user_logged_in() && function_exists( 'wp_has_consent' ) && wp_has_consent( 'statistics' );
	}

	/** Record a normalized query without IP, account, session or request URL. */
	public static function record( string $raw, array $ids ): void {
		$config = Rules::current();
		if ( ! $config['enabled'] || ! $config['stats'] || is_user_logged_in() || ! self::safe( $raw ) || ( function_exists( 'wp_has_consent' ) && ! wp_has_consent( 'statistics' ) ) ) {
			return;
		}
		$query = Normalizer::text( $raw );
		if ( '' === $query || ! self::increment( $query, $ids ? 'found' : 'empty' ) || ! $config['events'] || ! self::consent() ) {
			return;
		}
		$expires = time() + 1800;
		$key     = wp_hash( $query );
		$decorate = static function ( $url, $post ) use ( $ids, $expires, $key ) {
			$id = is_object( $post ) ? $post->ID : (int) $post;
			if ( ! in_the_loop() || ! in_array( $id, $ids, true ) || wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
				return $url;
			}
			$token = "$key.$expires.$id";
			return add_query_arg( 'cortex_ref', $token . '.' . wp_hash( $token ), $url );
		};
		foreach ( array( 'post_link', 'post_type_link', 'page_link' ) as $filter ) {
			add_filter( $filter, $decorate, 10, 2 );
		}
	}

	/** Resolve a signed reference only for the page it was issued for. */
	public static function click(): void {
		if ( ! isset( $_GET['cortex_ref'] ) || ! is_string( $_GET['cortex_ref'] ) || ! is_singular() || ! self::consent() ) {
			return;
		}
		$parts = explode( '.', sanitize_text_field( wp_unslash( $_GET['cortex_ref'] ) ) );
		if ( 4 !== count( $parts ) ) {
			return;
		}
		list( $key, $expires, $id, $mac ) = $parts;
		if ( time() > (int) $expires || (int) $id !== get_queried_object_id() || ! hash_equals( wp_hash( "$key.$expires.$id" ), $mac ) ) {
			return;
		}
		foreach ( self::overview() as $row ) {
			if ( wp_hash( $row['query'] ) !== $key ) {
				continue;
			}
			if ( function_exists( 'WC' ) && WC()->session && 'product' === get_post_type( $id ) ) {
				$previous = WC()->session->get( self::SESSION );
				if ( ( $previous['mac'] ?? '' ) === $mac ) {
					return;
				}
				WC()->session->set( self::SESSION, compact( 'key', 'expires', 'id', 'mac' ) );
				WC()->session->set_customer_session_cookie( true );
			}
			self::increment( $row['query'], 'clicks', (int) $id );
			break;
		}
	}

	/** Attribute only the clicked parent product. */
	public static function cart( $cart_key, $id ): void {
		self::conversion( array( (int) $id ), 'carts' );
	}

	/** A return to the thank-you page counts once, only after payment. */
	public static function purchase( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order && $order->is_paid() ) {
			self::conversion( array_map( static fn( $item ) => $item->get_product_id(), $order->get_items() ), 'purchases' );
		}
	}

	/** Consume each stage once. Store no query text or order details in the session. */
	private static function conversion( array $ids, string $event ): void {
		if ( ! WC()->session || ! self::consent() ) {
			return;
		}
		$ref = WC()->session->get( self::SESSION );
		if ( ! $ref || time() > $ref['expires'] || ! empty( $ref[ $event ] ) || ! in_array( (int) $ref['id'], $ids, true ) ) {
			return;
		}
		foreach ( self::overview() as $row ) {
			if ( wp_hash( $row['query'] ) === $ref['key'] ) {
				self::increment( $row['query'], $event, (int) $ref['id'] );
				$ref[ $event ] = true;
				WC()->session->set( self::SESSION, $ref );
				break;
			}
		}
	}

	/** Keep a bounded daily series per query, fail open under contention. */
	private static function increment( string $query, string $event, int $id = 0 ): bool {
		if ( ! Lock::acquire( self::OPTION ) ) {
			return false;
		}
		try {
			wp_cache_delete( self::OPTION, 'options' );
			$rows = get_option( self::OPTION, array() );
			$day  = gmdate( 'Y-m-d' );
			$key  = $event . ':' . $id;
			// Evict the least recently used phrase, not the first one ever seen.
			$series = $rows[ $query ] ?? array();
			unset( $rows[ $query ] );
			$series[ $day ][ $key ] = ( $series[ $day ][ $key ] ?? 0 ) + 1;
			$rows[ $query ] = $series;
			return update_option( self::OPTION, array_slice( $rows, -500, null, true ), false );
		} finally {
			Lock::release( self::OPTION );
		}
	}

	/** Expire whole days, even for a query that keeps recurring. */
	public static function purge(): void {
		if ( ! Lock::acquire( self::OPTION, 1 ) ) {
			return;
		}
		try {
			wp_cache_delete( self::OPTION, 'options' );
			$rows = get_option( self::OPTION, array() );
			$cut  = gmdate( 'Y-m-d', time() - ( Rules::current()['days'] - 1 ) * DAY_IN_SECONDS );
			foreach ( $rows as $query => $days ) {
				$rows[ $query ] = array_filter( $days, static fn( $day ) => $day >= $cut, ARRAY_FILTER_USE_KEY );
			}
			update_option( self::OPTION, array_filter( $rows ), false );
		} finally {
			Lock::release( self::OPTION );
		}
	}

	/** Group counts and recommend only a reviewable boost after repeated conversions. */
	public static function overview(): array {
		$rows = array();
		$cut  = gmdate( 'Y-m-d', time() - ( Rules::current()['days'] - 1 ) * DAY_IN_SECONDS );
		foreach ( get_option( self::OPTION, array() ) as $query => $days ) {
			$row = array( 'query' => (string) $query, 'found' => 0, 'empty' => 0, 'clicks' => 0, 'carts' => 0, 'purchases' => 0 );
			$votes  = array();
			$clicks = array();
			foreach ( $days as $day => $counts ) {
				if ( $day < $cut ) {
					continue;
				}
				foreach ( $counts as $key => $count ) {
					list( $event, $id ) = explode( ':', $key );
					$row[ $event ] += $count;
					if ( 'clicks' === $event ) {
						$clicks[ $id ] = ( $clicks[ $id ] ?? 0 ) + $count;
					} elseif ( 'purchases' === $event || 'carts' === $event ) {
						$votes[ $id ] = ( $votes[ $id ] ?? 0 ) + $count * ( 'purchases' === $event ? 3 : 1 );
					}
				}
			}
			if ( ! $row['found'] && ! $row['empty'] ) {
				continue;
			}
			if ( $row['found'] >= 10 && $votes && max( $votes ) >= 6 ) {
				// Clicks only break ties between products with sufficient conversion evidence.
				$leaders = array_keys( $votes, max( $votes ), true );
				$best = $leaders[0];
				foreach ( $leaders as $id ) {
					if ( ( $clicks[ $id ] ?? 0 ) > ( $clicks[ $best ] ?? 0 ) ) {
						$best = $id;
					}
				}
				$row['suggest'] = $best;
			}
			$rows[] = $row;
		}
		usort( $rows, static fn( $a, $b ) => $b['empty'] + $b['found'] <=> $a['empty'] + $a['found'] );
		return $rows;
	}
}
