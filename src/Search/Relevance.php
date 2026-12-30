<?php
/**
 * Rank public candidates identically for the main query and the playground.
 *
 * @package WPCortex
 */

namespace WPCortex\Search;

use WPCortex\Indexing\Extractors\WooCommerceExtractor;
use WPCortex\Indexing\Indexer;

defined( 'ABSPATH' ) || exit;

final class Relevance {

	/** Query as a guest even in the administrator's playground. */
	public static function search( string $query, array $config, array $types = array() ): array {
		return self::as_guest( static fn() => self::rank( $query, $config, $types ) );
	}

	/** Compare as a visitor. Never spend the visitor allowance or fetch two vectors for one test. */
	public static function compare( string $query, array $live, array $draft, array $types, bool $vectors ): array {
		return self::as_guest(
			static function () use ( $query, $live, $draft, $types, $vectors ) {
				$similar = array();
				if ( $vectors && ( self::uses_vectors( $query, $live, $types ) || self::uses_vectors( $query, $draft, $types ) ) ) {
					$similar = Optimization::similar( $query, true );
				}
				$before = self::rank( $query, $live, $types, $similar ?? array() );
				$after  = $live === $draft ? $before : self::rank( $query, $draft, $types, $similar ?? array() );

				// A secondary query keeps native WordPress ordering and cannot trigger SiteSearch.
				$native = new \WP_Query(
					array(
						's'              => $query,
						'post_type'      => $types ?: 'any',
						'post_status'    => 'publish',
						'has_password'   => false,
						'fields'         => 'ids',
						'posts_per_page' => 5,
						'no_found_rows'  => true,
					)
				);
				$titles    = self::titles( $native->posts );
				$wordpress = array_map( static fn( $id ) => isset( $titles[ $id ] ) ? (int) $id : null, $native->posts );
				return compact( 'before', 'after', 'wordpress', 'titles' ) + array( 'unavailable' => null === $similar );
			}
		);
	}

	/** Never send numbers or a product-only name rule for vector matching. */
	private static function uses_vectors( string $query, array $config, array $types ): bool {
		if ( 'keyword' === $config['mode'] || preg_match( '/\d/u', $query ) ) {
			return false;
		}
		$text = Normalizer::text( $query );
		return count( Normalizer::terms( $text ) ) >= 3 && ( array( 'product' ) !== $types
			|| ! in_array( 'product_name', array_column( Rules::matching( $text, $config['rules'] ), 'action' ), true ) );
	}

	/** Resolve saved labels only from eligible, public search documents. */
	public static function titles( array $ids ): array {
		if ( ! $ids ) {
			return array();
		}
		$wanted = array_fill_keys( array_map( 'absint', $ids ), true );
		return self::as_guest(
			static function () use ( $wanted ) {
				$titles = array();
				foreach ( SearchIndex::candidates( '', array(), array_keys( $wanted ) ) as $id => $row ) {
					if ( isset( $wanted[ $id ] ) && self::visible_item( $id, $row['subtype'] ) ) {
						$titles[ $id ] = $row['title'];
					}
				}
				return $titles;
			}
		);
	}

	/** Apply visitor visibility filters even when the caller is an administrator. */
	private static function as_guest( callable $read ): array {
		$user = get_current_user_id();
		if ( $user ) {
			wp_set_current_user( 0 );
		}
		try {
			return $read();
		} finally {
			if ( $user ) {
				wp_set_current_user( $user );
			}
		}
	}

	/** Recheck public status and catalog visibility while synchronization is pending. */
	private static function visible_item( int $id, string $type ): ?object {
		$post = get_post( $id );
		if ( ! $post || $type !== $post->post_type || 'product_variation' === $type
			|| ! Indexer::public_eligible( $post, $item ) || get_post_type_object( $type )->exclude_from_search ) {
			return null;
		}
		if ( 'product' === $type ) {
			return ! empty( $item ) && in_array( $item->get_catalog_visibility(), array( 'visible', 'search' ), true ) ? $item : null;
		}
		return $post;
	}

