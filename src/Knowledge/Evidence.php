<?php
/**
 * Bounded, local evidence for the visitor knowledge review.
 *
 * @package WPCortex
 */

namespace WPCortex\Knowledge;

use WPCortex\Chat\VisitorChatStore;
use WPCortex\Chat\Tools\Public\GetPage;
use WPCortex\Embeddings\VectorCodec;
use WPCortex\Search\SearchService;
use WPCortex\Storage\Database;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Rebuild evidence from live sources. A deleted conversation or withdrawn page cannot
 * survive as a cached excerpt. No embedding provider is attached to this search.
 */
final class Evidence {

	private SearchService $search;
	private array $types;
	private array $routine = array();
	private array $terms = array();
	private array $stock = array();
	public array $cases = array();
	public int $chats = 0;
	public int $turns = 0;
	public array $rules = array();
	public int $entries = 0;
	public bool $limited = false;

	/**
	 * Gather active rules and facts separately. Only compare facts with public pages.
	 */
	public function __construct( string $action = 'local', string $entry_id = '' ) {
		$this->search = new SearchService( Database::get( 'public' ) );
		$this->types  = array_values( array_diff( Settings::post_types( 'public' ), array( 'attachment' ) ) );
		$rows         = array_filter( Library::rows(), static fn( $row ) => $row['active'] );
		$this->entries = count( $rows );
		$rows = Library::with_custom_instructions( $rows );
		if ( 'changed' !== $action && Analyzer::chats_enabled() ) {
			$profile = Behavior::settings();
			$this->rules = array_values( Library::rules( $rows ) );
			$this->rules[] = array(
				'id'       => 'behavior',
				'type'     => 'instruction',
				'title'    => __( 'Agent behavior', 'wp-cortex' ),
				'text'     => Behavior::instruction( $profile ),
				'revision' => $profile['revision'],
			);
			$this->conversations( 'ai' !== $action );
		}
		if ( 'detail' !== $action ) {
			$this->compare( $rows, $entry_id );
		}
		if ( in_array( $action, array( 'local', 'dismiss', 'retry' ), true ) && $this->types ) {
			$this->public_duplicates();
		}
		foreach ( $this->routine as $case ) {
			$this->add( $case );
		}
		$this->routine = array();
	}

	/**
	 * On save, compare only the edited entry with its neighbors and public pages.
	 */
	private function compare( array $rows, string $entry_id ): void {
		if ( '' !== $entry_id && ! isset( $rows[ $entry_id ] ) ) {
			return;
		}
		$facts = array();
		$rule_index = array();
		foreach ( $rows as $row ) {
			if ( count( $this->cases ) >= 800 ) {
				$this->limited = true;
				break;
			}
			$source = array_intersect_key( $row, array_flip( array( 'id', 'title', 'type', 'text' ) ) );
			$rule   = 'information' !== $row['type'];
			$words  = Library::words( $row['title'] . ' ' . $row['text'], ! $rule );
			$blob   = $rule ? null : Library::vector( $row );
			$vector = $blob ? VectorCodec::unpack( $blob ) : null;
			$norm = $vector ? sqrt( array_sum( array_map( static fn( $v ) => $v * $v, $vector ) ) ) : null;
			$neighbors = array();
			$pool = $facts;
			if ( $rule ) {
				// Only compare rules sharing vocabulary or normalized text.
				$pool = array();
				$candidate = array( 'words' => $words, 'source' => $source );
				$keys = array_keys( $words );
				$keys[] = 'exact:' . md5( mb_strtolower( trim( $source['text'] ) ) );
				foreach ( $keys as $key ) {
					$pool += $rule_index[ $key ] ?? array();
					$rule_index[ $key ][ $row['id'] ] = $candidate;
				}
			}
			// Keep the full review's top three when an earlier entry was edited.
			$focused = '' === $entry_id || $entry_id === $row['id'];
			if ( ! $focused && ! isset( $pool[ $entry_id ] ) ) {
				$pool = array();
			}
			foreach ( $pool as $previous ) {
				$other = $previous['words'];
				$overlap = count( array_intersect_key( $words, $other ) );
				$related = $overlap >= max( $rule ? 2 : 1, min( count( $words ), count( $other ) ) * ( $rule ? 0.45 : 0.25 ) );
				if ( ! $related && $vector && $previous['vector'] ) {
					$related = SearchService::similarity( $vector, $previous['vector'], $norm ) >= 0.72;
				}
				if ( $related || mb_strtolower( trim( $source['text'] ) ) === mb_strtolower( trim( $previous['source']['text'] ) ) ) {
					$score = $source['text'] === $previous['source']['text'] ? 2 : $overlap / max( 1, count( $words + $other ) );
					$neighbors[] = array( 'score' => $score, 'source' => $previous['source'] );
				}
			}
			usort( $neighbors, static fn( $a, $b ) => $b['score'] <=> $a['score'] );
			foreach ( array_slice( $neighbors, 0, 3 ) as $neighbor ) {
				if ( $focused || $entry_id === $neighbor['source']['id'] ) {
					$this->pair( $source, $neighbor['source'] );
				}
			}
			if ( ! $rule ) {
				$facts[ $row['id'] ] = array(
					'words'  => $words,
					'vector' => $blob,
					'source' => $source,
				);
				if ( ! $focused ) {
					continue;
				}
				foreach ( $this->pages( $row['title'] . ' ' . mb_substr( $row['text'], 0, 250 ) ) as $page ) {
					$this->pair( $source, $page );
				}
			}
		}
	}

