<?php
/**
 * Private REST endpoints for Cortex Knowledge.
 *
 * @package WPCortex
 */

namespace WPCortex\Rest;

use WPCortex\Chat\ChatAgent;
use WPCortex\Chat\PublicChatAgent;
use WPCortex\Chat\Reasoning;
use WPCortex\Chat\Tools\Public\PublicContext;
use WPCortex\Knowledge\Analyzer;
use WPCortex\Knowledge\Behavior;
use WPCortex\Knowledge\Library;
use WPCortex\Plugin;
use WPCortex\Settings;
use WPCortex\Storage\Lock;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Only site administrators can read entries, preview drafts, or spend analysis calls.
 */
final class KnowledgeController {

	/**
	 * Register only private routes, independent of the live widget setting.
	 */
	public function register_routes(): void {
		foreach ( array( '' => 'state', '/behavior' => 'behavior', '/entries' => 'entries', '/tests' => 'tests', '/search' => 'search', '/chat' => 'chat', '/analyze' => 'analyze', '/settings' => 'settings' ) as $path => $method ) {
			register_rest_route(
				'wp-cortex/v1',
				'/knowledge' . $path,
				array(
					'methods'             => $path ? 'POST' : 'GET',
					'callback'            => array( $this, $method ),
					'permission_callback' => array( Plugin::class, 'can_manage' ),
				)
			);
		}
	}

	/**
	 * Initial admin-only view. No credential values or automatic provider calls.
	 */
	public function state(): array {
		$providers = array_filter( ChatAgent::providers(), static fn( $p ) => $p['configured'] );
		foreach ( array_keys( $providers ) as $id ) {
			$providers[ $id ]['levels'] = Reasoning::levels( $id );
		}
		return array(
			'entries'    => array_reverse( array_values( Library::rows() ) ),
			'tests'      => array_reverse( array_values( Library::rows( Library::TESTS ) ) ),
			'settings'   => Analyzer::settings(),
			'behavior'   => Behavior::settings(),
			'providers'  => $providers,
			'reasoning'  => Reasoning::labels(),
			'logging'    => (bool) Settings::get( 'public_chat_log' ),
			'embeddings' => (bool) Settings::get( 'embeddings_enabled' ),
			'visitor'    => Settings::chat_model_config( 'public' ),
			'next'       => wp_next_scheduled( Analyzer::HOOK ) ? wp_date( 'Y-m-d H:i', wp_next_scheduled( Analyzer::HOOK ) ) : '',
		);
	}

	/**
	 * Apply behavior only after an explicit save, with optimistic edit protection.
	 */
	public function behavior( WP_REST_Request $request ) {
		$config = Behavior::validate( $request->get_params() );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		if ( ! Lock::acquire( Behavior::OPTION, 2 ) ) {
			return new WP_Error( 'busy', __( 'Another save is in progress. Please retry.', 'wp-cortex' ), array( 'status' => 409 ) );
		}
		try {
			wp_cache_delete( Behavior::OPTION, 'options' );
			if ( ( $request['revision'] ?? '' ) !== Behavior::settings()['revision'] ) {
				return new WP_Error( 'stale', __( 'Behavior changed. Reload before saving.', 'wp-cortex' ), array( 'status' => 409 ) );
			}
			$config['revision'] = wp_generate_uuid4();
			if ( ! update_option( Behavior::OPTION, $config, false ) ) {
				return new WP_Error( 'write', __( 'Could not save behavior.', 'wp-cortex' ), array( 'status' => 503 ) );
			}
			return $config;
		} finally {
			Lock::release( Behavior::OPTION );
		}
	}

	/**
	 * Serialize short collection writes. Do not hold a write lock during model calls.
	 */
	private function write( string $option, array $data, ?array $result = null ) {
		if ( ! Lock::acquire( $option, 2 ) ) {
			return new WP_Error( 'busy', __( 'Another save is in progress. Please retry.', 'wp-cortex' ), array( 'status' => 409 ) );
		}
		try {
			wp_cache_delete( $option, 'options' );
			return Library::save( $option, $data, 'delete' === ( $data['action'] ?? '' ), $result );
		} finally {
			Lock::release( $option );
		}
	}

	/**
	 * Edit or delete one entry, with draft as the default.
	 */
	public function entries( WP_REST_Request $request ) {
		return $this->write( Library::ENTRIES, $request->get_params() );
	}