	/** Pair each expanded phrase with the original measures at the same scale. */
	private static function readings( string $query, string $text, array $synonyms ): array {
		$sources = array( $text );
		// Compact 5g and 5G share a rule key. Spaced 5 g is exclusively a weight.
		$weight = Normalizer::weight_reading( $text );
		if ( $weight !== $text ) {
			$sources[] = $weight;
		}
		$readings = array();
		foreach ( $sources as $source ) {
			$sizes = Normalizer::dimensions( $source );
			foreach ( Rules::variants( $source, $synonyms ) as $variant ) {
				$scales = Normalizer::dimensions( $variant );
				// Keep literal dimension strings for posts and pages. Products require size evidence.
				$readings[] = array( $variant, $sizes ? null : $source, $source !== $text ? 'scale' : 'synonym' );
				foreach ( $scales as $scale => $expanded ) {
					$readings[] = array( $expanded, $sizes[ $scale ] ?? $source, 'scale' );
				}
			}
		}
		return $readings;
	}

	/** Batch only matching posts and the children needed to verify option or SKU evidence. */
	private static function matches( string $query, array $config, array $types, array $readings, array $similar, int $limit ): \Generator {
		$text     = Normalizer::text( $query );
		$variants = array_column( $readings, 0 );
		$rules    = Rules::matching( $text, $config['rules'] );
		$names    = in_array( 'product_name', array_column( $rules, 'action' ), true );
		$ids      = array_filter( array_column( $rules, 'id' ) );
		$weights  = $config['weights'];
		$key      = Normalizer::sku( $query );
		$ids      = array_merge( $ids, array_keys( $similar ) );
		$batch    = array();
		$prime    = array();
		foreach ( SearchIndex::candidates( $query, $variants, $ids ) as $id => $row ) {
			self::check_memory( $limit );
			$product = 'product' === $row['subtype'] && function_exists( 'wc_get_product' );
			if ( 'product_variation' === $row['subtype'] ) {
				continue;
			}
			$data   = $row['data'];
			$action = '';
			$group  = '';
			foreach ( $rules as $rule ) {
				if ( $rule['id'] === $id ) {
					$action = $rule['action'];
				} elseif ( '' !== $rule['category'] && in_array( Normalizer::text( $rule['category'] ), $data['category'] ?? array(), true ) ) {
					if ( 'exclude' === $rule['action'] ) {
						continue 2;
					}
					$group = $rule['action'];
				}
			}
			$action = $action ?: $group;
			$outside = $types && ! in_array( $row['subtype'], $types, true );
			if ( 'exclude' === $action || ( $outside && ( 'link' !== $action || $product || array( 'product' ) !== $types ) ) ) {
				continue;
			}
			$sku        = array_merge( $data['sku'] ?? array(), $data['variation_sku'] ?? array() );
			$hit        = $weights['sku'] && '' !== $key && in_array( $key, array_map( array( Normalizer::class, 'sku' ), $sku ), true );
			$restrict   = $product && $names;
			$explicit   = in_array( $action, array( 'pin', 'add', 'link' ), true ) || ( 'alias' === $action && $weights['alias'] );
			$similarity = $restrict ? 0 : ( $similar[ $id ] ?? 0 );
			$manual     = in_array( $action, array( 'pin', 'add' ), true );
			$data['trailing_mm'] = (bool) preg_match( '/\d\s*(?:mm|мм)\s*$/iuD', $row['title'] );
			$best = $hit ? array() : self::best_match( $text, $readings, $data, $weights, $product, $restrict, $manual );
			if ( ! $hit && ! $best && ! $explicit && ! $similarity ) {
				continue;
			}
			// Parent-only matches need no child reads.
			$uses_options = false;
			if ( $product && ! $hit && isset( $data['variation'] ) ) {
				$parent = $data;
				unset( $parent['variation'], $parent['any'], $parent['axes'] );
				$uses_options = $best !== self::best_match( $text, $readings, $parent, $weights, true, $restrict, $manual );
			}
			$verify  = $product && ( $hit || $uses_options );
			$prime[] = $id;
			if ( $verify ) {
				$children = array_keys( ( $data['variation'] ?? array() ) + ( $data['variation_sku'] ?? array() ) );
				// Leave exceptionally large families to WooCommerce after its memory check.
				if ( count( $children ) <= 200 ) {
					array_push( $prime, ...$children );
				}
			}
			$row['data']  = $data;
			$batch[ $id ] = compact( 'row', 'action', 'outside', 'best', 'hit', 'verify', 'similarity', 'restrict', 'manual', 'explicit' );
			if ( count( $prime ) >= 200 ) {
				self::prime( $prime, $batch, $limit );
				yield from $batch;
				$batch = array();
				$prime = array();
			}
		}
		if ( $batch ) {
			self::prime( $prime, $batch, $limit );
			yield from $batch;
		}
	}