	/**
	 * Also cover sites without manual entries. Recheck current visibility for every
	 * duplicate before displaying it. No page comparison goes to a provider here.
	 */
	private function public_duplicates(): void {
		$matches = $this->search->find_duplicates( 'content', array( 'post_types' => $this->types ) );
		$this->limited = $this->limited || $matches['total_groups'] > count( $matches['groups'] );
		foreach ( $matches['groups'] as $group ) {
			$pages = array();
			foreach ( $group['documents'] as $row ) {
				$page = $this->search->get_document( $row['id'] );
				if ( ! $page ) {
					continue;
				}
				$pages[] = array(
					'id'    => $row['id'],
					'type'  => 'page',
					'title' => $row['title'],
					'url'   => $row['url'],
					'text'  => mb_substr( $page['chunks'][0]['content'] ?? '', 0, 300 ),
				);
				if ( count( $pages ) >= 5 ) {
					break;
				}
			}
			if ( count( $pages ) > 1 ) {
				$this->add(
					array(
						'kind'    => 'pages',
						'local'   => 'duplicate',
						'sources' => $pages,
					)
				);
			}
		}
	}

	/**
	 * A bounded set of current, visitor-readable search results.
	 */
	private function pages( string $query ): array {
		$words = Library::words( $query );
		if ( ! $this->types || ! $words ) {
			return array();
		}
		$rows = $this->search->search(
			$query,
			array(
				'mode'       => 'keyword',
				'post_types' => $this->types,
				'limit'      => 3,
			)
		);
		return array_map(
			static fn( $row ) => array(
				'id'    => $row['id'],
				'type'  => 'page',
				'title' => $row['title'],
				'url'   => $row['url'],
				'text'  => $row['snippet'],
			),
			array_values( $rows )
		);
	}

	/**
	 * Differing numbers on the same topic are a reason to check units and conditions.
	 */
	private static function different_numbers( string $a, string $b ): bool {
		if ( ! preg_match_all( '/\d+(?:[.,]\d+)?/', $a, $left ) || ! preg_match_all( '/\d+(?:[.,]\d+)?/', $b, $right ) ) {
			return false;
		}
		return array_diff( $left[0], $right[0] ) && array_diff( $right[0], $left[0] )
			&& count( array_intersect_key( Library::words( $a ), Library::words( $b ) ) ) >= 2;
	}

