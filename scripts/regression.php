<?php
/**
 * Integration checks for a disposable WordPress site. Creates test posts and replaces index state.
 *
 * @package WPCortex
 */

use WPCortex\Abilities\Abilities;
use WPCortex\Admin\InterfaceLanguage;
use WPCortex\Admin\Menu;
use WPCortex\Admin\SettingsPage;
use WPCortex\Chat\ConversationStore;
use WPCortex\Chat\Tools\Admin\PublishPost;
use WPCortex\Chat\VisitorChatStore;
use WPCortex\Chat\VisitorImages;
use WPCortex\Embeddings\EmbeddingProvider;
use WPCortex\Frontend\ChatAppearance;
use WPCortex\Indexing\Chunker;
use WPCortex\Indexing\Document;
use WPCortex\Indexing\Extractors\Extractor;
use WPCortex\Indexing\Indexer;
use WPCortex\Indexing\IndexRun;
use WPCortex\Indexing\PostSync;
use WPCortex\Leads\Attribution;
use WPCortex\Leads\LeadPayload;
use WPCortex\Leads\LeadReport;
use WPCortex\Search\SearchService;
use WPCortex\Settings;
use WPCortex\Storage\Database;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'WP_CORTEX_DISPOSABLE' ) || 'http://cortex.invalid' !== home_url() ) {
	throw new RuntimeException( 'Use a disposable WP-CLI site at http://cortex.invalid.' );
}

global $wpdb;

$check = static function ( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	WP_CLI::log( 'PASS ' . $label );
};

add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline', 'Offline test' ) );
add_filter( 'option_' . Settings::OPTION, static fn( $settings ) => array_merge( $settings, array( 'embeddings_enabled' => false ) ) );

// A delegated WordPress capability must not grant access to private Cortex records.
require_once ABSPATH . 'wp-admin/includes/user.php';
$original_user = get_current_user_id();
$test_user     = wp_insert_user(
	array(
		'user_login' => 'cortex-access-' . wp_generate_uuid4(),
		'user_pass'  => wp_generate_password(),
		'role'       => 'editor',
	)
);
$check( ! is_wp_error( $test_user ), 'Create access test user' );
try {
	$user = wp_set_current_user( $test_user );
	$user->add_cap( 'manage_options' );
	$check( current_user_can( 'manage_options' ), 'Editor has delegated settings access' );
	$check( array() === ( new Menu() )->action_links( array() ), 'Hide the Cortex settings link from editors' );
	$check( ! ( new Abilities() )->permission(), 'Block private index abilities for editors' );
	foreach ( array( 'chat/conversations', 'visitor-chats', 'issue-reports', 'leads', 'index' ) as $route ) {
		$response = rest_do_request( '/wp-cortex/v1/' . $route );
		$check( 403 === $response->get_status(), 'Deny delegated editor access to ' . $route );
	}

	$user->set_role( 'administrator' );
	$check( 200 === rest_do_request( '/wp-cortex/v1/visitor-chats' )->get_status(), 'Allow site administrators to read visitor chats' );
	$locale = determine_locale();
	update_user_option( $test_user, 'wp_cortex_admin_language', 'sr_RS' );
	$response = rest_do_request( '/wp-cortex/v1/chat/conversations/99999999' );
	$check( 404 === $response->get_status() && 'Conversation not found.' !== $response->get_data()['message'], 'Translate private REST messages for the administrator' );
	$check( $locale === determine_locale(), 'Preserve the WordPress locale' );
	wp_register_script( 'wp-cortex-settings', WP_CORTEX_URL . 'assets/js/settings.js', array( 'wp-i18n' ), WP_CORTEX_VERSION, true );
	$catalog = json_decode( (string) load_script_textdomain( 'wp-cortex-settings', 'wp-cortex' ), true );
	$check( 'sr_RS' === ( $catalog['locale_data']['messages']['']['lang'] ?? '' ), 'Load the bundled settings script translations' );
	wp_deregister_script( 'wp-cortex-settings' );
	remove_filter( 'load_script_translation_file', array( InterfaceLanguage::class, 'script_file' ) );
	unload_textdomain( 'wp-cortex' );
	$user->add_cap( 'manage_options', false );
	$check( 403 === rest_do_request( '/wp-cortex/v1/visitor-chats' )->get_status(), 'Honor revoked settings access for administrators' );
} finally {
	wp_set_current_user( $original_user );
	wp_delete_user( $test_user );
}

