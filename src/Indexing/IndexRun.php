<?php
/**
 * Full index run state machine.
 *
 * @package WPCortex
 */

namespace WPCortex\Indexing;

use WPCortex\Settings;
use WPCortex\Search\SearchIndex;
use WPCortex\Storage\Database;
use WPCortex\Storage\Lock;
use WPCortex\Storage\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Tracks a resumable, batch-based run over all eligible posts. State lives in an
 * option so the admin UI, WP-CLI and the background worker (IndexWorker) all see the
 * same progress.
 */
final class IndexRun {

	public const INITIAL_HOOK = 'wp_cortex_initial_index';
	public const INITIAL_OPTION = 'wp_cortex_initial_index';
	public const OPTION = 'wp_cortex_index_run';
	public const LOCK   = 'index';

	private const MAX_ERROR = 50;

	/**
	 * Current (or last) run state.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function state(): ?array {
		// Always read from the database: another request (e.g. a cancel) may have changed it.
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		$state = get_option( self::OPTION, null );

		return is_array( $state ) ? $state : null;
	}

	/**
	 * One local-only run on fresh installs. A storage recheck can retry a blocked start.
	 */
	public static function initial(): void {
		if ( ! get_option( self::INITIAL_OPTION ) ) {
			return;
		}

		if ( ! Lock::acquire( self::LOCK ) ) {
			if ( ! wp_next_scheduled( self::INITIAL_HOOK ) && ! wp_schedule_single_event( time() + 60, self::INITIAL_HOOK ) ) {
				update_option( self::INITIAL_OPTION, 'blocked', false );
			}
			return;
		}

		try {
			if ( self::state() ) {
				if ( 'blocked' !== get_option( self::INITIAL_OPTION ) ) {
					self::finish_setup();
				}
				return;
			}

			if ( ! Storage::ready_for_initial_index() ) {
				update_option( self::INITIAL_OPTION, 'blocked', false );
				return;
			}

			self::begin( 'initial' );
			self::finish_setup();
		} catch ( \Throwable $e ) {
			update_option( self::INITIAL_OPTION, 'blocked', false );
			return;
		} finally {
			Lock::release( self::LOCK );
		}

		IndexWorker::dispatch();
	}

	/**
	 * Wake edits whose cron event ran while setup was blocked.
	 */
	private static function finish_setup(): void {
		delete_option( self::INITIAL_OPTION );
		wp_clear_scheduled_hook( self::INITIAL_HOOK );
		if ( get_option( PostSync::QUEUE_OPTION ) && ! wp_next_scheduled( PostSync::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 15, PostSync::CRON_HOOK );
		}
	}

	/**
	 * Starts a new run.
	 *
	 * @param string $mode "sync" (update changed posts) or "rebuild" (start from empty databases).
	 * @return array<string, mixed> New state.
	 * @throws \InvalidArgumentException On unknown mode.
	 */
	public static function start( string $mode ): array {
		if ( ! in_array( $mode, array( 'sync', 'rebuild' ), true ) ) {
			throw new \InvalidArgumentException( "Unknown index run mode: $mode" );
		}

		if ( ! Lock::acquire( self::LOCK ) ) {
			throw new \RuntimeException( __( 'An indexing batch is in progress. Try again when it finishes.', 'wp-cortex' ) );
		}

		try {
			if ( in_array( self::state()['status'] ?? '', array( 'running', 'paused' ), true ) ) {
				throw new \RuntimeException( __( 'Resume or cancel the current index run first.', 'wp-cortex' ) );
			}

			$state = self::begin( $mode );
			self::finish_setup();
			return $state;
		} finally {
			Lock::release( self::LOCK );
		}
	}

