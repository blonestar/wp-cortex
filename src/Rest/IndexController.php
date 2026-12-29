<?php
/**
 * REST API for driving and monitoring indexing runs.
 *
 * @package WPCortex
 */

namespace WPCortex\Rest;

use WPCortex\Indexing\IndexRun;
use WPCortex\Indexing\IndexWorker;
use WPCortex\Indexing\Indexer;
use WPCortex\Plugin;
use WPCortex\Storage\Database;
use WPCortex\Storage\Storage;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Endpoints under /wp-cortex/v1/index used by Settings > Indexing > Status & stats.
 */
final class IndexController {

	private const NAMESPACE = 'wp-cortex/v1';

	/**
	 * Hooks route registration.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$permission = array( $this, 'permission' );

		register_rest_route(
			self::NAMESPACE,
			'/index',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => $permission,
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/index/start',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'start' ),
				'permission_callback' => $permission,
				'args'                => array(
					'mode' => array(
						'type'    => 'string',
						'enum'    => array( 'sync', 'rebuild' ),
						'default' => 'sync',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/index/batch',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'batch' ),
				'permission_callback' => $permission,
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/index/storage-check',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'storage_check' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'storage_check' ),
					'permission_callback' => $permission,
				),
			)
		);

		foreach ( array( 'pause', 'resume' ) as $action ) {
			register_rest_route(
				self::NAMESPACE,
				'/index/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $action ),
					'permission_callback' => $permission,
				)
			);
		}

		register_rest_route(
			self::NAMESPACE,
			'/index/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel' ),
				'permission_callback' => $permission,
			)
		);
	}

	/**
	 * Only administrators may see or drive indexing.
	 */
	public function permission(): bool {
		return Plugin::can_manage();
	}

	/**
	 * GET /index. Also restarts a stalled background run (see IndexWorker::ensure()).
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function status( WP_REST_Request $request ) {
		try {
			IndexWorker::ensure( true );
			$run = $this->run_status();
			if ( 'progress' === $request->get_param( 'view' ) && 'running' === ( $run['status'] ?? '' ) ) {
				return rest_ensure_response( array( 'run' => $run ) );
			}

			return rest_ensure_response( $this->payload() );
		} catch ( \Throwable $e ) {
			return $this->error( $e );
		}
	}

	/**
	 * POST /index/start
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function start( WP_REST_Request $request ) {
		try {
			IndexRun::start( (string) $request->get_param( 'mode' ) );
			IndexWorker::dispatch();

			return rest_ensure_response( $this->payload() );
		} catch ( \Throwable $e ) {
			return $this->error( $e );
		}
	}

	/**
	 * POST /index/batch processes one batch in this request (the admin page relies on the
	 * background worker instead).
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function batch() {
		try {
			$result  = IndexRun::batch();
			$payload = $this->payload();

			if ( ! empty( $result['locked'] ) ) {
				$payload['locked'] = true;
			}

			return rest_ensure_response( $payload );
		} catch ( \Throwable $e ) {
			return $this->error( $e );
		}
	}

	/**
	 * POST /index/pause
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function pause() {
		try {
			IndexRun::pause();

			return rest_ensure_response( $this->payload() );
		} catch ( \Throwable $e ) {
			return $this->error( $e );
		}
	}

	/**
	 * POST /index/resume continues the paused run in the background.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function resume() {
		try {
			if ( IndexRun::resume() ) {
				IndexWorker::dispatch();
			}

			return rest_ensure_response( $this->payload() );
		} catch ( \Throwable $e ) {
			return $this->error( $e );
		}
	}

	/**
	 * POST /index/cancel
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel() {
		try {
			IndexRun::cancel();

			return rest_ensure_response( $this->payload() );
		} catch ( \Throwable $e ) {
			return $this->error( $e );
		}
	}

	/**
	 * GET /index/storage-check returns the cached public access check (running it when
	 * nothing is cached); POST /index/storage-check runs it again.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function storage_check( WP_REST_Request $request ) {
		try {
			$force = 'POST' === $request->get_method();
			if ( $force && get_option( IndexRun::INITIAL_OPTION ) ) {
				IndexRun::initial();
			}
			return rest_ensure_response( Storage::exposure_report( $force ) );
		} catch ( \Throwable $e ) {
			return $this->error( $e );
		}
	}

	/**
	 * Translate messages from background workers for the administrator reading them.
	 * Keep the stored run unchanged.
	 */
	private function run_status(): ?array {
		$run = IndexRun::state();
		foreach ( $run['errors'] ?? array() as $key => $error ) {
			$run['errors'][ $key ]['message'] = translate( $error['message'], 'wp-cortex' );
		}

		return $run;
	}

	/**
	 * Builds the status payload shared by all endpoints.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		$stats  = array();
		$errors = array();

		foreach ( Storage::SCOPES as $scope ) {
			try {
				$stats[ $scope ] = Database::get( $scope )->stats();
			} catch ( \Throwable $e ) {
				$stats[ $scope ]  = null;
				$errors[ $scope ] = $e->getMessage();
			}
		}

		$payload = array(
			'run'      => $this->run_status(),
			'stats'    => $stats,
			'eligible' => Indexer::count_eligible(),
		);

		if ( $errors ) {
			$payload['stats_errors'] = $errors;
		}

		return $payload;
	}

	/**
	 * Converts a throwable into a REST error.
	 *
	 * @param \Throwable $e Exception.
	 */
	private function error( \Throwable $e ): WP_Error {
		return new WP_Error( 'wp_cortex_error', $e->getMessage(), array( 'status' => 500 ) );
	}
}