$screens = array_column( ( new SettingsPage() )->chat_screens(), 'path' );
foreach ( array( 'chat&section=tools', 'chat&section=abilities', 'chat&section=skills', 'visitors&section=tools', 'visitors&section=appearance' ) as $route ) {
	$check( in_array( 'admin.php?page=wp-cortex&tab=' . $route, $screens, true ), 'Chat can open ' . $route );
}

$clean = Settings::sanitize( array( 'public_chat_send_label' => '  <b>Ask us</b>  ' ) );
$check( 'Ask us' === $clean['public_chat_send_label'], 'Send label is plain text' );
$clean = Settings::sanitize( array( 'public_chat_send_label' => str_repeat( 'É', 35 ) ) );
$check( str_repeat( 'É', Settings::PUBLIC_CHAT_LABEL_MAX ) === $clean['public_chat_send_label'], 'Send label respects character limit' );
$blank_label = static fn( $settings ) => array_merge( $settings, array( 'public_chat_send_label' => '' ) );
add_filter( 'option_' . Settings::OPTION, $blank_label );
$check( __( 'Send', 'wp-cortex' ) === ChatAppearance::text()['public_chat_send_label'], 'Empty send label uses the translated default' );
remove_filter( 'option_' . Settings::OPTION, $blank_label );

$document            = new Document();
$document->body_html = str_repeat( 'x', 2400 );
$chunks              = ( new Chunker( 1200, 150 ) )->chunk( $document );
$check( 2 === count( $chunks ) && 1200 === mb_strlen( $chunks[1]['content'] ), 'Overlap stays inside the chunk budget' );

$store    = new ConversationStore();
$chat_id  = $store->create( 1 );
$snapshot = $store->get( $chat_id, 1 )['snapshot'];
$stale    = $snapshot;
$check( $store->save( $chat_id, 1, 'Test', array(), array( array( 'status' => 'running' ) ), $snapshot ), 'First claim succeeds' );
$check( ! $store->save( $chat_id, 1, 'Test', array(), array( array( 'status' => 'pending' ) ), $stale ), 'Stale action write rejected' );
$check( $store->save( $chat_id, 1, 'Test', array(), array( array( 'status' => 'done' ) ), $snapshot ), 'Owner can finish' );

$parse = new ReflectionMethod( PublishPost::class, 'parse_date' );
$check( is_string( $parse->invoke( null, '2099-02-30 10:00' ) ), 'Invalid calendar date rejected' );
$check( is_string( $parse->invoke( null, wp_date( 'Y-m-d H:i:s', time() + 30 ) ) ), 'Immediate publication avoided' );
$check( $parse->invoke( null, wp_date( 'Y-m-d H:i:s', time() + 3600 ) ) instanceof DateTimeImmutable, 'Valid schedule accepted' );

$visitors = new VisitorChatStore();
$id       = $visitors->open( bin2hex( random_bytes( 16 ) ), 0 );
$visit    = static function ( string $campaign ) use ( $visitors, $id ): bool {
	$touch = array( 'at' => gmdate( 'c' ), 'params' => array( 'utm_campaign' => $campaign ) );
	return $visitors->append( $id, array( array( 'role' => 'user', 'text' => $campaign ) ), array(), Attribution::from_request( array( 'last' => $touch ) ) );
};
$check( $visit( 'A' ) && $visitors->save_contact( $id, array( 'request' => 'Quote' ) ) && ! $visitors->get( $id )['lead_at'], 'Request alone is not a lead' );
$visit( 'B' );
$visitors->save_contact( $id, array( 'email' => 'test@example.org' ) );
$visit( 'C' );
$visitors->save_contact( $id, array( 'company' => 'Example' ) );
$lead = $visitors->get( $id );
$check( 'A' === $lead['attribution']['first']['params']['utm_campaign'] && 'B' === $lead['campaign'] && 'Quote' === $lead['contact']['request'], 'Conversion touch and incremental contact preserved' );
$full = $visitors->query_leads( array( 'attribution' => true ) );
$fast = $visitors->query_leads( array( 'export' => true ) );
$check( array_map( array( LeadPayload::class, 'build' ), $full['leads'] ) === $fast['leads'], 'Export payload matches the list' );

