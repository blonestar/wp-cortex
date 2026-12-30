<?php
/**
 * Keeps the index up to date as content changes.
 *
 * @package WPCortex
 */

namespace WPCortex\Indexing;

use WPCortex\Settings;
use WPCortex\Storage\Database;
use WPCortex\Storage\Lock;
use WPCortex\Storage\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Queues changed posts and indexes them in the background via WP-Cron.
 */
final class PostSync {

	public const RETRY_HOOK = 'wp_cortex_retry_enqueue';
	public const CRON_HOOK  = 'wp_cortex_process_queue';

	public const QUEUE_OPTION     = 'wp_cortex_sync_queue';
	public const LAST_SYNC_OPTION = 'wp_cortex_last_sync';

	private const BATCH = 50;

	/**
	 * Attachment meta keys that feed the media extractor.
	 */
	private const MEDIA_META_KEYS = array( '_wp_attachment_image_alt', '_wp_attachment_metadata', '_wp_attached_file' );

	/**
	 * Post IDs collected during this request.
	 *
	 * @var array<int, int>
	 */
	private array $pending = array();

	/** A global form or shared template can affect multiple product assignments. */
	private bool $refresh_forms = false;

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( self::RETRY_HOOK, array( $this, 'enqueue' ) );
		add_action( self::CRON_HOOK, array( $this, 'process_queue' ) );

		if ( ! Settings::get( 'auto_sync' ) ) {
			return;
		}