	/** Warm WordPress caches and let WooCommerce bulk-load its own product transients when available. */
	private static function prime( array $ids, array $batch, int $limit ): void {
		global $wp_query;
		self::check_memory( $limit );
		_prime_post_caches( $ids );
		if ( $wp_query instanceof \WP_Query && 'product_query' === $wp_query->get( 'wc_query' )
			&& function_exists( 'WC' ) && is_callable( array( WC()->query, 'prime_variable_products_transients' ) ) ) {
			WC()->query->prime_variable_products_transients( array_map( 'get_post', array_keys( $batch ) ), $wp_query );
		}
	}

	/** Explicit targets are candidates, never a bypass around visibility or exclusions. */
	private static function rank( string $query, array $config, array $types, ?array $preview = null ): array {
		$text     = Normalizer::text( $query );
		$readings = self::readings( $query, $text, $config['synonyms'] );
		$spelling = mb_strtolower( $query );
		$accented = preg_match( '/^\p{L}*[ćčšžđћчшжђ]\p{L}*$/u', $spelling ) ? preg_replace( '/[aeiouаеиоу]$/u', '', $spelling ) : '';
		$results  = array();
		$fallback = array();
		$codes    = array();
		$weights  = $config['weights'];
		$key      = Normalizer::sku( $query );
		$similar  = array();
		if ( self::uses_vectors( $query, $config, $types ) ) {
			$similar = $preview ?? Optimization::similar( $query ) ?? array();
		}
		$limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		foreach ( self::matches( $query, $config, $types, $readings, $similar, $limit ) as $id => $match ) {
			self::check_memory( $limit );
			$row  = $match['row'];
			$item = self::visible_item( $id, $row['subtype'] );
			if ( ! $item ) {
				continue;
			}
			$data       = $row['data'];
			$action     = $match['action'];
			$best       = $match['best'];
			$sku        = $data['sku'] ?? array();
			$hit        = $match['hit'];
			$similarity = $match['similarity'];
			$outside    = $match['outside'];
			if ( $match['verify'] ) {
				$children = ( isset( $data['variation'] ) || isset( $data['variation_sku'] ) ) ? WooCommerceExtractor::variations( $item ) : array();
				if ( $hit ) {
					// A code must still belong to the same public field and child.
					$sku = array_intersect( $sku, array( Normalizer::sku( $item->get_sku(), false ) ) );
					foreach ( $data['variation_sku'] ?? array() as $child => $code ) {
						if ( isset( $children[ $child ] ) && Normalizer::sku( $children[ $child ]['sku'], false ) === $code ) {
							$sku[] = $code;
						}
					}
					$hit = wc_product_sku_enabled() && in_array( $key, array_map( array( Normalizer::class, 'sku' ), $sku ), true );
				}
				if ( ! $hit ) {
					self::restrict_options( $data, $item, $children );
					$best = self::best_match( $text, $readings, $data, $weights, true, $match['restrict'], $match['manual'] );
				}
			}
			if ( null === $best || ( ! $hit && ! $best && ! $match['explicit'] && ! $similarity ) ) {
				continue;
			}
			$best = $best ?: array( 'score' => 0, 'why' => array() );
			if ( $hit ) {
				$codes[ $id ] = in_array( Normalizer::sku( $query, false ), $sku, true );
			}
			// Retain the user's spelling as a tie-breaker between folded inflections.
			if ( $accented && in_array( 'title', $best['why'], true ) && str_contains( mb_strtolower( $row['title'] ), $accented ) ) {
				$best['score'] += 1;
				$best['why'][] = 'spelling';
			}
			if ( $similarity && ( ! $best['score'] || 'hybrid' === $config['mode'] ) ) {
				$best['score'] += $similarity * ( $best['score'] ? 8 : 15 );
				$best['why'][]  = 'semantic';
			}
			if ( $action ) {
				$best['why'][] = $action;
				if ( 'alias' === $action ) {
					$best['score'] = max( $best['score'], $weights['alias'] );
				} elseif ( 'boost' === $action || 'demote' === $action ) {
					$best['score'] += 'boost' === $action ? 15 : -15;
				}
			}
			if ( $config['stock'] && 'instock' === ( $data['stock'][0] ?? '' ) ) {
				$best['score'] += 2;
				$best['why'][]  = 'stock';
			}
			foreach ( array( 'featured', 'popularity' ) as $signal ) {
				if ( 'product' === $row['subtype'] && ! $hit && ! empty( $config[ $signal ] ) && ! empty( $data[ $signal ][0] ) ) {
					$best['score'] += min( 1, $data[ $signal ][0] * ( 'featured' === $signal ? 1 : 0.2 ) );
					$best['why'][] = $signal;
				}
			}
			$best += array( 'id' => $id, 'title' => $row['title'], 'tier' => 'pin' === $action ? 2 : 1 );
			if ( 'link' === $action && ( ! $hit || $outside ) ) {
				$best['outside'] = $outside;
				$fallback[ $id ] = $best;
			} else {
				$results[ $id ] = $best;
			}
		}
		foreach ( $codes as $id => $literal ) {
			$unique = 1 === count( $codes ) || ( $literal && 1 === count( array_filter( $codes ) ) );
			unset( $results[ $id ]['evidence'], $results[ $id ]['via'], $results[ $id ]['offset'] );
			$results[ $id ]['tier']  = $unique ? 4 : 3;
			$results[ $id ]['score'] = $weights['sku'];
			$results[ $id ]['why']   = array( $unique ? 'sku' : 'collision' );
		}
		usort(
			$results,
			static fn( $a, $b ) => $b['tier'] <=> $a['tier'] ?: $b['score'] <=> $a['score']
				?: ( $a['offset'] ?? 0 ) <=> ( $b['offset'] ?? 0 ) ?: $a['id'] <=> $b['id']
		);
		return $results ?: array_values( $fallback );
	}