$wpdb->update( VisitorChatStore::table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ), 'channel' => 'fixture' ), array( 'id' => $id ) );
$new = $visitors->open( bin2hex( random_bytes( 16 ) ), 0 );
$wpdb->update( VisitorChatStore::table(), array( 'channel' => 'fixture' ), array( 'id' => $new ) );
$report = ( new LeadReport() )->build( 1, 'fixture' );
$check( 1 === $report['kpis']['leads']['value'] && 0.0 === $report['kpis']['rate']['value'] && 0.0 === $report['channels'][0]['rate'], 'Older conversion excluded from the new cohort' );

$image = VisitorImages::store( $id, array( 'ext' => 'png', 'bytes' => 'test' ) );
$fail  = static fn( $sql ) => preg_match( '/^(UPDATE|DELETE FROM) .+wp_cortex_visitor_chats/i', $sql ) ? 'SELECT * FROM cortex_missing_fixture' : $sql;
$old   = $wpdb->suppress_errors();
add_filter( 'query', $fail );
$check( null === $visitors->save_contact( $id, array( 'company' => 'Other' ) ), 'Failed contact write rejected' );
$check( ! $visitors->save_qualification( $id, array( 'rating' => 'hot' ) ), 'Failed rating write rejected' );
$check( 0 === $visitors->delete( array( $id ) ) && '' !== VisitorImages::path( $id, $image ), 'Failed delete preserves image' );
remove_filter( 'query', $fail );
$wpdb->suppress_errors( $old );
$check( 0 === $visitors->delete( array( $id ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), 'Active conversation survives purge' );
$check( 2 === $visitors->delete( array( $id, $new ) ) && '' === VisitorImages::path( $id, $image ), 'Successful delete cleans images' );

$ids = array();
for ( $i = 0; $i < 6; ++$i ) {
	$ids[] = wp_insert_post(
		array(
			'post_title'   => 'Cortexfixture ' . $i,
			'post_status'  => 'publish',
			'post_content' => str_repeat( 'Cortexfixture local text. ', $i ? 2 : 4800 ),
		)
	);
}
$db = Database::get( 'public' );
( new Indexer() )->index_posts( $ids );
$before = $db->stats()['documents'];
$run    = IndexRun::start( 'sync' );
$fail   = static fn( $sql ) => str_contains( $sql, 'SELECT ID FROM ' . $wpdb->posts . ' WHERE' ) ? 'SELECT * FROM cortex_missing_fixture' : $sql;
$old    = $wpdb->suppress_errors();
add_filter( 'query', $fail );
$state = IndexRun::batch( $run['id'] );
remove_filter( 'query', $fail );
$wpdb->suppress_errors( $old );
$check( 'failed' === $state['status'] && $before === $db->stats()['documents'], 'Failed ID scan preserves both visited and unvisited rows' );

$broken = static function ( $extractors ) {
	$extractors[] = new class() implements Extractor {
		public function is_available(): bool {
			return true;
		}

		public function extract( WP_Post $post, Document $doc ): void {
			throw new RuntimeException( 'Extractor fixture' );
		}
	};
	return $extractors;
};
add_filter( 'wp_cortex_extractors', $broken );
$run   = IndexRun::start( 'sync' );
$state = IndexRun::batch( $run['id'] );
$check( ! empty( $state['retry_ids'] ), 'Failed posts scheduled for a bounded retry' );
do {
	$state = IndexRun::batch( $run['id'] );
} while ( 'running' === $state['status'] );
remove_filter( 'wp_cortex_extractors', $broken );
$check( 'failed' === $state['status'] && $state['failed'] && $before === $db->stats()['documents'], 'Extractor errors prevent stale cleanup' );

$pdo = $db->pdo();
$pdo->exec( "CREATE TEMP TRIGGER cortex_abort BEFORE DELETE ON documents BEGIN SELECT RAISE(ABORT, 'fixture'); END" );
try {
	$db->delete_document( 'post', $ids[0] );
	throw new RuntimeException( 'The test trigger did not abort deletion.' );
} catch ( PDOException $error ) {
	$check( ! $pdo->inTransaction() && $before === $db->stats()['documents'], 'SQLite rollback releases the transaction' );
}
$pdo->exec( 'DROP TRIGGER cortex_abort' );

$provider = new class() implements EmbeddingProvider {
	public int $calls = 0;
	public bool $offline = false;

	public function is_configured(): bool {
		return true;
	}

	public function embed( array $texts ): array {
		++$this->calls;
		if ( $this->offline ) {
			throw new RuntimeException( 'Offline provider' );
		}
		return array_fill( 0, count( $texts ), array( 1.0, 0.0 ) );
	}
};
add_filter( 'option_' . Settings::OPTION, static fn( $settings ) => array_merge( $settings, array( 'embeddings_enabled' => true, 'embedding_dimensions' => 2 ) ), 20 );
( new Indexer( $provider ) )->index_posts( $ids );
$search = new SearchService( $db, $provider );
$calls  = $provider->calls;
foreach ( array( 'keyword', 'semantic', 'hybrid' ) as $mode ) {
	$hits = $search->search( 'Cortexfixture', array( 'limit' => 5, 'mode' => $mode ) );
	$check( 5 === count( array_unique( array_column( $hits, 'id' ) ) ), 'Distinct documents in ' . $mode );
}
$check( $calls + 1 === $provider->calls, 'Shared query embedding' );
$provider->offline = true;
wp_update_post( array( 'ID' => $ids[0], 'post_content' => get_post_field( 'post_content', $ids[0] ) . ' Changed ending.' ) );
$result = ( new Indexer( $provider ) )->index_posts( array( $ids[0] ) );
$stats  = $db->stats();
$check( ! empty( $result['errors'] ) && $stats['embedded'] > 5 && $stats['embedded'] < $stats['chunks'], 'Timeout preserves cached vectors' );
$change = static fn( $settings ) => array_merge( $settings, array( 'embedding_dimensions' => 3 ) );
add_filter( 'option_' . Settings::OPTION, $change, 30 );
$check( 0 === $db->stats()['embedded'], 'Old signature excluded from coverage' );
remove_filter( 'option_' . Settings::OPTION, $change, 30 );
wp_update_post( array( 'ID' => $ids[0], 'post_password' => 'fixture' ) );
$check( ! $search->get_document( $ids[0] ) && $db->find_document( 'post', $ids[0] ), 'Protected post hidden while sync is pending' );

$hits = $search->search( 'Cortexfixture', array( 'limit' => 5, 'mode' => 'keyword' ) );
$check( 5 === count( $hits ) && ! in_array( $ids[0], array_column( $hits, 'id' ), true ), 'Hidden posts leave room for eligible matches' );

$queue = new PostSync();
$queue->enqueue( $ids );
$run = IndexRun::start( 'sync' );
IndexRun::pause();
$queue->process_queue();
$check( isset( get_option( PostSync::QUEUE_OPTION )[ $ids[0] ] ), 'Paused run defers queued edits' );
IndexRun::cancel();
$store->delete( $chat_id, 1 );
foreach ( $ids as $post_id ) {
	wp_delete_post( $post_id, true );
}
( new Indexer() )->index_posts( $ids );