	/**
	 * Exact copies preserve punctuation. Different quantities are a review hint only.
	 */
	private function pair( array $a, array $b ): void {
		$normalize = static fn( $s ) => preg_replace( '/\s+/u', ' ', trim( mb_strtolower( $s ) ) );
		$same      = $normalize( $a['text'] ) === $normalize( $b['text'] );
		$local     = '';
		if ( $same ) {
			$local = 'duplicate';
		} else {
			$shared = array_intersect_key( Library::words( $a['text'] ), Library::words( $b['text'] ) );
			if ( self::different_numbers( $a['text'], $b['text'] ) ) {
				$local = 'numbers';
			} elseif ( count( $shared ) >= 3 && count( $shared ) >= 0.75 * max( count( Library::words( $a['text'] ) ), count( Library::words( $b['text'] ) ) ) ) {
				$local = 'similar';
			}
		}
		$this->add(
			array(
				'kind'    => 'pair',
				'sources' => array( $a, $b ),
				'local'   => $local,
			)
		);
	}

	/**
	 * Stable keys invalidate a decision whenever the evidence changes.
	 */
	private function add( array $case ): void {
		if ( count( $this->cases ) >= 800 ) {
			$this->limited = true;
			return;
		}
		// Never key a decision on mutable contact masking, stock or current rule positions.
		$key = $case;
		if ( 'turn' === $case['kind'] ) {
			$key = array( $case['chat'], $case['turn'], $case['fingerprint'], $case['cited'] ?? array() );
			unset( $case['fingerprint'] );
		}
		$this->cases[ hash( 'sha256', wp_json_encode( $key ) ) ] = $case;
	}

