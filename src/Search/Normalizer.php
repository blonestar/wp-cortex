<?php
/**
 * Search keys shared by indexing and lookup.
 *
 * @package WPCortex
 */

namespace WPCortex\Search;

defined( 'ABSPATH' ) || exit;

final class Normalizer {

	/** Never transliterate identifiers or strip their punctuation. */
	public static function sku( string $value, bool $compact = true ): string {
		return preg_replace( '/\s+/u', $compact ? '' : ' ', mb_strtolower( trim( $value ) ) );
	}

	/** Fold Serbian scripts and equivalent units, preserving boundaries in model names. */
	public static function text( string $value ): string {
		$value = strtr(
			// Compact generations have a single case-insensitive rule key.
			mb_strtolower( preg_replace( '/\b(?<![.,])([2-6])G\b/iu', '$1 networkg', $value ) ),
			array(
				'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'ђ' => 'dj',
				'е' => 'e', 'ж' => 'z', 'з' => 'z', 'и' => 'i', 'ј' => 'j', 'к' => 'k',
				'л' => 'l', 'љ' => 'lj', 'м' => 'm', 'н' => 'n', 'њ' => 'nj', 'о' => 'o',
				'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'ћ' => 'c', 'у' => 'u',
				'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'c', 'џ' => 'dz', 'ш' => 's',
				'č' => 'c', 'ć' => 'c', 'ž' => 'z', 'š' => 's', 'đ' => 'dj', 'ø' => ' ', '×' => 'x',
			)
		);
		$value = preg_replace( '/\p{M}+/u', '', str_replace( '²', '2', $value ) );
		// A stand-alone edition letter after an alphanumeric model is not a mass unit.
		$value = preg_replace( '/\b([a-z]{1,5}\d+)\s+g\b/u', '$1 / g', $value );
		// Keep the thread designation as well as its dimensions.
		$value = preg_replace( '/\bm\s*(\d+)\s*x\s*(?=\d)/u', 'm $1 / $1x', $value );
		// Parse decimal groups before punctuation or model boundaries can split them.
		$value = preg_replace_callback(
			'/\d+(?:[.,]\d+)?(?:\s*x\s*\d+(?:[.,]\d+)?){0,2}\s*(mm|cm|m|kg|gr?)\b|\d+(?:[.,]\d+)?(?:\s*x\s*\d+(?:[.,]\d+)?){1,2}\b/u',
			static function ( $match ) {
				$unit   = $match[1] ?? '';
				$factor = array( '' => 1, 'mm' => 1, 'cm' => 10, 'm' => 1000, 'kg' => 1000, 'g' => 1, 'gr' => 1 );
				$prefix = '' === $unit ? '' : ( str_contains( $unit, 'g' ) ? 'grams' : 'millimeters' );
				preg_match_all( '/\d+(?:[.,]\d+)?/', $match[0], $numbers );
				$parts = array();
				foreach ( $numbers[0] as $number ) {
					if ( in_array( $unit, array( '', 'mm', 'g', 'gr' ), true ) && preg_match( '/^[1-9]\d{0,2}\.\d{3}$/D', $number ) ) {
						$number = str_replace( '.', '', $number );
					}
					$amount  = (float) str_replace( ',', '.', $number ) * $factor[ $unit ];
					$parts[] = $prefix . str_replace( '.', 'p', (string) $amount );
				}
				return ' ' . implode( '' === $unit ? ' x ' : ' ', $parts ) . ' ';
			},
			$value
		);
		$value = preg_replace( '/(?<=\d)\s*x\s*(?=millimeters\d)/', ' ', $value );
		$value = preg_replace( '/\b(?:(?:millimeters|grams)\d+(?:p\d+)?|\d+p\d+)\b(*SKIP)(*F)|(?<=\d)(?=\p{L})|(?<=\p{L})(?=\d)/u', ' ', $value );
		return trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $value ) );
	}

	/** Offer the mass interpretation of an ambiguous compact mobile generation. */
	public static function weight_reading( string $text ): string {
		return preg_replace( '/\b([2-6]) networkg\b/', 'grams$1', $text );
	}

	/** Infer one common scale only for a whole unitless dimension group. */
	public static function dimensions( string $text ): array {
		if ( ! preg_match( '/\b\d{1,6}(?:p\d+)?(?: x \d{1,6}(?:p\d+)?){1,2}\b/', $text, $match ) ) {
			return array();
		}
		$alternatives = array();
		foreach ( array( 1, 10 ) as $scale ) {
			$parts = array_map(
				static fn( $n ) => 'millimeters' . str_replace( '.', 'p', (string) ( (float) str_replace( 'p', '.', $n ) * $scale ) ),
				explode( ' x ', $match[0] )
			);
			$alternatives[] = str_replace( $match[0], implode( ' ', $parts ), $text );
		}
		return $alternatives;
	}

	/** Ignore connectors only, never discard a number. */
	public static function terms( string $text ): array {
		return array_values( array_diff( explode( ' ', $text ), array( '', 'za', 'od', 'sa', 'na', 'u', 'i', 'the', 'for', 'of', 'and' ) ) );
	}

	/** Conservative inflection matching for longer words. */
	public static function stem( string $word ): string {
		// Serbian adjective forms can use either -čji or -čiji (also -žji and -šji).
		$word = preg_replace( '/([czs])ij([aeiou])$/D', '$1j$2', $word );
		return preg_replace( '/^([a-z]{4,}?)(?:ima|ama|og|om|oj|ih|a|e|i|u|o|s)$/D', '$1', $word );
	}
}