	/**
	 * Initialize both indexes while holding the writer lock.
	 */
	private static function begin( string $mode ): array {
		if ( 'rebuild' === $mode ) {
			foreach ( Storage::SCOPES as $scope ) {
				Storage::delete_db( $scope );
			}
		}

		$state = array(
			'id'              => wp_generate_uuid4(),
			'mode'            => $mode,
			'status'          => 'running',
			'total'           => Indexer::count_eligible(),
			'processed'       => 0,
			'indexed'         => 0,
			'skipped'         => 0,
			'removed'         => 0,
			'failed'          => 0,
			'embedded_chunks' => 0,
			'tokens'          => 0,
			'cursor'          => 0,
			'errors'          => array(),
			'started_at'      => time(),
			'updated_at'      => time(),
			'paused_at'       => 0,
			'paused_seconds'  => 0,
			'finished_at'     => 0,
		);

		// Only a previously complete, policy-compatible index can survive an interrupted sync.
		if ( 'sync' === $mode ) {
			try {
				$state['search_ready'] = SearchIndex::ready();
			} catch ( \Throwable $error ) {
				$state['search_ready'] = false;
			}
		}
		if ( 'initial' === $mode ) {
			$state['storage'] = Storage::initial_location();
		}

		if ( ! update_option( self::OPTION, $state, false ) ) {
			throw new \RuntimeException( __( 'Could not save the index run.', 'wp-cortex' ) );
		}

		return $state;
	}

	/**
	 * Processes one batch of the running run.
	 *
	 * @return array<string, mixed>|null State; includes "locked" => true when another request holds the lock.
	 */
	public static function batch( ?string $run_id = null ): ?array {
		$state = self::state();

		if ( ! $state || 'running' !== $state['status'] ) {
			return $state;
		}

		if ( ! Lock::acquire( self::LOCK ) ) {
			$state['locked'] = true;
			return $state;
		}

		try {
			wp_raise_memory_limit( 'admin' );
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			$run_id ??= $state['id'];
			// Re-read under the lock: the run may have been cancelled or restarted meanwhile.
			$state = self::state();
			if ( ! $state || $state['id'] !== $run_id || 'running' !== $state['status'] ) {
				return $state;
			}

			try {
				if ( 'initial' === $state['mode'] && ( empty( $state['storage'] ) || $state['storage'] !== Storage::initial_location() ) ) {
					update_option( self::INITIAL_OPTION, 'blocked', false );
					throw new \RuntimeException( __( 'Storage changed after verification. Check the directory before starting a manual sync.', 'wp-cortex' ) );
				}

				$retry = ! empty( $state['retry_ids'] );
				$ids   = $retry ? $state['retry_ids'] : Indexer::next_ids( (int) $state['cursor'], max( 1, (int) Settings::get( 'batch_size' ) ) );

				if ( ! $ids && $state['failed'] ) {
					throw new \RuntimeException( __( 'Some posts failed. Stale cleanup was skipped. Fix the errors and run Sync again.', 'wp-cortex' ) );
				}

				if ( ! $ids ) {
					$current = self::state();
					if ( ! $current || $current['id'] !== $run_id || 'running' !== $current['status'] ) {
						return $current;
					}
					foreach ( Storage::SCOPES as $scope ) {
						if ( ! Lock::owns( self::LOCK ) ) {
							throw new \RuntimeException( __( 'Index lock lost. Cleanup stopped.', 'wp-cortex' ) );
						}
						$state['removed'] += Database::get( $scope )->delete_stale( $state['id'] );
					}
					$state['status']      = 'completed';
					$state['finished_at'] = time();
				} else {
					$result = ( new Indexer() )->index_posts( $ids, $state['id'], 'initial' === $state['mode'] );

					// Persist only the failed IDs of this batch for one extra attempt.
					if ( $retry ) {
						unset( $state['retry_ids'] );
					} else {
						$state['processed'] += count( $ids );
						$state['cursor']     = max( $ids );
						if ( $result['failed'] ) {
							$failed = array_values( array_unique( array_filter( array_column( $result['errors'], 'post_id' ) ) ) );
							if ( count( $failed ) === $result['failed'] ) {
								$state['retry_ids'] = $failed;
								$result['failed']   = 0;
								$result['errors']   = array_filter( $result['errors'], static fn( $error ) => ! $error['post_id'] );
							}
						}
					}

					foreach ( array( 'indexed', 'skipped', 'removed', 'failed', 'embedded_chunks', 'tokens' ) as $key ) {
						$state[ $key ] += $result[ $key ];
					}
					$state['errors'] = self::merge_errors( $state['errors'], $result['errors'] );
				}
			} catch ( \Throwable $e ) {
				$state['status']      = 'failed';
				$state['finished_at'] = time();
				$state['errors']      = array_slice(
					array_merge(
						$state['errors'],
						array(
							array(
								'post_id' => 0,
								'message' => $e->getMessage(),
							),
						)
					),
					-self::MAX_ERROR
				);
			}

			// The total can change while running (posts added or removed).
			$state['total']      = max( (int) $state['total'], (int) $state['processed'] );
			$state['updated_at'] = time();

			// Do not overwrite a cancel (or restart) issued while this batch was running.
			$current = self::state();
			if ( ! $current || $current['id'] !== $state['id'] || 'running' !== $current['status'] ) {
				return $current;
			}

			if ( ! Lock::owns( self::LOCK ) || ! update_option( self::OPTION, $state, false ) ) {
				throw new \RuntimeException( __( 'Could not persist index progress. Check the WordPress database.', 'wp-cortex' ) );
			}

			return $state;
		} finally {
			Lock::release( self::LOCK );
		}
	}

