<?php
/**
 * Derived search fields of public documents.
 *
 * @package WPCortex
 */

namespace WPCortex\Search;

use WPCortex\Indexing\Chunker;
use WPCortex\Indexing\Document;
use WPCortex\Indexing\IndexRun;
use WPCortex\Settings;
use WPCortex\Storage\Database;
use WPCortex\Storage\Storage;

defined( 'ABSPATH' ) || exit;

final class SearchIndex {

	/** A policy change invalidates old search data until the next sync. */
	public static function signature(): string {
		$settings = Settings::all();
		return md5( wp_json_encode( array( 5, $settings['field_scopes'], $settings['public_post_types'], $settings['meta_keys'], $settings['index_acf'], $settings['index_yoast'] ) ) );
	}

	/** Keep body text separate from additional chunks such as reviews. */
	public static function fields( Document $doc ): array {
		$data = array(
			'title'   => array( Normalizer::text( $doc->title ) ),
			'excerpt' => array( Normalizer::text( $doc->excerpt ) ),
			'body'    => array( Normalizer::text( Chunker::html_to_text( $doc->body_html ) ) ),
		);
		// Only suppress taxonomy duplicates when the labeled field survived for_scope().
		$attributes = array_column( $doc->fields, 'attribute_name' );
		foreach ( $doc->fields as $field ) {
			if ( ! empty( $field['variation_axis'] ) || ( 'taxonomy' === $field['source'] && in_array( $field['name'], $attributes, true ) ) ) {
				continue;
			}
			$key   = $field['source'] . ':' . $field['name'];
			$value = $field['value'];
			switch ( $key ) {
				case 'woocommerce:sku':
				case 'meta:_sku':
					$data['sku'][] = Normalizer::sku( $value, false );
					break;
				case 'woocommerce:variations.sku':
					$data['variation_sku'][ $field['child'] ] = Normalizer::sku( $value, false );
					break;
				case 'woocommerce:featured':
				case 'woocommerce:popularity':
					$data[ $field['name'] ][] = (int) $value;
					break;
				case 'woocommerce:stock_status':
					$data['stock'][] = $value;
					break;
				case 'woocommerce:variations':
					$data['variation'][ $field['child'] ] = Normalizer::text( $field['options'] );
					if ( $field['any'] ) {
						$data['any'][ $field['child'] ] = $field['any'];
					}
					break;
				case 'woocommerce:variations.axes':
					$data['axes'][ $field['axis'] ][] = Normalizer::text( $value );
					break;
				case 'woocommerce:review':
					// Ignore the generated review ID, date and verification metadata.
					$data['review'][] = Normalizer::text( $field['review_text'] );
					break;
				case 'woocommerce:attributes':
					$data['attributes'][] = Normalizer::text( $value );
					break;
				case 'taxonomy:category':
				case 'taxonomy:product_cat':
					$data['category'][] = Normalizer::text( $value );
					break;
				default:
					if ( in_array( $field['source'], array( 'taxonomy', 'acf', 'meta' ), true ) ) {
						$data['attributes'][] = Normalizer::text( $value );
					}
			}
		}
		return $data;
	}

	/** Entire identifiers become single FTS tokens without punctuation collisions. */
	public static function tokens( array $data ): string {
		$tokens = array();
		unset( $data['any'], $data['stock'], $data['featured'], $data['popularity'] );
		if ( isset( $data['axes'] ) ) {
			$data['axes'] = array_merge( ...array_values( $data['axes'] ) );
		}
		foreach ( $data as $field => $values ) {
			foreach ( $values as $value ) {
				if ( in_array( $field, array( 'sku', 'variation_sku' ), true ) ) {
					$tokens[] = 'sku' . bin2hex( Normalizer::sku( $value ) );
				} else {
					$tokens[] = $value;
					foreach ( Normalizer::dimensions( $value ) as $guess ) {
						preg_match_all( '/\bmillimeters\d+(?:p\d+)?\b/', $guess, $sizes );
						array_push( $tokens, ...$sizes[0] );
					}
				}
			}
		}
		return implode( ' ', $tokens );
	}

	/** Existing v1 databases have no search rows until a full sync. */
	public static function ready(): bool {
		$run = IndexRun::state();
		if ( $run && empty( $run['search_ready'] ) && ( 'completed' !== $run['status'] || $run['failed'] ) ) {
			return false;
		}
		if ( ! is_file( Storage::db_path( Storage::SCOPE_PUBLIC ) ) ) {
			return false;
		}
		$pdo = Database::get( Storage::SCOPE_PUBLIC )->pdo();
		$sql = $pdo->prepare( 'SELECT COUNT(*), COUNT(s.rowid) FROM documents d LEFT JOIN search_fts s ON s.rowid = d.id AND s.policy = ?' );
		$sql->execute( array( self::signature() ) );
		list( $total, $ready ) = $sql->fetch( \PDO::FETCH_NUM );
		return $total > 0 && $total === $ready;
	}

	/** Retrieve all candidates for site pagination, including explicit rule targets. */
	public static function candidates( string $query, array $variants, array $ids ): \Generator {
		$match = array( '"sku' . bin2hex( Normalizer::sku( $query ) ) . '"' );
		foreach ( $variants as $variant ) {
			$terms = Normalizer::terms( $variant );
			foreach ( $terms as $term ) {
				// A prefix only retrieves candidates. Ranking still requires every term.
				$prefix  = preg_match( '/^[a-z]{5,}$/D', $term ) ? substr( $term, 0, 2 ) : Normalizer::stem( $term );
				$match[] = '"' . $prefix . '"*';
				// Short words use a full token prefix, so a swapped ending needs its own lookup.
				if ( count( $terms ) > 1 && preg_match( '/^[a-z]{4}$/D', $term ) ) {
					$match[] = '"' . substr( $term, 0, 2 ) . $term[3] . $term[2] . '"';
				}
				if ( ctype_digit( $term ) ) {
					$match[] = '"millimeters' . $term . '"';
				}
			}
		}
		$sql = 'SELECT d.object_id, d.subtype, d.title, s.data FROM documents d JOIN search_fts s ON s.rowid = d.id
			WHERE s.policy = ? AND d.object_type = \'post\' AND d.status = \'publish\'
			AND d.id IN (SELECT rowid FROM search_fts WHERE search_fts MATCH ?';
		if ( $ids ) {
			$sql .= ' UNION SELECT id FROM documents WHERE object_id IN (' . implode( ',', array_map( 'absint', $ids ) ) . ')';
		}
		$stmt = Database::get( Storage::SCOPE_PUBLIC )->pdo()->prepare( $sql . ')' );
		$stmt->execute( array( self::signature(), implode( ' OR ', array_unique( $match ) ) ) );
		while ( $row = $stmt->fetch() ) {
			$row['data'] = json_decode( $row['data'], true, 512, JSON_THROW_ON_ERROR );
			yield (int) $row['object_id'] => $row;
		}
	}
}
