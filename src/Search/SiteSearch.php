<?php
/**
 * Apply Cortex IDs to the existing front-end WordPress search.
 *
 * @package WPCortex
 */

namespace WPCortex\Search;

defined( 'ABSPATH' ) || exit;

final class SiteSearch {

	private ?\WP_Query $active = null;
	private array $ids = array();
	private int $service = 0;

	/** Disabled means no front-end query filters. */
	public function register(): void {
		add_action( 'wp_cortex_search_daily', array( Signals::class, 'purge' ) );
		add_action( 'wp_cortex_search_weekly', array( Optimization::class, 'analyze' ) );
		$config = Rules::current();
		if ( ! $config['enabled'] ) {
			return;
		}
		if ( ! is_admin() ) {
			add_filter( 'posts_search', array( $this, 'filter' ), 1, 2 );
			add_action( 'woocommerce_no_products_found', array( $this, 'service' ) );
			add_filter( 'posts_orderby', array( $this, 'order' ), 20, 2 );
		}
		if ( $config['stats'] ) {
			add_filter( 'the_posts', array( $this, 'record' ), 20, 2 );
			if ( $config['events'] ) {
				Signals::register();
			}
		}
	}

	/** Schedule only explicitly requested analysis. Continue purging after collection stops. */
	public static function schedule(): void {
		$config = Rules::current();
		if ( $config['ai'] && $config['weekly'] ) {
			if ( ! wp_next_scheduled( 'wp_cortex_search_weekly' ) ) {
				wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', 'wp_cortex_search_weekly' );
			}
		} else {
			wp_clear_scheduled_hook( 'wp_cortex_search_weekly' );
		}
		if ( ( $config['stats'] || get_option( 'wp_cortex_search_stats' ) ) && ! wp_next_scheduled( 'wp_cortex_search_daily' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'wp_cortex_search_daily' );
		}
	}

	/** Replace only the text predicate. Core still applies taxonomy, status, paging and other filters. */
	public function filter( string $sql, \WP_Query $wp ): string {
		global $wpdb;
		if ( ! $wp->is_main_query() || ! $wp->is_search() || $wp->is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $sql;
		}
		$this->active = null;
		$this->service = 0;
		$query = trim( (string) $wp->get( 's' ) );
		if ( '' === $query || mb_strlen( $query ) > 120 ) {
			return $sql;
		}
		try {
			if ( ! SearchIndex::ready() ) {
				return $sql;
			}
			$type = $wp->get( 'post_type' );
			// An explicitly empty type can restrict WordPress to posts instead of all searchable types.
			if ( '' === $type && isset( $wp->query['post_type'] ) ) {
				return $sql;
			}
			$types = ! $type || 'any' === $type ? array() : (array) $type;
			if ( $types ) {
				$public = \WPCortex\Settings::post_types( 'public' );
				foreach ( $types as $requested ) {
					if ( ! in_array( $requested, $public, true ) || get_post_type_object( $requested )->exclude_from_search ) {
						return $sql;
					}
				}
			}
			$rows = Relevance::search( $query, Rules::current(), $types );
		} catch ( \Throwable $error ) {
			return $sql;
		}
		$this->active = $wp;
		if ( ! empty( $rows[0]['outside'] ) ) {
			$this->service = $rows[0]['id'];
			$rows = array();
		}
		$this->ids    = array_column( $rows, 'id' );
		return $this->ids ? " AND {$wpdb->posts}.ID IN (" . implode( ',', $this->ids ) . ") AND {$wpdb->posts}.post_password = '' " : ' AND 1=0 ';
	}

	/** Keep non-product service pages out of WooCommerce product templates. */
	public function service(): void {
		if ( ! $this->service || $this->active !== $GLOBALS['wp_query'] ) {
			return;
		}
		$id = $this->service;
		$this->service = 0;
		$post = get_post( $id );
		if ( $post && \WPCortex\Indexing\Indexer::public_eligible( $post ) ) {
			printf( '<p><a href="%s">%s</a></p>', esc_url( get_permalink( $id ) ), esc_html( get_the_title( $id ) ) );
		}
	}

	/** Honor an explicit sort such as price. */
	public function order( string $sql, \WP_Query $wp ): string {
		global $wpdb;
		if ( $this->active !== $wp || ! $this->ids || ! in_array( $wp->get( 'orderby' ), array( '', 'relevance' ), true ) ) {
			return $sql;
		}
		return "FIELD({$wpdb->posts}.ID," . implode( ',', $this->ids ) . ')';
	}

	/** Measure only the first page after WordPress has applied its filters. */
	public function record( array $posts, \WP_Query $wp ): array {
		if ( $this->active === $wp && ! $wp->is_paged() ) {
			Signals::record( $wp->get( 's' ), array_intersect( $this->ids, wp_list_pluck( $posts, 'ID' ) ) );
		}
		return $posts;
	}
}