	/**
	 * Scan all retained text exchanges before choosing candidates. Put potential
	 * problems ahead of routine turns, regardless of where they occurred.
	 */
	private function conversations( bool $display ): void {
		$store    = new VisitorChatStore();
		$priority = array();
		$deep = 'deep' === Analyzer::settings()['depth'];
		foreach ( $store->recent_ids( 50 ) as $id ) {
			$chat = $store->get( $id );
			if ( ! $chat ) {
				continue;
			}
			++$this->chats;
			$contact = (array) $chat['contact'];
			$turns   = array();
			$user    = '';
			// message_count includes older user messages trimmed from the retained transcript.
			$number = $chat['message_count'] - count( array_filter( $chat['transcript'], static fn( $item ) => 'user' === ( $item['role'] ?? '' ) ) );
			$preference = 'unknown';
			$channels = array();
			$seen    = array();
			$reply   = '';
			$last    = null;
			foreach ( $chat['transcript'] as $item ) {
				$role = $item['role'] ?? '';
				if ( 'sources' === $role && null !== $last ) {
					$turns[ $last ]['cited'] = array_slice( array_column( $item['sources'] ?? array(), 'id' ), 0, 6 );
					$last = null;
					continue;
				}
				if ( 'error' === $role ) {
					$user = '';
				}
				if ( 'user' === $role ) {
					++$number;
					$last = null;
					$user = empty( $item['image'] ) ? trim( $item['text'] ?? '' ) : '';
					continue;
				}
				if ( 'assistant' !== $role || '' === $user ) {
					continue;
				}
				++$this->turns;
				$text     = $item['text'] ?? '';
				$trace    = $item['knowledge_trace'] ?? null;
				$fingerprint = hash( 'sha256', wp_json_encode( array( $user, $text, $trace ) ) );
				$preference = Behavior::contact( $preference, $user, $reply, $channels );
				$refused  = $trace['declined'] ?? ( 'declined' === $preference );
				$question = mb_substr( Library::redact( $user, $contact ), 0, 500 );
				$answer   = Library::redact( $text, $contact );
				$key      = Library::normalize( $question );
				$signals  = array();
				if ( $refused && Behavior::offers_contact( $text ) ) {
					$signals[] = 'contact';
				}
				if ( isset( $seen[ $key ] ) && Library::words( $key ) ) {
					$signals[] = 'repeat';
				}
				$seen[ $key ] = true;
				if ( Behavior::extra_choices( $user, $text ) ) {
					$signals[] = 'count';
				}
				if ( Behavior::challenged( $user ) ) {
					$signals[] = 'correction';
				}
				if ( preg_match( '/\b(?:my mistake|i was wrong|you are right|you were right|correction|pogresio|ispravka|u pravu|imate pravo|у праву|исправка|погрешио)\b/iu', remove_accents( $text ) ) ) {
					$signals[] = 'reversal';
				}
				if ( preg_match( '/\b(?:does not exist|no results|not available|cannot find|don.t have|nema(?! problema)|nemamo|ne postoji|ne vidim|nije dostup\w*|не постоји|нема|не видим)\b/iu', $text ) ) {
					$signals[] = 'absence';
				}
				if ( preg_match( '/\b(?:no reviews?|nema recenzija|nema ocena|нема рецензија)\b/iu', $text ) ) {
					$signals[] = 'absence';
				}
				if ( preg_match( '/\b(?:wrong price|different price|pogresna cena|druga cena|cena nije|погрешна цена)\b/iu', remove_accents( $user ) ) ) {
					$signals[] = 'price';
				}
				if ( $trace ) {
					foreach ( $trace['queries'] as &$query ) {
						$query['query'] = Library::redact( $query['query'], $contact );
						if ( ! $query['pages'] && ! $query['entries'] ) {
							$signals[] = 'empty';
						}
					}
					unset( $query );
				}
				if ( preg_match( '/\b(?:out of stock|not in stock|unavailable (?:chairs|products|items)|ni(?:je|su) na stanju|nema na zalihama|нису на стању|није на стању)\b/iu', $user ) ) {
					$signals[] = 'stock';
				}
				$last = count( $turns );
				$turns[] = array(
					'kind'     => 'turn',
					'fingerprint' => $fingerprint,
					'chat'     => $id,
					'turn'     => $number,
					'question' => $question,
					'answer'   => mb_strlen( $answer ) > 1200 ? mb_substr( $answer, 0, 700 ) . ' … ' . mb_substr( $answer, -500 ) : $answer,
					'trace'    => $trace,
					'signals'  => $signals,
					'declined' => $refused,
				);
				$user  = '';
				$reply = $text;
			}

			foreach ( $turns as $i => $case ) {
				$next = $turns[ $i + 1 ] ?? null;
				if ( $next && array_intersect( $next['signals'], array( 'correction', 'reversal', 'repeat', 'stock', 'price' ) ) ) {
					// Reopen an earlier verdict only when new evidence challenges it.
					$case['fingerprint'] = hash( 'sha256', $case['fingerprint'] . $next['fingerprint'] );
					$case['signals'][] = 'challenged';
					$case['signals'] = array_merge( $case['signals'], array_intersect( $next['signals'], array( 'stock', 'price' ) ) );
				}
				$case['signals'] = array_values( array_unique( $case['signals'] ) );
				if ( ! $case['signals'] && ! Library::words( $case['question'] ) ) {
					continue;
				}
				$case['previous'] = $i ? array(
					'question' => $turns[ $i - 1 ]['question'],
					'answer'   => $turns[ $i - 1 ]['answer'],
				) : null;
				$case['followup'] = $next['question'] ?? '';
				$case['applied'] = array();
				foreach ( $this->rules as $index => $rule ) {
					$revision = 'behavior' === $rule['id'] ? ( $case['trace']['behavior'] ?? null ) : ( $case['trace']['entries'][ $rule['id'] ] ?? null );
					if ( $revision === $rule['revision'] ) {
						$case['applied'][] = $index;
						if ( 'rule' === $rule['type'] && ! isset( $case['rule'] ) && self::different_numbers( $rule['text'], $case['answer'] ) ) {
							$case['signals'][] = 'rule';
							$case['rule'] = $rule;
						}
					}
				}
				$case['local'] = $case['signals'] ? 'behavior' : '';
				if ( in_array( 'contact', $case['signals'], true ) && ! empty( $case['trace']['declined'] ) ) {
					$case['local'] = 'violation';
				} elseif ( isset( $case['rule'] ) ) {
					$case['local'] = 'numbers';
				}
				$rank = 5;
				foreach ( array( array( 'contact' ), array( 'stock', 'price', 'count' ), array( 'correction', 'challenged', 'reversal', 'repeat' ), array( 'absence', 'empty' ), array( 'rule' ) ) as $level => $signals ) {
					if ( array_intersect( $case['signals'], $signals ) ) {
						$rank = $level;
						break;
					}
				}
				if ( 5 === $rank ) {
					// A current stock reminder alone cannot promote a routine turn to targeted review.
					$case['current_stock'] = $display && ! empty( $case['cited'] ) && $this->unavailable( $case['cited'] );
					if ( ! $deep && ! $case['current_stock'] ) {
						continue;
					}
				}
				if ( count( $priority[ $rank ] ?? array() ) < 800 ) {
					$priority[ $rank ][] = $case;
				} else {
					$this->limited = true;
				}
			}
		}
		$this->routine = $priority[5] ?? array();
		unset( $priority[5] );
		ksort( $priority );
		foreach ( $priority as $cases ) {
			foreach ( $cases as $case ) {
				$this->add( $case );
			}
		}
	}