	/** Leave headroom for the native main query and template when WP object caches grow. */
	private static function check_memory( int $limit ): void {
		if ( $limit > 0 && memory_get_usage( true ) + 16 * MB_IN_BYTES >= $limit ) {
			throw new \RuntimeException( 'Insufficient memory for search.' );
		}
	}

	/** Intersect current choices with the same indexed child. Never admit a new value before Sync. */
	private static function restrict_options( array &$data, object $item, array $children ): void {
		$live = empty( $data['any'] ) ? array() : WooCommerceExtractor::choices( $item, $children );
		foreach ( $data['axes'] ?? array() as $name => $choices ) {
			$data['axes'][ $name ] = array_intersect( $choices, array_map( array( Normalizer::class, 'text' ), $live[ $name ] ?? array() ) );
		}
		foreach ( $data['variation'] ?? array() as $id => $fixed ) {
			if ( ! isset( $children[ $id ] ) || Normalizer::text( $children[ $id ]['options'] ) !== $fixed
				|| $children[ $id ]['any'] !== ( $data['any'][ $id ] ?? array() ) ) {
				unset( $data['variation'][ $id ] );
			}
		}
	}

	/** Select one value per axis. Keep a representative of each distinct contribution to this query. */
	private static function options( array $data, array $readings ): \Generator {
		if ( empty( $data['variation'] ) ) {
			yield '';
			return;
		}
		$groups = array();
		if ( ! empty( $data['any'] ) ) {
			$terms = array_unique( Normalizer::terms( implode( ' ', array_column( $readings, 0 ) ) ) );
			foreach ( $data['axes'] ?? array() as $name => $values ) {
				foreach ( $values as $value ) {
					$covered = array();
					foreach ( $terms as $term ) {
						if ( self::quality( $term, Normalizer::stem( $term ), $value, 'variation', count( $terms ) > 1 ) ) {
							$covered[] = $term;
						}
					}
					// Keep one real alternative even if none match, so declared sizes still veto pins.
					$groups[ $name ][ implode( ' ', $covered ) ] ??= $value;
				}
			}
		}
		foreach ( $data['variation'] as $id => $fixed ) {
			$states = array( $fixed );
			foreach ( $data['any'][ $id ] ?? array() as $axis ) {
				$values = $groups[ $axis ] ?? array();
				if ( ! $values || count( $states ) * count( $values ) > 128 ) {
					yield $fixed;
					continue 2;
				}
				$next = array();
				foreach ( $states as $state ) {
					foreach ( $values as $value ) {
						$next[] = trim( $state . ' ' . $value );
					}
				}
				$states = $next;
			}
			yield from $states;
		}
	}

