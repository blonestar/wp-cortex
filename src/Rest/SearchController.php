<?php
/**
 * Private Search & Relevance workspace.
 *
 * @package WPCortex
 */

namespace WPCortex\Rest;

use WPCortex\Plugin;
use WPCortex\Search\Normalizer;
use WPCortex\Search\Optimization;
use WPCortex\Search\Relevance;
use WPCortex\Search\Rules;
use WPCortex\Search\SearchIndex;
use WPCortex\Search\Signals;
use WPCortex\Search\SiteSearch;
use WPCortex\Settings;
use WPCortex\Storage\Lock;

defined( 'ABSPATH' ) || exit;

final class SearchController {

	/** The visitor-facing search needs no REST endpoint. */
	public function register_routes(): void {
		register_rest_route(
			'wp-cortex/v1',
			'/search-relevance/(?P<operation>state|preview|evaluate|titles|draft|publish|analyze|dismiss)',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( Plugin::class, 'can_manage' ),
				'callback'            => array( $this, 'handle' ),
			)
		);
	}

	/** Evaluate unsaved edits without persisting them or recording visits. */
	public function handle( \WP_REST_Request $request ) {
		$op    = $request->get_url_params()['operation'];
		$input = $request->get_json_params() ?: array();
		try {
			if ( 'analyze' === $op ) {
				$result = Optimization::analyze( true );
				return is_wp_error( $result ) ? $result : array( 'items' => $result );
			}
			if ( 'dismiss' === $op ) {
				$items = get_option( Optimization::SUGGESTIONS, array() );
				unset( $items[ absint( $input['index'] ) ] );
				$items = array_values( $items );
				update_option( Optimization::SUGGESTIONS, $items, false );
				return array( 'items' => $items );
			}
			$draft = Rules::clean( $input['draft'] ?? array() );
			if ( in_array( $op, array( 'preview', 'evaluate', 'titles' ), true ) ) {
				if ( ! SearchIndex::ready() ) {
					throw new \InvalidArgumentException( __( 'Sync the public index before testing search.', 'wp-cortex' ) );
				}
				if ( 'titles' === $op ) {
					$ids = $input['ids'] ?? array();
					if ( ! is_array( $ids ) || count( $ids ) > 1500 ) {
						throw new \InvalidArgumentException( __( 'Use up to 500 entries per list.', 'wp-cortex' ) );
					}
					return $ids ? Relevance::titles( $ids ) : array();
				}
				$live    = Rules::current();
				$vectors = true === ( $input['vectors'] ?? false );
				if ( 'preview' === $op ) {
					$query = Rules::phrase( $input['query'] ?? '' );
					$types = ! empty( $input['products'] ) ? array( 'product' ) : array();
					if ( ! empty( $input['lookup'] ) ) {
						// Picking a label never requires a second ranking or a provider call.
						return array_slice( Relevance::search( $query, Rules::clean( array() ), $types ), 0, 10 );
					}
					$result = Relevance::compare( $query, $live, $draft, $types, $vectors );
					$text = Normalizer::text( $query );
					return array(
						'before'      => array_slice( $result['before'], 0, 50 ),
						'after'       => array_slice( $result['after'], 0, 50 ),
						'wordpress'   => $result['wordpress'],
						'titles'      => $result['titles'],
						'unavailable' => $result['unavailable'],
						'rules'       => array_keys( Rules::matching( $text, $draft['rules'] ) ),
					);
				}
				$rows = array();
				foreach ( self::tests( $input['tests'] ) as $test ) {
					$types  = $test['products'] ? array( 'product' ) : array();
					$result = Relevance::compare( $test['query'], $live, $draft, $types, $vectors && ! self::large_test( $test ) );
					$before = array_slice( $result['before'], 0, 5 );
					$after  = array_slice( $result['after'], 0, 5 );
					$rows[] = array(
						'before'      => array_column( $before, 'id' ),
						'after'       => array_column( $after, 'id' ),
						'wordpress'   => $result['wordpress'],
						'unavailable' => $result['unavailable'],
						'titles'      => $result['titles'] + array_column( array_merge( $before, $after ), 'title', 'id' ),
					);
				}
				return $rows;
			}
			if ( 'state' !== $op ) {
				$this->save( $draft, $input, 'publish' === $op );
			}
			$state = Rules::workspace();
			$live  = Rules::current();
			try {
				$ready = SearchIndex::ready();
			} catch ( \Throwable $error ) {
				$ready = false;
			}
			return $state + array(
				'revision' => 0,
				'live'     => $live,
				'draft'    => $live,
				'history'  => array(),
				'tests'    => array(),
				'profiles' => Rules::PROFILES,
				'stats'    => Signals::overview(),
				'items'    => get_option( Optimization::SUGGESTIONS, array() ),
				'sample'   => Optimization::sample(),
				'provider' => Settings::chat_model_config( 'summary' ),
				'ready'    => $ready,
				'outside'  => array_values( array_diff( get_post_types( array( 'exclude_from_search' => false, 'public' => true ) ), Settings::post_types( 'public' ) ) ),
			);
		} catch ( \InvalidArgumentException $error ) {
			return new \WP_Error( 'invalid_search', $error->getMessage(), array( 'status' => 400 ) );
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'search_failed', __( 'Search request failed. Check the index and input.', 'wp-cortex' ), array( 'status' => 500 ) );
		}
	}

	/** Wide judgments always stay local, including during an explicit vector comparison. */
	private static function large_test( array $test ): bool {
		return max( count( $test['expected'] ), count( $test['acceptable'] ), count( $test['unwanted'] ) ) > 20;
	}

	/** Store manual judgments separately from historical rankings. */
	private static function tests( array $tests ): array {
		if ( count( $tests ) > 500 ) {
			throw new \InvalidArgumentException( __( 'Use up to 500 entries per list.', 'wp-cortex' ) );
		}
		$clean = array();
		foreach ( $tests as $test ) {
			$query = Rules::phrase( $test['query'] );
			$key = mb_strtolower( $query );
			$row = array(
				'query'    => $query,
				'weight'   => max( 1, min( 100000, (int) ( $test['weight'] ?? 1 ) ) ),
				'empty'    => true === ( $test['empty'] ?? false ),
				'products' => true === ( $test['products'] ?? false ),
				'share'    => true === ( $test['share'] ?? false ),
			);
			$used = array();
			foreach ( array( 'expected', 'acceptable', 'unwanted' ) as $label ) {
				$ids = array_values( array_unique( array_filter( array_map( 'absint', $test[ $label ] ?? array() ) ) ) );
				if ( count( $ids ) > 500 || array_intersect( $used, $ids ) || ( $row['empty'] && $ids && 'unwanted' !== $label ) || isset( $clean[ $key ] ) ) {
					throw new \InvalidArgumentException( __( 'Use unique queries and up to 500 items per rating. Check for conflicting labels.', 'wp-cortex' ) );
				}
				$used = array_merge( $used, $ids );
				$row[ $label ] = $ids;
			}
			if ( self::large_test( $row ) ) {
				$row['share'] = false;
			}
			$clean[ $key ] = $row;
		}
		return array_values( $clean );
	}

	/** One revision check for draft and publication. Previous versions can be staged again. */
	private function save( array $draft, array $input, bool $publish ): void {
		$tests = self::tests( $input['tests'] );
		if ( ! Lock::acquire( Rules::OPTION, 1 ) ) {
			throw new \InvalidArgumentException( __( 'Search settings are busy. Try again.', 'wp-cortex' ) );
		}
		try {
			wp_cache_delete( Rules::OPTION, 'options' );
			wp_cache_delete( Rules::EDITOR, 'options' );
			$state = Rules::workspace();
			$revision = $state['revision'] ?? 0;
			if ( ( $input['revision'] ?? null ) !== $revision ) {
				throw new \InvalidArgumentException( __( 'Search settings changed in another window. Reload before saving.', 'wp-cortex' ) );
			}
			$state['revision'] = $revision + 1;
			$state['tests']    = $tests;
			$state['draft']    = $draft;
			if ( $publish ) {
				$history = $state['history'] ?? array();
				array_unshift( $history, array( 'date' => gmdate( 'c' ), 'config' => Rules::current() ) );
				$state['history'] = array_slice( $history, 0, 5 );
			}
			unset( $state['live'] );
			if ( ! update_option( Rules::EDITOR, $state, false ) ) {
				throw new \RuntimeException();
			}
			$published = array( 'live' => $publish ? $draft : Rules::current() );
			if ( get_option( Rules::OPTION ) !== $published && ! update_option( Rules::OPTION, $published, false ) ) {
				throw new \RuntimeException();
			}
			if ( $publish ) {
				SiteSearch::schedule();
				Signals::purge();
				if ( ! $draft['ai'] ) {
					delete_option( Optimization::SUGGESTIONS );
				}
			}
		} finally {
			Lock::release( Rules::OPTION );
		}
	}
}