		add_action( 'post_updated', array( $this, 'on_related_change' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'queue_related' ), 10, 2 );
		add_action( 'save_post', array( $this, 'on_save_post' ), 20, 1 );
		add_action( 'deleted_post', array( $this, 'on_post_change' ), 10, 1 );
		add_action( 'trashed_post', array( $this, 'on_post_change' ), 10, 1 );
		add_action( 'untrashed_post', array( $this, 'on_post_change' ), 10, 1 );
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( 'edited_term', array( $this, 'on_term_change' ), 10, 3 );
		add_action( 'delete_term', array( $this, 'on_term_change' ), 10, 5 );
		add_action( 'set_object_terms', array( $this, 'on_post_change' ), 10, 1 );
		add_action( 'added_post_meta', array( $this, 'on_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'on_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'on_meta_change' ), 10, 3 );
		add_action( 'wp_media_attach_action', array( $this, 'on_media_attach' ), 10, 2 );
		if ( function_exists( 'wc_get_product' ) ) {
			add_action( 'wp_update_comment_count', array( $this, 'queue_product' ) );
			add_action( 'added_comment_meta', array( $this, 'on_review_meta' ), 10, 3 );
			add_action( 'updated_comment_meta', array( $this, 'on_review_meta' ), 10, 3 );
			add_action( 'deleted_comment_meta', array( $this, 'on_review_meta' ), 10, 3 );
			add_action( 'woocommerce_updated_product_sales', array( $this, 'queue_product' ) );
			add_action( 'woocommerce_product_set_stock_status', array( $this, 'on_post_change' ) );
			add_action( 'woocommerce_variation_set_stock_status', array( $this, 'on_post_change' ) );
			add_action( 'before_delete_post', array( $this, 'on_post_change' ) );
		}
		add_action( 'shutdown', array( $this, 'flush' ) );
	}

	/**
	 * A related post's label can change independently of the post containing it.
	 */
	public function on_related_change( $id, $after, $before ): void {
		if ( $after->post_parent !== $before->post_parent && in_array( $before->post_type, array( 'product_variation', 'question_answer', 'tm_product_cp' ), true ) ) {
			$this->queue_product( $before->post_parent );
		}
		if ( $after->post_title !== $before->post_title || $after->post_status !== $before->post_status || $after->post_password !== $before->post_password ) {
			$this->queue_related( $id, $before );
		}
	}

	/**
	 * Look up existing indexed ACF labels without storing extra relationship data.
	 */
	public function queue_related( $id, $before ): void {
		if ( ! Settings::get( 'index_acf' ) || ! function_exists( 'get_field_objects' ) || wp_is_post_revision( $id ) ) {
			return;
		}

		$title = trim( wp_strip_all_tags( html_entity_decode( $before->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		if ( '' === $title ) {
			return;
		}

		foreach ( Storage::SCOPES as $scope ) {
			if ( ! is_file( Storage::db_path( $scope ) ) ) {
				continue;
			}

			try {
				$stmt = Database::get( $scope )->pdo()->prepare( "SELECT DISTINCT d.object_id FROM fields f JOIN documents d ON d.id = f.document_id WHERE f.source = 'acf' AND instr(f.value, ?) > 0" );
				$stmt->execute( array( $title ) );
				foreach ( $stmt->fetchAll( \PDO::FETCH_COLUMN ) as $related ) {
					$this->queue( (int) $related );
				}
			} catch ( \Throwable $e ) {
				// An unavailable index must never block the original WordPress save.
				continue;
			}
		}
	}

	/**
	 * Save hook.
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_save_post( $post_id ): void {
		$this->queue( (int) $post_id );
		$this->queue_attachments( (int) $post_id );
	}

	/**
	 * Generic post change hook (first argument is the post ID).
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_post_change( $post_id ): void {
		$this->queue( (int) $post_id );
	}

	/**
	 * Status transition hook.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public function on_transition( $new_status, $old_status, $post ): void {
		if ( $new_status !== $old_status && $post instanceof \WP_Post ) {
			$this->queue( $post->ID );
			$this->queue_attachments( $post->ID );
		}
	}

	/**
	 * Media library attach/detach hook.
	 *
	 * @param string $action        "attach" or "detach".
	 * @param int    $attachment_id Attachment ID.
	 */
	public function on_media_attach( $action, $attachment_id ): void {
		$this->queue( (int) $attachment_id );
	}

	/**
	 * Refresh assigned posts when a term is renamed or removed.
	 */
	public function on_term_change( $id, $tt_id, $taxonomy, $deleted = null, $objects = null ): void {
		$ids = $objects ?? get_objects_in_term( $id, $taxonomy );
		if ( is_array( $ids ) ) {
			foreach ( $ids as $post_id ) {
				$this->queue( (int) $post_id );
			}
		}
	}

	/**
	 * Refresh indexed post fields and product dependencies.
	 *
	 * @param int|int[] $meta_id Meta ID(s).
	 * @param int       $post_id Post ID.
	 * @param string    $key     Meta key.
	 */
	public function on_meta_change( $meta_id, $post_id, $key ): void {
		if ( str_starts_with( (string) $key, '_yoast_wpseo_' )
			|| in_array( $key, (array) Settings::get( 'meta_keys' ), true )
			|| ( function_exists( 'wc_get_product' ) && (
				in_array( $key, array( 'total_sales', '_sku', '_price', '_regular_price', '_sale_price', '_stock_status', '_weight', '_length', '_width', '_height', '_product_attributes', '_ywqa_type', '_tax_class', '_tax_status' ), true )
				|| str_starts_with( $key, 'attribute_' ) || str_starts_with( $key, 'tm_meta' )
			) )
			|| $this->is_acf_meta( (int) $post_id, (string) $key )
			|| ( Settings::index_media() && in_array( $key, self::MEDIA_META_KEYS, true ) )
		) {
			$this->queue( (int) $post_id );
		}
	}

	/**
	 * Refresh the product for comment recounts and changes to child objects.
	 */
	public function queue_product( $post_id ): void {
		// A YITH answer points to a question, which points to the product.
		if ( $post_id && 'question_answer' === get_post_type( $post_id ) ) {
			$post_id = wp_get_post_parent_id( $post_id );
		}
		if ( $post_id && 'product' === get_post_type( $post_id ) ) {
			$this->queue( (int) $post_id );
		}
	}

	/**
	 * Ratings and verified purchase labels can change independently of the text.
	 */
	public function on_review_meta( $meta_id, $comment_id, $key ): void {
		if ( ! in_array( $key, array( 'rating', 'verified' ), true ) ) {
			return;
		}

		$comment = get_comment( $comment_id );
		if ( $comment ) {
			$this->queue_product( $comment->comment_post_ID );
		}
	}

	/**
	 * ACF stores the field reference under an underscore-prefixed key.
	 */
	private function is_acf_meta( int $post_id, string $key ): bool {
		if ( ! Settings::get( 'index_acf' ) || ! function_exists( 'get_field_objects' ) ) {
			return false;
		}

		$reference = get_post_meta( $post_id, '_' . ltrim( $key, '_' ), true );
		return is_string( $reference ) && str_starts_with( $reference, 'field_' );
	}

	/**
	 * Queues the media attached to a post: their inherited status (and so their
	 * eligibility) follows the post's status and password.
	 *
	 * @param int $post_id Parent post ID.
	 */
	private function queue_attachments( int $post_id ): void {
		if ( ! Settings::index_media() || $post_id <= 0 || 'attachment' === get_post_type( $post_id ) ) {
			return;
		}

		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_parent'    => $post_id,
				'post_status'    => array( 'inherit', 'private' ),
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);

		foreach ( $ids as $id ) {
			$this->queue( (int) $id );
		}
	}

	/**
	 * Adds a post to this request's pending list.
	 *
	 * @param int $post_id Post ID.
	 */
	private function queue( int $post_id ): void {
		if ( $post_id <= 0 || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		// Deleted posts no longer have a type; they are queued so index_posts can remove them.
		$type = get_post_type( $post_id );
		if ( in_array( $type, array( 'product_variation', 'tm_product_cp', 'question_answer' ), true ) ) {
			$this->queue_product( wp_get_post_parent_id( $post_id ) );
		} elseif ( in_array( $type, array( 'tm_global_cp', 'tm_template_cp' ), true ) && function_exists( 'THEMECOMPLETE_EPO' ) ) {
			$this->refresh_forms = true;
		}
		if ( false !== $type && ! in_array( $type, Settings::post_types(), true ) ) {
			return;
		}

		$this->pending[ $post_id ] = $post_id;
	}

	/**
	 * Persists pending IDs and schedules the background job. Runs on shutdown.
	 */
	public function flush(): void {
		if ( $this->refresh_forms && in_array( 'product', Settings::post_types(), true ) ) {
			$this->refresh_forms = false;
			$ids = get_posts(
				array(
					'post_type'      => 'product',
					'post_status'    => Settings::admin_statuses(),
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			);
			foreach ( $ids as $id ) {
				$this->pending[ $id ] = $id;
			}
		}
		if ( ! $this->pending ) {
			return;
		}

		$this->enqueue( $this->pending );
		$this->pending = array();
	}

	/**
	 * Load the latest generation of each edit, including legacy lists of IDs.
	 */
	private static function entries(): array {
		wp_cache_delete( self::QUEUE_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$entries = array();
		foreach ( (array) get_option( self::QUEUE_OPTION, array() ) as $id => $entry ) {
			if ( is_array( $entry ) ) {
				$entries[ $id ] = $entry;
			} else {
				$entries[ (int) $entry ] = array( 'version' => '', 'attempt' => 0 );
			}
		}

		return $entries;
	}

	/**
	 * Never hold the queue lock while extracting or calling an embedding provider.
	 */
	public function enqueue( array $ids ): void {
		if ( ! Lock::acquire( 'queue', 5 ) ) {
			wp_schedule_single_event( time() + 30, self::RETRY_HOOK, array( array_values( $ids ) ) );
			return;
		}

		try {
			$entries = self::entries();
			$version = wp_generate_uuid4();
			foreach ( $ids as $id ) {
				$entries[ $id ] = array( 'version' => $version, 'attempt' => 0 );
			}

			if ( ! update_option( self::QUEUE_OPTION, $entries, false ) ) {
				wp_schedule_single_event( time() + 30, self::RETRY_HOOK, array( array_values( $ids ) ) );
			}
		} finally {
			Lock::release( 'queue' );
		}

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 15, self::CRON_HOOK );
		}
	}

	/**
	 * Leave work durable until acknowledged. A pending event also covers worker crashes.
	 */
	public function process_queue(): void {
		if ( get_option( IndexRun::INITIAL_OPTION ) || ! self::entries() ) {
			return;
		}

		wp_schedule_single_event( time() + 60, self::CRON_HOOK );
		if ( ! Lock::acquire( IndexRun::LOCK ) ) {
			return;
		}

		try {
			if ( in_array( IndexRun::state()['status'] ?? '', array( 'running', 'paused' ), true ) ) {
				return;
			}

			$batch = array_slice( self::entries(), 0, self::BATCH, true );
			if ( ! $batch ) {
				return;
			}

			try {
				$result = ( new Indexer() )->index_posts( array_keys( $batch ) );
				$errors = $result['errors'];
			} catch ( \Throwable $e ) {
				$errors = array( array( 'post_id' => 0, 'message' => $e->getMessage() ) );
			}

			$this->acknowledge( $batch, $errors );
		} finally {
			Lock::release( IndexRun::LOCK );
		}
	}

	/**
	 * Retry failures up to three attempts and preserve edits made during this batch.
	 */
	private function acknowledge( array $batch, array $errors ): void {
		if ( ! Lock::acquire( 'queue', 5 ) ) {
			return;
		}

		try {
			$entries = self::entries();
			$failed  = array_flip( array_column( $errors, 'post_id' ) );
			foreach ( $batch as $id => $entry ) {
				if ( ( $entries[ $id ] ?? null ) !== $entry ) {
					continue;
				}
				unset( $entries[ $id ] );
				if ( ( isset( $failed[0] ) || isset( $failed[ $id ] ) ) && ++$entry['attempt'] < 3 ) {
					$entries[ $id ] = $entry;
				}
			}

			update_option( self::QUEUE_OPTION, $entries, false );
			update_option(
				self::LAST_SYNC_OPTION,
				array(
					'time'   => time(),
					'count'  => count( $batch ),
					'errors' => array_slice( $errors, 0, 10 ),
				),
				false
			);
		} finally {
			Lock::release( 'queue' );
		}
	}
}