	/** Score one variation at a time. Null vetoes even explicit targets with a contradictory size. */
	private static function best_match( string $text, array $readings, array $data, array $weights, bool $product, bool $restrict, bool $manual ): ?array {
		$options = self::options( $data, $readings );
		unset( $data['variation'], $data['any'], $data['axes'] );
		$best     = array();
		$allowed  = false;
		$verified = false;
		foreach ( $options as $option ) {
			$fields = $data;
			if ( '' !== $option ) {
				$fields['variation'] = array( $option );
			}
			foreach ( $readings as list( $variant, $size_query, $reason ) ) {
				if ( $product && null === $size_query ) {
					continue;
				}
				$candidate = $fields;
				// A complete label can disambiguate an all-caps weight. Do not match a bare mass to a phone.
				if ( $product && str_contains( $variant, ' grams' ) && str_contains( $candidate['title'][0], ' networkg' )
					&& Normalizer::weight_reading( $candidate['title'][0] ) === $variant ) {
					$candidate['title'][0] = $variant;
				}
				$size      = $product ? self::sizes_match( $size_query, $candidate ) : true;
				if ( false === $size || ( null === $size && ! $manual ) ) {
					continue;
				}
				$source = $restrict ? array( 'title' => $candidate['title'], 'trailing_mm' => $candidate['trailing_mm'] ) : $candidate;
				$match  = self::score( $variant, $source, $weights, $product );
				// A compact generation must not bypass a contradictory weight on an explicitly targeted item.
				if ( ! $match && preg_match( '/\b[2-6] networkg\b/', $size_query ?? '', $generation )
					&& ! str_contains( ' ' . $candidate['title'][0] . ' ', ' ' . $generation[0] . ' ' ) ) {
					continue;
				}
				$allowed  = true;
				$verified = $verified || true === $size;
				if ( $match && $variant !== $text ) {
					$match['score'] *= 0.9;
					$match['why'][]  = $reason;
					$match['via']    = $variant;
				}
				if ( $match && ( ! $best || $match['score'] > $best['score'] ) ) {
					$best = $match;
				}
			}
		}
		if ( ! $allowed ) {
			return null;
		}
		if ( ! $verified ) {
			$best = $best ?: array( 'score' => 0, 'why' => array() );
			$best['why'][] = 'unknown_size';
		}
		return $best;
	}

	/** Match multiplicity per physical unit. Null means no declared measure for a manual addition. */
	private static function sizes_match( string $query, array &$data ): ?bool {
		if ( ! preg_match_all( '/\b(millimeters|grams)\d+(?:p\d+)?\b/', $query, $sizes ) ) {
			return true;
		}
		$known = true;
		foreach ( array_unique( $sizes[1] ) as $unit ) {
			$pattern  = '/\b' . $unit . '\d+(?:p\d+)?\b/';
			$required = array_count_values( preg_grep( $pattern, $sizes[0] ) );
			$found    = array();
			foreach ( array( 'title', 'attributes', 'variation', 'excerpt', 'body' ) as $field ) {
				if ( $found && in_array( $field, array( 'excerpt', 'body' ), true ) ) {
					break;
				}
				$counts = array();
				$labels = array();
				foreach ( array_unique( $data[ $field ] ?? array() ) as $i => $value ) {
					if ( 'millimeters' === $unit ) {
						$scales = Normalizer::dimensions( $value );
						if ( $scales ) {
							$found['unscaled'] = 1;
						}
						foreach ( $scales as $guess ) {
							if ( ! array_diff( array_keys( $required ), explode( ' ', $guess ) ) ) {
								$value = $guess;
								$data[ $field ][ $i ] = $value;
								break;
							}
						}
					}
					preg_match_all( $pattern, $value, $matches );
					foreach ( array_count_values( $matches[0] ) as $key => $count ) {
						// Width and package width do not prove a second independent dimension.
						if ( 'attributes' === $field && preg_match( '/^(.+?) (?:millimeters|grams)\d/', $value, $label ) ) {
							$words = Normalizer::terms( $label[1] );
							if ( array_intersect( $labels[ $key ] ?? array(), $words ) ) {
								continue;
							}
							$labels[ $key ] = array_merge( $labels[ $key ] ?? array(), $words );
						}
						$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + $count;
						$found[ $key ] = max( $found[ $key ] ?? 0, $counts[ $key ] );
					}
				}
			}
			if ( ! $found ) {
				$known = false;
				continue;
			}
			foreach ( $required as $key => $count ) {
				if ( ( $found[ $key ] ?? 0 ) < $count ) {
					return false;
				}
			}
		}
		return $known ? true : null;
	}