	/**
	 * Save a case, remove it, or run it against the current live configuration.
	 */
	public function tests( WP_REST_Request $request ) {
		if ( 'run' !== $request['action'] ) {
			return $this->write( Library::TESTS, $request->get_params() );
		}
		$case = Library::rows( Library::TESTS )[ Library::text( $request->get_params(), 'id' ) ] ?? null;
		if ( ! $case || $case['revision'] !== $request['revision'] ) {
			return new WP_Error( 'test', __( 'Reload the test before running it.', 'wp-cortex' ), array( 'status' => 409 ) );
		}
		$reply = ( new PublicChatAgent() )->preview( $case['question'], array() );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}

		$sources = array_merge( array_column( $reply['pages'], 'title' ), array_column( $reply['entries'], 'title' ) );
		$answer  = mb_strtolower( $reply['answer'] );
		$result  = array(
			'at'      => current_time( 'mysql' ),
			'answer'  => mb_substr( $reply['answer'], 0, 4000 ),
			'sources' => $sources,
			'passed'  => str_contains( $answer, mb_strtolower( $case['expected'] ) )
				&& ( '' === $case['forbidden'] || ! str_contains( $answer, mb_strtolower( $case['forbidden'] ) ) )
				&& ( '' === $case['source'] || in_array( $case['source'], $sources, true ) ),
		);
		return $this->write( Library::TESTS, $case, $result );
	}

	/**
	 * Probe the same scopes the visitor can read, without asking for a generated reply.
	 */
	public function search( WP_REST_Request $request ) {
		$query = Library::text( $request->get_params(), 'query' );
		$mode  = $request['mode'];
		if ( '' === $query || mb_strlen( $query ) > 500 || ! in_array( $mode, array( 'keyword', 'semantic', 'hybrid' ), true ) ) {
			return new WP_Error( 'query', __( 'Choose a search mode and enter up to 500 characters.', 'wp-cortex' ), array( 'status' => 400 ) );
		}
		$turn = new PublicContext( 0, 0, '', '' );
		try {
			$search = $turn->search();
			$types  = $turn->post_types();
			$args   = array(
				'post_types' => $types,
				'mode'       => $mode,
				'limit'      => 5,
			);
			return array(
				'pages'   => $types ? $search->search( $query, $args ) : array(),
				'entries' => array_values( Library::match( $query, $search, $mode ) ),
			);
		} catch ( \Throwable $e ) {
			return new WP_Error( 'index', __( 'The public index is unavailable.', 'wp-cortex' ), array( 'status' => 503 ) );
		}
	}

	/**
	 * The draft comes from the library, never from a public request or tool argument.
	 */
	public function chat( WP_REST_Request $request ) {
		$data     = $request->get_params();
		$question = Library::text( $data, 'question' );
		$id       = Library::text( $data, 'draft' );
		$draft    = $id ? ( Library::rows()[ $id ] ?? null ) : null;
		if ( $id && ( ! $draft || $draft['active'] ) ) {
			return new WP_Error( 'draft', __( 'This draft is no longer available. Reload the list.', 'wp-cortex' ), array( 'status' => 409 ) );
		}
		if ( '' === $question || mb_strlen( $question ) > PublicChatAgent::MAX_MESSAGE_LENGTH ) {
			return new WP_Error( 'message', __( 'Enter a question of up to 2,000 characters.', 'wp-cortex' ), array( 'status' => 400 ) );
		}
		$behavior = isset( $data['behavior'] ) ? Behavior::validate( (array) $data['behavior'] ) : null;
		if ( is_wp_error( $behavior ) ) {
			return $behavior;
		}
		return ( new PublicChatAgent() )->preview( $question, (array) ( $data['history'] ?? array() ), $draft, $behavior );
	}

	/**
	 * Each explicit AI request advances at most one batch.
	 */
	public function analyze( WP_REST_Request $request ) {
		$data = $request->get_params();
		$action = Library::text( $data, 'action' ) ?: 'local';
		if ( ! in_array( $action, array( 'changed', 'local', 'detail', 'ai', 'dismiss', 'retry' ), true ) ) {
			return new WP_Error( 'action', __( 'Unknown analysis action.', 'wp-cortex' ), array( 'status' => 400 ) );
		}
		return Analyzer::scan( $action, (array) ( $data['ids'] ?? array() ) );
	}

	/**
	 * Configure automation separately from visitor chat delivery.
	 */
	public function settings( WP_REST_Request $request ) {
		return Analyzer::configure( $request->get_params() );
	}
}