	/**
	 * Cancels the running or paused run, if any.
	 */
	public static function cancel(): void {
		$state = self::state();

		if ( ! $state || ! in_array( $state['status'], array( 'running', 'paused' ), true ) ) {
			return;
		}

		$state                = self::end_pause( $state );
		$state['status']      = 'cancelled';
		$state['finished_at'] = time();
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Pauses the running run. A batch in progress finishes, but its result is discarded
	 * and those posts are processed again on resume.
	 */
	public static function pause(): void {
		$state = self::state();

		if ( ! $state || 'running' !== $state['status'] ) {
			return;
		}

		$state['status']    = 'paused';
		$state['paused_at'] = time();
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Resumes the paused run.
	 *
	 * @return bool Whether a paused run was resumed.
	 */
	public static function resume(): bool {
		$state = self::state();

		if ( ! $state || 'paused' !== $state['status'] ) {
			return false;
		}

		$state               = self::end_pause( $state );
		$state['status']     = 'running';
		$state['updated_at'] = time();
		update_option( self::OPTION, $state, false );

		return true;
	}

	/**
	 * Adds the time spent paused to the total and clears the pause start.
	 *
	 * @param array $state Run state.
	 * @return array Updated state.
	 */
	private static function end_pause( array $state ): array {
		if ( ! empty( $state['paused_at'] ) ) {
			$state['paused_seconds'] = (int) ( $state['paused_seconds'] ?? 0 ) + max( 0, time() - (int) $state['paused_at'] );
			$state['paused_at']      = 0;
		}

		return $state;
	}

	/**
	 * Whether a run is in progress.
	 */
	public static function is_running(): bool {
		$state = self::state();

		return $state && 'running' === $state['status'];
	}

	/**
	 * Whether an index writer is active.
	 */
	public static function is_locked(): bool {
		return Lock::busy( self::LOCK );
	}

	/**
	 * Appends errors, dropping exact repeats (e.g. the same API error reported by every batch).
	 *
	 * @param array $errors Existing errors.
	 * @param array $new    New errors.
	 * @return array Most recent MAX_ERROR unique errors.
	 */
	private static function merge_errors( array $errors, array $new ): array {
		foreach ( $new as $error ) {
			if ( ! in_array( $error, $errors, true ) ) {
				$errors[] = $error;
			}
		}

		return array_slice( $errors, -self::MAX_ERROR );
	}
}