	/** Best evidence for every meaningful word. Repetition in body text adds no points. */
	private static function score( string $query, array $data, array $weights, bool $product ): array {
		$terms = Normalizer::terms( $query );
		if ( ! $terms ) {
			return array();
		}
		$title = $data['title'][0];
		if ( $weights['title'] && $title === $query ) {
			return array( 'score' => $weights['title'] + 10, 'why' => array( 'exact' ) );
		}
		$weights['variation'] = $weights['attributes'];
		// A trailing number may abbreviate the only dimension at the end of a product title.
		// Never infer a unit from body text, an isolated number or a competing model number.
		if ( $product && $data['trailing_mm'] && count( $terms ) > 1 && preg_match( '/ (\d+)$/D', $query, $number )
			&& str_ends_with( $title, ' millimeters' . $number[1] ) && ! preg_match( '/\b\d+|(?:millimeters|grams)\d+ .*millimeters/', $title )
			&& str_contains( " $title ", ' ' . $terms[0] . ' ' ) ) {
			$expanded = substr( $query, 0, -strlen( $number[1] ) ) . 'millimeters' . $number[1];
			$match    = self::score( $expanded, $data, $weights, $product );
			if ( $match ) {
				$match['score'] *= 0.9;
				$match['why'][]  = 'scale';
			}
			return $match;
		}
		// Models must occur together. A number buried in the description is not a model.
		if ( $product && preg_match( '/^([a-z]{1,5}) ([0-9]{3,4})$/D', $query, $parts )
			&& preg_match( '/\b0*' . $parts[2] . ' ' . $parts[1] . '\b/', $title ) && $weights['model'] ) {
			return array( 'score' => $weights['model'], 'why' => array( 'model' ) );
		}
		if ( $product && preg_match_all( '/\b([a-z]+) (\d+)\b(?! networkg\b)/', $query, $models, PREG_SET_ORDER ) ) {
			foreach ( $models as list( $model, $word, $number ) ) {
				if ( ! in_array( $word, $terms, true ) || str_contains( " $title ", " $model " ) ) {
					continue;
				}
				// A different number following the same model word vetoes stray numbers in specifications.
				if ( preg_match( '/\b' . $word . ' \d+\b(?! networkg\b)/', $title ) ) {
					return array();
				}
				if ( str_contains( " $title ", " $word " ) && str_contains( " $title ", " $number " ) ) {
					continue;
				}
				$conflict = false;
				foreach ( array( 'attributes', 'variation' ) as $field ) {
					if ( empty( $weights[ $field ] ) ) {
						continue;
					}
					foreach ( $data[ $field ] ?? array() as $value ) {
						if ( str_contains( " $value ", " $model " ) ) {
							continue 3;
						}
						$conflict = $conflict || preg_match( '/\b' . $word . ' \d+\b/', $value );
					}
				}
				if ( $conflict || strlen( $word ) <= 2 || 2 === count( $terms ) ) {
					return array();
				}
			}
		}
		$score    = 0;
		$offset   = 0;
		$why      = array();
		$evidence = array();
		foreach ( $terms as $term ) {
			$max   = 0;
			$label = '';
			$typo  = false;
			$stem  = Normalizer::stem( $term );
			foreach ( $data as $field => $values ) {
				if ( empty( $weights[ $field ] ) || in_array( $field, array( 'sku', 'variation_sku' ), true ) ) {
					continue;
				}
				foreach ( $values as $value ) {
					$weight = $weights[ $field ];
					$model_number = 'title' === $field && ctype_digit( $query ) && str_ends_with( $value, ' ' . $query );
					if ( $product && ! $model_number && ( 'category' === $field || 'title' === $field ) && ! str_contains( " $query ", ' za ' ) ) {
						$head = explode( ' za ', $value )[0];
						if ( $head !== $value && $term !== $terms[0] && self::quality( $terms[0], Normalizer::stem( $terms[0] ), $head, $field, true ) >= 0.9
							&& ! self::quality( $term, $stem, $head, $field, true ) ) {
							$weight *= 0.5;
						} else {
							$value = $head;
						}
					}
					if ( $weight <= $max ) {
						continue;
					}
					$quality = self::quality( $term, $stem, $value, $field, count( $terms ) > 1 );
					if ( $weight * $quality > $max ) {
						$max   = $weight * $quality;
						$label = $field;
						$typo  = 0.65 === $quality;
					}
				}
			}
			if ( ! $max ) {
				return array();
			}
			// Break product ties by how early the description supplies the missing words.
			if ( $product && count( $terms ) > 1 && in_array( $label, array( 'excerpt', 'body' ), true ) ) {
				$value  = $data[ $label ][0];
				$at     = strpos( " $value ", " $term " );
				$offset = max( $offset, false === $at ? strlen( $value ) : $at );
			}
			$evidence[] = array( 'term' => $term, 'field' => $label, 'points' => round( $max, 2 ) );
			$score += $max;
			$why[]  = $label;
			if ( $typo ) {
				$why[] = 'typo';
			}
		}
		$score /= count( $terms );
		if ( $weights['model'] && preg_match( '/[a-z] \d/', $query ) && str_contains( " $title ", " $query " ) ) {
			// Prefer the complete model over a prefix shared with suffixed versions.
			$score = max( $score, $weights['model'] ) + ( str_ends_with( " $title", " $query" ) ? 8 : 6 );
			$why[] = 'model';
		}
		return array( 'score' => round( $score, 2 ), 'why' => array_values( array_unique( $why ) ), 'evidence' => $evidence, 'offset' => $offset );
	}