	/**
	 * Use only current public stock to flag cited products for human verification.
	 */
	private function unavailable( array $ids ): bool {
		if ( in_array( 'product', $this->types, true ) ) {
			foreach ( $ids as $id ) {
				if ( isset( $this->stock[ $id ] ) ) {
					if ( $this->stock[ $id ] ) {
						return true;
					}
					continue;
				}
				$this->stock[ $id ] = false;
				$doc = $this->search->get_document( (int) $id );
				if ( 'product' !== ( $doc['subtype'] ?? '' ) ) {
					continue;
				}
				foreach ( $doc['fields'] as $field ) {
					if ( 'woocommerce' === $field['source'] && 'stock_status' === $field['name'] && 'outofstock' === $field['value'] ) {
						$this->stock[ $id ] = true;
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Distinguish private review text from a missing index field. Only a boolean leaves
	 * the admin database and this diagnostic is never part of the provider payload.
	 */
	private function review_scope( int $id ): string {
		$sql = "SELECT 1 FROM fields f JOIN documents d ON f.document_id = d.id
			WHERE d.object_type = 'post' AND d.object_id = ? AND f.source = 'woocommerce' AND f.name = 'review' LIMIT 1";
		$stmt = Database::get( 'admin' )->pdo()->prepare( $sql );
		$stmt->execute( array( $id ) );
		return $stmt->fetchColumn() ? 'scope' : 'index';
	}

	/**
	 * Fetch fresh public evidence only for a display or the selected provider batch.
	 */
	public function exchange( array $case, bool $display, bool $summary = false ): array {
		if ( 'turn' !== $case['kind'] ) {
			return $case;
		}
		$query   = $case['question'];
		$trace   = $case['trace'];
		if ( 'behavior' === $case['local'] && array_intersect( array( 'absence', 'empty' ), $case['signals'] ) ) {
			if ( ! isset( $trace['tools'] ) ) {
				$case['local'] = 'uncertain';
			} elseif ( ! $trace['queries'] && ! $trace['reads'] && ! $trace['tools'] ) {
				$case['local'] = 'unchecked';
			}
		}
		// Flag the original empty search in the list. Verify a possible gap on opening.
		if ( $summary ) {
			if ( ! empty( $case['current_stock'] ) ) {
				$case['signals'][] = 'stock';
				$case['local'] = 'behavior';
			}
			return $case;
		}
		$sources = $this->pages( $query );
		foreach ( array_slice( Library::match( $query, null, 'keyword', $this->terms ), 0, 2 ) as $match ) {
			$sources[] = array_intersect_key( $match, array_flip( array( 'id', 'title', 'type', 'text', 'revision' ) ) );
		}
		foreach ( $sources as &$source ) {
			$source['returned'] = null;
			if ( ! $trace ) {
				continue;
			}
			if ( 'page' === $source['type'] ) {
				if ( ! in_array( $source['id'], $trace['pages'], true ) ) {
					$source['returned'] = false;
				} elseif ( in_array( hash( 'sha256', $source['title'] . "\n" . $source['text'] ), (array) ( $trace['excerpts'][ $source['id'] ] ?? array() ), true ) ) {
					$source['returned'] = true;
				}
			} elseif ( ! isset( $trace['entries'][ $source['id'] ] ) ) {
				$source['returned'] = false;
			} elseif ( $trace['entries'][ $source['id'] ] === $source['revision'] ) {
				$source['returned'] = true;
			}
		}
		unset( $source );

		$reads = $trace['reads'] ?? array();
		$ids = array_unique( array_merge( array_keys( $reads ), $case['cited'] ?? array(), $trace['pages'] ?? array(), array_column( $sources, 'id' ) ) );
		$reviews = preg_match( '/\b(?:reviews?|recenzij\w*|рецензиј\w*)\b/iu', $query . ' ' . $case['answer'] );
		foreach ( array_slice( $ids, 0, 8 ) as $id ) {
			if ( ! is_numeric( $id ) ) {
				continue;
			}
			$doc = $this->search->get_document( (int) $id );
			if ( ! $doc || ! in_array( $doc['subtype'], $this->types, true ) ) {
				continue;
			}
			$page = array( 'id' => $id, 'type' => 'page', 'title' => $doc['title'], 'url' => $doc['url'] );
			$payload = GetPage::preview( $doc, (int) $id );
			$seen = isset( $reads[ $id ] ) && hash( 'sha256', wp_json_encode( $payload ) ) === $reads[ $id ]['hash'];
			if ( $seen ) {
				$lines = array();
				foreach ( $payload['fields'] as $field ) {
					$lines[] = $field['name'] . ': ' . $field['value'];
				}
				$sources[] = $page + array(
					'text'      => mb_substr( implode( "\n", array_merge( $lines, array_column( $payload['content'], 'text' ) ) ), 0, 3000 ),
					'returned'  => true,
					'read'      => true,
					'truncated' => $payload['truncated'],
				);
			}
			if ( 'product' !== $doc['subtype'] ) {
				continue;
			}
			$fields = array_column( array_filter( $doc['fields'], static fn( $f ) => 'woocommerce' === $f['source'] ), 'value', 'name' );
			if ( $display && ! empty( $fields['stock_status'] ) && in_array( $id, $case['cited'] ?? array(), true ) ) {
				$sources[] = $page + array( 'text' => 'Current indexed stock_status: ' . $fields['stock_status'], 'stock' => true, 'returned' => null );
				if ( 'outofstock' === $fields['stock_status'] && ! in_array( 'stock', $case['signals'], true ) ) {
					$case['signals'][] = 'stock';
					$case['local'] = $case['local'] ?: 'behavior';
				}
			}
			if ( $reviews && isset( $fields['review_count'] ) ) {
				$count = (int) $fields['review_count'];
				$delivered = $seen && in_array( 'review_count', array_column( $payload['fields'], 'name' ), true );
				$sources[] = $page + array(
					'text'     => 'review_count: ' . $count,
					'returned' => $delivered ? true : null,
				);
				if ( $display && $count && ! isset( $fields['review'] ) && ( isset( $reads[ $id ] ) || in_array( $id, $case['cited'] ?? array(), true ) ) ) {
					$case['diagnostics'][ $id ] = $this->review_scope( (int) $id );
				}
			}
		}
		$case['sources'] = $sources;
		if ( ! $sources && 'behavior' === $case['local'] && in_array( 'empty', $case['signals'], true ) ) {
			$case['local'] = 'gap';
		}
		return $case;
	}
}
