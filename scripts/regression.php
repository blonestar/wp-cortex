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
use WPCortex\Knowledge\Analyzer;
use WPCortex\Knowledge\Behavior;
use WPCortex\Knowledge\Evidence;
use WPCortex\Chat\PublicChatAgent;
use WPCortex\Chat\Tools\Public\SaveContactDetails;
use WPCortex\Knowledge\Library;
use WPCortex\Chat\Tools\Public\PublicContext;
use WPCortex\Chat\Tools\Public\SearchSite;
use WPCortex\Chat\Tools\ToolRegistry;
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
	foreach ( array( 'chat/conversations', 'visitor-chats', 'issue-reports', 'leads', 'index', 'knowledge' ) as $route ) {
		$response = rest_do_request( '/wp-cortex/v1/' . $route );
		$check( 403 === $response->get_status(), 'Deny delegated editor access to ' . $route );
	}

	foreach ( array( 'state', 'preview', 'evaluate', 'titles', 'draft', 'publish', 'analyze', 'dismiss' ) as $route ) {
		$request = new WP_REST_Request( 'POST', '/wp-cortex/v1/search-relevance/' . $route );
		$check( 403 === rest_do_request( $request )->get_status(), 'Protect search-relevance/' . $route );
	}

	$knowledge = static function ( string $route, array $data = array() ) {
		$request = new WP_REST_Request( 'POST', '/wp-cortex/v1/knowledge/' . $route );
		$request->set_body_params( $data );
		return rest_do_request( $request );
	};
	foreach ( array( 'entries', 'behavior', 'search', 'chat', 'tests', 'analyze', 'settings' ) as $route ) {
		$check( 403 === $knowledge( $route )->get_status(), 'Protect knowledge/' . $route );
	}

	$user->set_role( 'administrator' );
	$check( 200 === rest_do_request( '/wp-cortex/v1/visitor-chats' )->get_status(), 'Allow site administrators to read visitor chats' );
	$inherited = $knowledge( 'settings', array( 'schedule' => 'off', 'model' => 'unused', 'reasoning' => 'high' ) )->get_data();
	$check( '' === $inherited['model'] && '' === $inherited['reasoning'], 'Using the visitor model clears review-only overrides' );
	$entry = array(
		'title' => 'Parcel times',
		'type'  => 'information',
		'text'  => 'Parcel delivery takes 3 days.',
	);
	$draft = $knowledge( 'entries', $entry )->get_data();
	$check( ! $draft['active'] && ! Library::match( 'parcel' ), 'Draft information is excluded by default' );
	$draft['active'] = true;
	$fact = $knowledge( 'entries', $draft )->get_data();
	$check( 409 === $knowledge( 'entries', $draft )->get_status(), 'Reject stale knowledge edit' );
	$rule = $knowledge(
		'entries',
		array(
			'type'   => 'instruction',
			'active' => true,
			'title'  => 'Visitor tone',
			'text'   => 'Use short sentences for parcel questions.',
		)
	)->get_data();
	$turn = new PublicContext( 0, 0, '', '' );
	$turn->prepare_knowledge( 'parcel' );
	$check( isset( $turn->knowledge()[ $rule['id'] ], $turn->knowledge()[ $fact['id'] ] ), 'Standing rules and matching facts reach the visitor turn' );
	$check( 1 === count( $knowledge( 'search', array( 'query' => 'parcel', 'mode' => 'keyword' ) )->get_data()['entries'] ), 'Search excludes instructions' );
	$check( ! isset( ( new SearchSite() )->execute( array( 'query' => 'parcel', 'author' => 'Ada' ), $turn )['information'] ), 'Author filters cannot return unrelated facts' );
	$tools = ToolRegistry::build( $turn, array(), true );
	$check( array( 'search_site', 'get_page' ) === array_keys( $tools->all() ), 'Preview allowlist excludes all write and navigation tools' );
	$profile = Behavior::settings();
	$profile['role'] = 'custom';
	$check( 400 === $knowledge( 'behavior', $profile )->get_status(), 'Reject empty custom role' );
	$profile['role'] = 'sales';
	$profile['stock'] = true;
	$saved = $knowledge( 'behavior', $profile )->get_data();
	$check( 'sales' === $saved['role'] && $saved['stock'] && ! empty( $saved['revision'] ), 'Save visitor behavior' );
	$check( 409 === $knowledge( 'behavior', $profile )->get_status(), 'Protect concurrent behavior edits' );
	$preview = Behavior::validate( array_merge( $saved, array( 'role' => 'technical' ) ) );
	$check( 'sales' === Behavior::settings()['role'] && str_contains( Behavior::instruction( $preview ), 'technical support' ), 'Private profile validation does not activate it' );
	$business = $knowledge( 'entries', array( 'type' => 'rule', 'title' => 'Pickup', 'text' => 'Verify parcel pickup before promising a date.', 'active' => true ) )->get_data();
	$turn = new PublicContext( 1, 0, '', '' );
	$turn->prepare_knowledge( 'parcel' );
	$check( isset( $turn->knowledge()[ $business['id'] ] ) && ! isset( Library::match( 'parcel' )[ $business['id'] ] ), 'Business rules stay out of visitor search' );
	$agent = new PublicChatAgent();
	$past = new ReflectionMethod( $agent, 'history_messages' );
	$past->invoke( $agent, array( array( 'role' => 'user', 'text' => 'Ne želim da me kontaktirate' ), array( 'role' => 'assistant', 'text' => 'OK' ) ), $turn, 'Tell me about WAU' );
	$check( $turn->contact_declined && ! ToolRegistry::build( $turn, array( new SaveContactDetails() ) )->has( 'save_contact_details' ), 'Withdraw the contact tool after a general refusal' );
	$check( Behavior::declined( false, 'No thanks', 'Please leave a phone number.' ) && ! Behavior::declined( false, 'No', 'Would you prefer red?' ), 'Interpret short refusals in context' );
	$check( ! Behavior::declined( true, 'Please contact me', '' ) && Behavior::declined( true, 'Do not contact me', '' ), 'Reopen contact only on explicit request' );
	$check( ! Behavior::offers_contact( 'We will not contact you.' ) && ! Behavior::declined( false, 'Ne vidim email adresu.', '' ), 'Do not mistake an acknowledgement or missing address for a new refusal' );
	$check( Behavior::challenged( 'Zašto mi daješ stolice koje nisu na stanju?' ) && Behavior::declined( false, 'Не желим да оставим телефон', '' ), 'Support corrections and refusals in Serbian' );
	foreach ( array( 'Molim vas da me ne zovete', 'Nema potrebe da me zovete', 'Молим вас да ме не зовете', 'Prestanite da me zovete', 'Престаните да ме зовете', "Please don't try to call me", "I don't want to be contacted", 'Nemojte me više zvati', 'Nemojte da me više zovete', 'Ne želim da me više kontaktirate', 'Ne bih da ostavljam broj telefona', 'Немојте ме више звати', 'Не бих да остављам број телефона', 'No need to call me', 'I asked you not to call me', 'Neću da dam broj telefona', 'Neću da vam dam broj telefona', 'Ne dam broj telefona', 'Ne želim više da me kontaktirate', 'Nemojte više da me zovete', 'Ne želim da ostavim svoje podatke', "I'd rather not share my number", 'Nemojte me zvati', 'Nemojte me kontaktirati', 'Nemojte da me zovete', 'Stop calling me', "I don't want you to call me", 'Please do not ever contact me', 'Ne treba mi kontakt', 'Ne želim da ostavim email', 'Не зовите ме', 'Call me. Actually, do not contact me.' ) as $refusal ) {
		$check( Behavior::declined( false, $refusal, '' ), 'Recognize refusal: ' . $refusal );
	}
	foreach ( array( 'Ok možete me zvati', 'Možete li ipak da me pozovete?', 'Da li možete da me pozovete?', 'Da li biste me pozvali?', 'Može li neko da me pozove?', 'Ipak me pozovite', 'Ипак ме позовите', 'Želeo bih da me pozovete', 'Volela bih da me pozovete', "I'd like you to call me", 'Možete li me pozvati?', 'Javite mi se na 061', 'Јавите ми се', 'Molim vas da me pozovete', 'Molim vas da mi se javite', 'Можете ли ме позвати?', 'Nemojte me zvati, pišite mi na mejl', 'I would like a callback', 'Give me a call', 'Can someone call me back?', 'Predomislio sam se, želim da me pozovete na 061', 'Možete li da me pozovete?', 'Hoću da me zovete', 'Желим да ме позовете', 'Можете ли да ме позовете?', 'Хоћу да ме зовете', 'No problem, please contact me at ana@example.org', "Why don't you call me tomorrow?", 'There is no phone number on the page. Please contact me.', 'Neću stići danas, pozovite me sutra na broj 061', 'Može, zovite me', 'Ne zovite me. Ipak, pozovite me sutra.' ) as $request ) {
		$check( 'requested' === Behavior::contact( 'declined', $request, '' ), 'Explicit request takes precedence: ' . $request );
	}
	foreach ( array( 'Why is there no contact?', 'Ne dajete broj telefona na sajtu, kako da vas kontaktiram?', 'There is no contact page, how do I reach you?', 'Ne treba telefon, treba mi fotelja', 'You said you can call me but never did', 'Pišite mi ovde u četu', 'Rekli ste da možete da me pozovete a niste', 'Рекли сте да можете да ме позовете а нисте', 'Zašto ne zovete pre isporuke?', 'Зашто не зовете пре испоруке?', 'Ne treba mi telefonski sto', 'Не треба ми телефонски сто', 'no contact delivery', 'Why did nobody contact me?', 'They did not call me.' ) as $question ) {
		$check( 'unknown' === Behavior::contact( 'unknown', $question, '' ) && Behavior::declined( true, $question, '' ), 'Preserve contact preference: ' . $question );
	}
	$offer = 'Možemo li da vas pozovemo?';
	foreach ( array( 'Ne sada', 'Ne želim', 'Ne treba mi, hvala', 'Not now', 'Nope', 'Neću', 'Hvala, ne treba', "No, I'm just browsing", 'Ne, samo gledam', 'Nema potrebe', 'Ne treba', 'Не, само гледам', 'Нема потребе', 'No, just browsing' ) as $short ) {
		$check( Behavior::declined( false, $short, $offer ) && ! Behavior::declined( false, $short, 'Which color?' ), 'Require a contact offer for a short refusal: ' . $short );
	}
	$check( Behavior::declined( false, 'Ne hvala, samo gledam', $offer ) && Behavior::declined( false, 'Не, хвала, само гледам', $offer ), 'Recognize a refusal with an explanation after a contact offer' );
	$check( 'requested' === Behavior::contact( 'declined', 'Ne hvala, ipak pozovite me', $offer ), 'Honor a later explicit request after declining an offer' );
	$check( ! Behavior::declined( false, 'I got no email after ordering', '' ) && ! Behavior::declined( false, 'Neću broj 42, treba mi 43', '' ) && ! Behavior::declined( false, 'Ne', 'Pošaljite mi broj modela.' ), 'Separate orders, sizes and model numbers from contact' );
	$check( 'unknown' === Behavior::contact( 'unknown', 'I do not know the model number', '' ) && ! Behavior::declined( false, 'No thanks', 'Can I give you more details about WAU?' ), 'Ignore product numbers and offers of product details' );
	$check( 'offered' === Behavior::contact( 'unknown', 'Which model?', 'May I contact you?' ) && Behavior::declined( true, '061 123 4567', '' ), 'A number alone cannot lift a refusal' );
	$context = new PublicContext( 0, 0, '', '' );
	$context->behavior = $preview + array( 'revision' => 'preview' );
	$context->reload();
	$check( 'preview' === $context->trace()['behavior'], 'Keep the original preview profile across navigation' );
	$past->invoke(
		$agent,
		array(
			array( 'role' => 'user', 'text' => 'Do not contact me. I want blue.' ),
			array( 'role' => 'assistant', 'text' => 'OK', 'labels' => array( 'preference', 'goal', 'open', 'requested', 'custom text' ) ),
		),
		$context,
		'123456'
	);
	$check( array( 'contact' => 'declined', 'goal' => 1, 'preference' => array( 1 ), 'open' => 1 ) === $context->state, 'Constrain conversation labels to message references and preserve refusal' );
	$check( 400 === $knowledge( 'search', array( 'mode' => 'bad' ) )->get_status() && 400 === $knowledge( 'entries', array( 'title' => '' ) )->get_status(), 'Report validation errors as HTTP 400' );
	$instruction = ( new ReflectionMethod( $agent, 'system_instruction' ) )->invoke( $agent, $turn, $tools );
	$check( str_contains( $instruction, $business['text'] ) && str_contains( $instruction, 'sales adviser' ) && str_contains( $instruction, 'visitor declined contact' ), 'Profile, conditions and refusal in the same prompt' );
	$contact_turn = new PublicContext( 1, 0, '', '' );
	$refused = array( array( 'role' => 'user', 'text' => 'Ne zovite me.' ), array( 'role' => 'assistant', 'text' => 'U redu.' ) );
	$past->invoke( $agent, $refused, $contact_turn, 'Why did nobody contact me?' );
	$check( ! $contact_turn->contact_declined && 'declined' === $contact_turn->state['channels']['phone'] && ToolRegistry::build( $contact_turn, array( new SaveContactDetails() ) )->has( 'save_contact_details' ), 'A missed call complaint leaves only phone contact blocked' );
	$past->invoke( $agent, $refused, $contact_turn, 'Rekli ste da možete da me pozovete a niste.' );
	$check( 'declined' === $contact_turn->state['channels']['phone'] && 'partial' === $contact_turn->state['contact'], 'A reported promise does not imply consent' );
	$past->invoke( $agent, $refused, $contact_turn, 'Možete li me pozvati?' );
	$check( ! $contact_turn->contact_declined && ToolRegistry::build( $contact_turn, array( new SaveContactDetails() ) )->has( 'save_contact_details' ), 'Reopen the contact tool on an explicit callback request' );
	$instruction = ( new ReflectionMethod( $agent, 'system_instruction' ) )->invoke( $agent, $contact_turn, $tools );
	$check( str_contains( $instruction, 'cannot forward that request from this chat' ), 'Distinguish unavailable chat tools from business policy' );
	$visitors = new VisitorChatStore();
	$conversation = $visitors->open( bin2hex( random_bytes( 16 ) ), 0 );
	$items = array();
	foreach ( array(
		array( 'Recommend a chair', 'There are no reviews.' ),
		array( 'How is that possible? You are wrong. customer@example.org', 'You are right.' ),
		array( 'Do not contact me', 'Please leave your phone number.' ),
		array( 'Which model fits?', 'Here are some options.' ),
		array( 'Which model fits?', 'Here are some options.' ),
		array( 'Color choices?', 'Green' ),
		array( 'Size choices?', 'Large' ),
		array( 'Delivery?', 'Tomorrow' ),
	) as $index => $pair ) {
		$items[] = array( 'role' => 'user', 'text' => $pair[0] );
		$items[] = array( 'role' => 'assistant', 'text' => $pair[1], 'knowledge_trace' => 2 === $index ? $turn->trace() : null );
	}
	$visitors->append( $conversation, $items );
	$check( ! ( new Evidence() )->chats, 'No conversation review without opt-in' );
	update_option( 'wp_cortex_knowledge_settings', array( 'chats' => true ), false );
	$evidence = new Evidence();
	$turns = array_column( array_filter( $evidence->cases, static fn( $case ) => 'turn' === $case['kind'] ), null, 'turn' );
	$check( 8 === $evidence->turns && in_array( 'challenged', $turns[1]['signals'], true ) && in_array( 'repeat', $turns[5]['signals'], true ), 'Review early corrections and repeated questions across a long chat' );
	$check( ! str_contains( wp_json_encode( $turns ), 'customer@example.org' ) && str_contains( $turns[1]['followup'], '[redacted]' ), 'Mask adjacent questions and replies' );
	$check( 'violation' === $turns[3]['local'] && $turns[3]['applied'] && ! $turns[1]['applied'], 'Require historical rule evidence and flag declined contact' );
	$list = $knowledge( 'analyze', array( 'action' => 'local' ) )->get_data()['findings'];
	$check( in_array( 'violation', array_column( $list, 'status' ), true ), 'Local behavior findings include rule violations' );
	$selected = $knowledge( 'analyze', array( 'action' => 'detail', 'ids' => array( $list[1]['id'] ) ) )->get_data()['finding'];
	$check( ! isset( $list[1]['answer'] ) && isset( $selected['answer'], $selected['sources'] ) && $list[1]['id'] === $selected['id'], 'Open a masked exchange through the private analysis route' );
	$check( 'violation' === reset( $evidence->cases )['local'] && ! isset( $turns[8] ), 'Prioritize a contact violation and omit routine chat in targeted mode' );
	$original = Library::rows();
	$many = $original;
	for ( $i = 0; $i < 41; ++$i ) {
		$many[ "rule$i" ] = array_merge( $business, array( 'id' => "rule$i", 'title' => "Topic$i", 'text' => "Subject$i object$i" ) );
	}
	update_option( Library::ENTRIES, $many, false );
	$large = new Evidence();
	$check( count( $large->cases ) < 40 && array_key_first( $large->cases ) === array_key_first( $evidence->cases ), 'Unrelated rules do not crowd out or invalidate flagged conversations' );
	update_option( Library::ENTRIES, $original, false );
	update_option( 'wp_cortex_knowledge_settings', array( 'chats' => true, 'depth' => 'deep' ), false );
	$check( 8 === count( array_filter( ( new Evidence() )->cases, static fn( $c ) => 'turn' === $c['kind'] ) ), 'Deep analysis includes routine turns' );
	$builder = new class() {
		public string $response = '';

		/** Return a synthetic batch from the in-memory model double. */
		public function generate_text_result(): self {
			return $this;
		}

		/** Wrap the batch in the same message type as the AI Client. */
		public function toMessage() {
			return new WordPress\AiClient\Messages\DTO\ModelMessage( array( new WordPress\AiClient\Messages\DTO\MessagePart( $this->response ) ) );
		}
	};
	$classify = new ReflectionMethod( Analyzer::class, 'classify' );
	$builder->response = '[{"index":0,"status":"violation","rule":0},{"index":1,"status":"violation","rule":0}]';
	$decisions = $classify->invoke( null, array( $turns[3], $turns[1] ), $builder );
	$check( array( 'violation', 'uncertain' ) === array_column( $decisions, 'status' ), 'Do not attribute a rule violation without the original rule revision' );
	$builder->response = '[{"index":0,"status":"bad"},{"index":1,"status":"ok"}]';
	$check( array( 1 ) === array_keys( $classify->invoke( null, array( $turns[1], $turns[3] ), $builder ) ), 'Preserve valid decisions in a mixed batch' );
	$builder->response = '{"items":[{"index":1,"status":"behavior"},{"index":0,"status":"ok"}]}';
	$decisions = $classify->invoke( null, array( $turns[1], $turns[3] ), $builder );
	$check( 'ok' === $decisions[0]['status'] && 'behavior' === $decisions[1]['status'], 'Map reordered decisions to the original exchanges' );
	$builder->response = '{"items":[{"index":1,"status":"behavior"}]}';
	$check( array( 1 ) === array_keys( $classify->invoke( null, array( $turns[1], $turns[3] ), $builder ) ), 'Retry only missing decisions in an indexed batch' );
	foreach ( array( '[{"index":0,"status":"ok"},{"index":0,"status":"ok"}]', '[{"index":2,"status":"ok"}]', '[{"status":"ok"}]' ) as $invalid ) {
		$builder->response = $invalid;
		$check( is_wp_error( $classify->invoke( null, array( $turns[1], $turns[3] ), $builder ) ), 'Reject ambiguous or unknown review indexes' );
	}
	$proof = $turns[3];
	$proof['trace']['tools'] = array( 'search_site' );
	$proof['sources'] = array( array( 'returned' => false ), array( 'returned' => true ) );
	$builder->response = '[{"index":0,"status":"retrieval","source":0},{"index":1,"status":"answer","source":1},{"index":2,"status":"answer","source":0},{"index":3,"status":"gap"}]';
	$decisions = $classify->invoke( null, array_fill( 0, 4, $proof ), $builder );
	$check( array( 'retrieval', 'answer', 'uncertain', 'gap' ) === array_column( $decisions, 'status' ), 'Distinguish search and reasoning by the specific cited source' );
	$visitors->delete( array( $conversation ) );
	$check( ! ( new Evidence() )->turns, 'Deleted chats leave no review text' );
	delete_option( 'wp_cortex_knowledge_settings' );
	// Exercise the existing public filter with a minimal stock field, without requiring WooCommerce.
	register_post_type( 'product', array( 'public' => true ) );
	$products = static fn( $settings ) => array_merge( $settings, array( 'public_post_types' => array( 'post', 'product' ) ) );
	$stock = static function ( $extractors ) {
		$extractors[] = new class() implements Extractor {
			public function is_available(): bool {
				return true;
			}

			/** The third product has no public stock field. */
			public function extract( WP_Post $post, Document $doc ): void {
				if ( 'product' === $post->post_type && 'Seat unknown' !== $post->post_title ) {
					$doc->add_field( 'woocommerce', 'stock_status', 'Seat available' === $post->post_title ? 'instock' : 'outofstock', true );
				}
			}
		};
		return $extractors;
	};
	add_filter( 'option_' . Settings::OPTION, $products );
	add_filter( 'wp_cortex_extractors', $stock );
	$seats = array();
	foreach ( array( 'available', 'unavailable', 'unknown' ) as $suffix ) {
		$seats[] = wp_insert_post( array( 'post_title' => 'Seat ' . $suffix, 'post_type' => 'product', 'post_status' => 'publish' ) );
	}
	( new Indexer() )->index_posts( $seats );
	$lookup = new SearchSite();
	$stock_turn = new PublicContext( 0, 0, '', '' );
	$results = $lookup->execute( array( 'query' => 'Seat', 'recommend' => true ), $stock_turn );
	$check( array( $seats[0] ) === array_column( $results['results'], 'id' ) && $stock_turn->trace()['queries'][0]['in_stock'], 'Recommendations require explicit public stock evidence' );
	$results = $lookup->execute( array( 'query' => 'Seat' ), $stock_turn );
	$check( 3 === count( $results['results'] ), 'Direct product lookups retain unavailable and unknown products' );
	$stock_turn->behavior['recommendations'] = 'off';
	$results = $lookup->execute( array( 'query' => 'Seat', 'recommend' => true ), $stock_turn );
	$check( 3 === count( $results['results'] ) && ! isset( $lookup->parameters( $stock_turn )['properties']['recommend'] ) && ! Behavior::validate( $stock_turn->behavior )['stock'], 'Disabled recommendations override a stale stock flag' );
	$conversation = $visitors->open( bin2hex( random_bytes( 16 ) ), 0 );
	$visitors->append(
		$conversation,
		array(
			array( 'role' => 'user', 'text' => 'Which seat should I buy?' ),
			array( 'role' => 'assistant', 'text' => 'Consider this seat.' ),
			array( 'role' => 'sources', 'sources' => array( array( 'id' => $seats[1] ) ) ),
		)
	);
	update_option( 'wp_cortex_knowledge_settings', array( 'chats' => true ), false );
	$review = Analyzer::scan();
	$check( in_array( 'stock', $review['findings'][0]['signals'], true ), 'Flag a currently unavailable cited product without inferring past stock' );
	$cache = get_option( 'wp_cortex_knowledge_review' );
	$original_cache = $cache;
	$key = $review['findings'][0]['id'];
	$cache['verdicts'][ $key ] = array( 'model' => $cache['model'], 'status' => 'ok' );
	update_option( 'wp_cortex_knowledge_review', $cache, false );
	$review = Analyzer::scan();
	$check( in_array( 'stock', $review['findings'][0]['signals'] ?? array(), true ) && ! $review['findings'][0]['ai'], 'A historical AI approval cannot hide a local stock reminder' );
	$check( ! in_array( $key, array_column( Analyzer::scan( 'dismiss', array( $key ) )['findings'], 'id' ), true ), 'Allow a human to dismiss a current stock reminder' );
	update_option( 'wp_cortex_knowledge_review', $original_cache, false );
	$visitors->delete( array( $conversation ) );
	delete_option( 'wp_cortex_knowledge_settings' );
	foreach ( $seats as $seat ) {
		wp_delete_post( $seat, true );
		Database::get( 'public' )->delete_document( 'post', $seat );
	}
	remove_filter( 'option_' . Settings::OPTION, $products );
	remove_filter( 'wp_cortex_extractors', $stock );
	unregister_post_type( 'product' );
	delete_option( Behavior::OPTION );
	$knowledge( 'entries', $business + array( 'action' => 'delete' ) );
	$copy = $knowledge( 'entries', $entry + array( 'active' => true ) )->get_data();
	$scan = Analyzer::scan();
	$duplicates = array_filter( $scan['findings'], static fn( $finding ) => 'duplicate' === $finding['status'] );
	$check( $duplicates && ! $scan['last'] && ! $scan['chats'], 'Local duplicates without AI calls or visitor log review' );
	$changed = Analyzer::scan( 'changed', array( $copy['id'] ) );
	$check( in_array( 'duplicate', array_column( $changed['findings'], 'local' ), true ) && ! Analyzer::scan( 'changed', array( 'missing' ) )['findings'], 'Limit the save check to the active entry being edited' );
	$dismiss = Analyzer::scan( 'dismiss', array( reset( $duplicates )['id'] ) );
	$check( count( $dismiss['findings'] ) < count( $scan['findings'] ), 'Dismiss an unchanged finding' );
	$copy['text'] = 'Parcel delivery takes 5 days.';
	$copy = $knowledge( 'entries', $copy )->get_data();
	$check( in_array( 'numbers', array_column( Analyzer::scan()['findings'], 'status' ), true ), 'Changed evidence reopens a local finding' );
	$check( '[redacted], rok je 3 dana. Strana je nova.' === Library::redact( 'Ana, rok je 3 dana. Strana je nova.', array( 'first_name' => 'Ana' ) ), 'Mask names only at word boundaries' );
	$check( '[redacted] и банана' === Library::redact( 'АНА и банана', array( 'first_name' => 'Ана' ) ), 'Recognize names in Cyrillic without masking word fragments' );
	$check( 'EUR 1.000 - 2.000' === Library::redact( 'EUR 1.000 - 2.000' ) && '[redacted] RSD' === Library::redact( '064 123 - 456 789 RSD' ), 'Distinguish price ranges from numbers with a phone prefix' );
	$prices = 'WAU.Koja je cena? 30.000-40.000 RSD, 30 000 – 40 000 dinara';
	$check( $prices === Library::redact( $prices ) && '30.000-40.000 RSD [redacted]' === Library::redact( '30.000-40.000 RSD 061 123 4567' ), 'Preserve prices and product names while masking a phone number' );
	$check( '[redacted] [redacted] [redacted] 39.888 RSD' === Library::redact( 'FIRMA.rs pod.firma.rs/test?q=1 пример.срб 39.888 RSD', array( 'website' => 'https://firma.rs' ) ), 'Mask bare domains and paths without removing prices' );
	$check( ! str_contains( Library::redact( 'Eva eva@example.org +381 61 1234567', array( 'first_name' => 'Eva' ) ), 'Eva' ) && '[redacted]' === Library::redact( '+381 61 1234567' ), 'Mask contact fields and phone numbers' );
	$case = $knowledge( 'tests', array( 'title' => 'Parcel', 'question' => 'When?', 'expected' => 'days' ) )->get_data();
	$check( ! empty( $case['revision'] ) && ! isset( $case['latest'] ), 'Saving a test does not call a model' );
	$knowledge( 'tests', $case + array( 'action' => 'delete' ) );
	foreach ( array( $rule, $fact, $copy ) as $row ) {
		$check( 200 === $knowledge( 'entries', $row + array( 'action' => 'delete' ) )->get_status(), 'Delete knowledge item' );
	}
	$check( ! Library::rows() && ! Library::rows( Library::TESTS ), 'No leftover entries or tests' );

	$locale = determine_locale();
	update_user_option( $test_user, 'wp_cortex_admin_language', 'sr_RS' );
	$response = rest_do_request( '/wp-cortex/v1/chat/conversations/99999999' );
	$check( 404 === $response->get_status() && 'Conversation not found.' !== $response->get_data()['message'], 'Translate private REST messages for the administrator' );
	$check( $locale === determine_locale(), 'Preserve the WordPress locale' );
	wp_register_script( 'wp-cortex-settings', WP_CORTEX_URL . 'assets/js/settings.js', array( 'wp-i18n' ), WP_CORTEX_VERSION, true );
	$catalog = json_decode( (string) load_script_textdomain( 'wp-cortex-settings', 'wp-cortex' ), true );
	$check( 'sr_RS' === ( $catalog['locale_data']['messages']['']['lang'] ?? '' ), 'Load the bundled settings script translations' );
	wp_deregister_script( 'wp-cortex-settings' );
	wp_register_script( 'wp-cortex-knowledge', WP_CORTEX_URL . 'assets/js/knowledge.js', array( 'wp-i18n' ), WP_CORTEX_VERSION, true );
	$catalog = json_decode( (string) load_script_textdomain( 'wp-cortex-knowledge', 'wp-cortex' ), true );
	$check( 'Znanje' === __( 'Knowledge', 'wp-cortex' ) && 'Ponašanje agenta' === $catalog['locale_data']['messages']['Agent behavior'][0], 'Load Serbian menu and Knowledge UI for this administrator' );
	$check( 'Rasuđivanje' === $catalog['locale_data']['messages']['Reasoning'][0] && 'Podrazumevano za model' === $catalog['locale_data']['messages']['Model default'][0], 'Translate the review reasoning selector' );
	wp_deregister_script( 'wp-cortex-knowledge' );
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
$check( ! WPCortex\Storage\Lock::owns( 'visitor-' . $id ), 'Release the conversation lock after appending a turn' );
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