	/** Numbers and short identifiers never receive edit-distance matching. */
	private static function quality( string $term, string $stem, string $value, string $field, bool $multiple ): float {
		if ( str_contains( " $value ", " $term " ) ) {
			return 1;
		}
		if ( ! preg_match( '/^[a-z]{4,}$/D', $term ) ) {
			return 0;
		}
		$allow_typo = in_array( $field, array( 'title', 'category' ), true ) && strlen( $term ) <= 30;
		// Another term can retrieve the candidate when the second letter is mistyped.
		$prefix = substr( $term, 0, $allow_typo && $multiple && strlen( $term ) >= 8 ? 1 : 2 );
		if ( ! str_contains( $value, $prefix ) ) {
			return 0;
		}
		// Short vowel inflections need another meaningful term.
		$short = $multiple && preg_match( '/^[a-z]{3}[aeiou]$/D', $term ) ? substr( $term, 0, 3 ) : '';
		$quality  = 0;
		foreach ( explode( ' ', $value ) as $word ) {
			if ( ( $short && preg_match( '/^' . $short . '[aeiou]$/D', $word ) ) || $word === $stem || ( str_starts_with( $word, substr( $term, 0, 2 ) ) && Normalizer::stem( $word ) === $stem ) ) {
				// Preserve regular -ica/-ice pairs over a folded -ić with the same stem.
				return str_ends_with( $term, 'ice' ) && str_ends_with( $word, 'ic' ) ? 0.93 : 0.94;
			}
			if ( ! $allow_typo || ! preg_match( '/^[a-z]+$/D', $word ) ) {
				continue;
			}
			if ( $multiple && strlen( $term ) >= 6 && substr( $word, 1 ) === $term ) {
				$quality = 0.65;
			}
			if ( ! str_starts_with( $word, $prefix ) || abs( strlen( $term ) - strlen( $word ) ) > 1 ) {
				continue;
			}
			if ( strlen( $term ) >= 6 && 1 === levenshtein( $term, $word ) ) {
				$quality = 0.65;
			}
			if ( ( $multiple || strlen( $term ) >= 6 ) && self::transposed( $term, $word ) ) {
				$quality = 0.65;
			}
		}
		return $quality;
	}

	/** Accept exactly one adjacent swap, leaving all other letters in place. */
	private static function transposed( string $term, string $word ): bool {
		if ( strlen( $term ) !== strlen( $word ) ) {
			return false;
		}
		for ( $i = 0; $i < strlen( $term ) - 1; ++$i ) {
			if ( $term[ $i ] !== $word[ $i ] ) {
				return $term[ $i ] === $word[ $i + 1 ] && $term[ $i + 1 ] === $word[ $i ]
					&& substr( $term, $i + 2 ) === substr( $word, $i + 2 );
			}
		}
		return false;
	}
}
