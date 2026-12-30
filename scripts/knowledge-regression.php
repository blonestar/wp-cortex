<?php
/**
 * Offline provider and queue checks for a disposable WordPress installation.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat;

use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use WPCortex\Knowledge\Analyzer;
use WPCortex\Knowledge\Behavior;
use WPCortex\Knowledge\Library;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'WP_CORTEX_DISPOSABLE' ) || 'http://cortex.invalid' !== home_url() ) {
	throw new \RuntimeException( 'Use a disposable WP-CLI site at http://cortex.invalid.' );
}

$check = static function ( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new \RuntimeException( $label );
	}
	\WP_CLI::log( 'PASS ' . $label );
};

add_filter( 'pre_http_request', static fn() => new \WP_Error( 'offline', 'Offline test' ) );
update_option( Settings::OPTION, array( 'public_chat_log' => true, 'embeddings_enabled' => false ) );
foreach ( array( 'wp_cortex_knowledge_review', 'wp_cortex_knowledge_usage', Library::ENTRIES ) as $option ) {
	delete_option( $option );
}

/**
 * Replace the prompt builder in this CLI process only, including actual visitor replies.
 */
function wp_ai_client_prompt( $history ) {
	return new class( $history ) {
		private string $text;

		/** Capture only synthetic prompts. */
		public function __construct( $history ) {
			$this->text = $history[0]->getParts()[0]->getText();
			$GLOBALS['cortex_latest'] = end( $history )->getParts()[0]->getText();
		}

		/** Capture the offered fields before the simulated model responds. */
		public function using_function_declarations( ...$functions ) {
			foreach ( $functions as $function ) {
				if ( 'save_contact_details' === $function->getName() ) {
					$GLOBALS['cortex_contact_fields'] = $function->getParameters()['properties'];
				}
			}
			return $this;
		}

		/** Accept the same chained configuration as the AI Client. */
		public function __call( $name, $args ) {
			return 'is_supported_for_text_generation' === $name ? true : $this;
		}

		/** Model an unavailable transport separately from invalid model output. */
		public function generate_text_result() {
			$input = json_decode( $this->text, true );
			if ( isset( $input['proposed'] ) ) {
				$GLOBALS['cortex_checks'][] = $input;
			}
			$reject = $GLOBALS['cortex_reject'] ?? false;
			if ( $reject && ( 'all' === $reject || array_intersect( is_array( $reject ) ? $reject : array( 'problematic input' ), array_column( $input['items'], 'question' ) ) ) ) {
				return new \WP_Error( 'prompt_client_error', 'Private error', array( 'status' => 400 ) );
			}
			if ( ! empty( $GLOBALS['cortex_unavailable'] ) ) {
				return new \WP_Error( 'http_request_failed', 'HTTP 503: private provider diagnostic' );
			}
			return $this;
		}

		/** Simulate a corrupt first batch and a second failure on its first item. */
		public function toMessage(): ModelMessage {
			$input = json_decode( $this->text, true );
			if ( isset( $input['proposed'] ) ) {
				$rows = array( 'timing' => array( 'action' => 'keep' ) );
				foreach ( $input['proposed'] as $channel => $value ) {
					$rows[ $channel ] = array( 'decision' => 'allow', 'owner' => 'visitor', 'quote' => $value );
				}
				foreach ( $input['numbers'] ?? array() as $item ) {
					$rows['numbers'][] = '0611234567' === preg_replace( '/\D/', '', $item['number'] ) ? 'private' : 'detail';
				}
				if ( isset( $GLOBALS['cortex_phone_intent'], $rows['phone'] ) ) {
					$rows['phone'] += $GLOBALS['cortex_phone_intent'];
				}
				return new ModelMessage( array( new MessagePart( $GLOBALS['cortex_consent_reply'] ?? wp_json_encode( $rows ) ) ) );
			}
			if ( ! empty( $GLOBALS['cortex_contact_call'] ) ) {
				$args = $GLOBALS['cortex_contact_call'];
				unset( $GLOBALS['cortex_contact_call'] );
				return new ModelMessage( array( new MessagePart( new FunctionCall( 'save', 'save_contact_details', $args ) ) ) );
			}
			$items = json_decode( $this->text, true )['items'] ?? array();
			$GLOBALS['cortex_test_calls'][] = $items;
			$text = "Understood. <!--cortex-state [\"goal\",\"preference\",\"requested\"]-->";
			if ( 'Check alternate marker.' === $this->text ) {
				$text = 'Understood. <!--cortex_state ["goal","requested"]-->';
			}
			if ( $items ) {
				$GLOBALS['cortex_attempts'][] = get_option( 'wp_cortex_knowledge_review' )['attempts'];
				$text = str_contains( $items[0]['question'] ?? '', 'first' ) ? 'invalid' : wp_json_encode( array( 'items' => array_map( static fn( $item ) => array( 'index' => $item['index'], 'status' => 'ok' ), $items ) ) );
			}
			return new ModelMessage( array( new MessagePart( $GLOBALS['cortex_test_reply'] ?? $text ) ) );
		}
	};
}

$config = array( 'chats' => true, 'provider' => 'fixture', 'limit' => 12 );
update_option( 'wp_cortex_knowledge_settings', $config, false );
$check( '' === Analyzer::settings()['reasoning'], 'Existing analysis settings retain the provider default' );
$agent = new PublicChatAgent();
$refusal = array( array( 'role' => 'user', 'text' => 'Ne zovite me.' ), array( 'role' => 'assistant', 'text' => 'Razumem.' ) );
$preview = $agent->preview( 'Da li biste me pozvali?', $refusal );
$check( 'requested' === $preview['trace']['state']['channels']['phone'] && str_contains( $GLOBALS['cortex_latest'], 'asking for a phone call' ), 'Distinguish a polite callback request from an earlier refusal' );
$preview = $agent->preview( 'Zašto me niste pozvali?', $refusal );
$check( ! $preview['trace']['declined'] && 'declined' === $preview['trace']['state']['channels']['phone'] && 'Zašto me niste pozvali?' === $GLOBALS['cortex_latest'], 'A complaint about a missed call does not reopen phone contact' );
$preview = $agent->preview( 'Email me instead.', $refusal );
$check( 'declined' === $preview['trace']['state']['channels']['phone'] && str_contains( $GLOBALS['cortex_latest'], 'asking for an email' ), 'An email request leaves the phone refusal in force' );
$preview = $agent->preview( 'Please contact me.', $refusal );
$check( 'requested' === $preview['trace']['state']['contact'] && 'declined' === $preview['trace']['state']['channels']['phone'] && str_contains( $GLOBALS['cortex_latest'], 'asking for contact again' ), 'An unspecified contact request does not reopen a declined channel' );
$offer = array( array( 'role' => 'user', 'text' => 'I need a chair.' ), array( 'role' => 'assistant', 'text' => 'Možemo li da vas pozovemo?' ) );
$preview = $agent->preview( 'Hvala, ne treba.', $offer );
$check( 'declined' === $preview['trace']['state']['channels']['phone'] && str_contains( $GLOBALS['cortex_latest'], 'acknowledge briefly' ), 'Keep a short refusal separate from a request for product advice' );
$GLOBALS['cortex_test_calls'] = array();
$reply = $agent->respond( 'I need blue.', array(), 0 );
$check( 'Understood.' === $reply['items'][0]['text'] && array( 'goal', 'preference' ) === $reply['items'][0]['labels'] && 1 === count( $GLOBALS['cortex_test_calls'] ), 'Structured conversation hints use one response and cannot grant consent' );
$reply = $agent->respond( 'Check alternate marker.', array(), 0 );
$check( 'Understood.' === $reply['items'][0]['text'] && array( 'goal' ) === $reply['items'][0]['labels'], 'Strip underscore markers and keep only trusted vocabulary' );
foreach ( array(
	"<!--cortex-state [\"goal\"]\nVisible." => 'Visible.',
	"First.<!--cortex_state [\"goal\"]\nSecond." => "First.\nSecond.",
	'First.<!--cortex-state ["goal"]-> Second.' => 'First. Second.',
	'<!--cortex-state ["goal"]>Visible.' => 'Visible.',
	'<!--cortex-state ["goal"]-->Visible.' => 'Visible.',
	'First.<!--cortex_state ["goal"]--> Second.' => 'First. Second.',
	'First.<!--cortex-state broken--> Second.<!--cortex-state ["goal"]-->' => 'First. Second.',
	'Visible. <!--cortex-state ["goal"]' => 'Visible.',
) as $raw => $expected ) {
	$GLOBALS['cortex_test_reply'] = $raw;
	$reply = $agent->respond( 'Check marker placement.', array(), 0 );
	$check( $expected === $reply['items'][0]['text'] && array( 'goal' ) === $reply['items'][0]['labels'], 'Preserve visible text around state markers: ' . $raw );
}
$GLOBALS['cortex_test_reply'] = "<!--cortex-state [\"goal\"]\nIdite na Podešavanja --> Opšte.";
$reply = $agent->respond( 'Check arrow.', array(), 0 );
$check( 'Idite na Podešavanja --> Opšte.' === $reply['items'][0]['text'], 'Preserve an arrow in the answer after a missing terminator' );
$GLOBALS['cortex_test_reply'] = "<!--cortex-state [\"goal\",\n\"open\"]\nVisible.";
$reply = $agent->respond( 'Check split labels.', array(), 0 );
$check( 'Visible.' === $reply['items'][0]['text'] && array( 'goal', 'open' ) === $reply['items'][0]['labels'], 'Remove split state arrays without leaking labels' );
$long = str_repeat( 'text', 8000 );
$GLOBALS['cortex_test_reply'] = "<!--cortex-state [\"goal\"]\n" . $long;
$reply = $agent->respond( 'Check long reply.', array(), 0 );
$check( $long === $reply['items'][0]['text'], 'Preserve a long reply after an unfinished marker' );
unset( $GLOBALS['cortex_test_reply'] );
$three = "1. [A](#1)\n2. [B](#2)\nAlso consider [C](#3).";
$check( Behavior::extra_choices( 'Preporuči mi dve stolice.', $three ) && Behavior::extra_choices( 'Suggest two models.', $three ), 'Flag an extra link outside a numbered shortlist' );
$check( ! Behavior::extra_choices( 'Suggest two models.', str_replace( '#3', '#2', $three ) ) && ! Behavior::extra_choices( 'I work 2 days.', $three ), 'Ignore repeated links and unrelated quantities' );
$check( Behavior::extra_choices( 'Покажи ми једну опцију.', "**1. A**\n**2. B**" ), 'Flag excess numbered suggestions even without links' );
foreach ( array( 'Da li biste mi preporučili dve stolice?', 'Preporučite mi najviše dve stolice', 'Можете ли ми препоручити највише две столице?', 'Možete li mi preporučiti dve stolice?', 'Možete li da mi pokažete dva modela?', 'Preporučite mi molim vas dve stolice', 'Можете ли да ми покажете два модела?', 'Preporučite mi dve stolice', 'Dajte mi dva predloga', 'Pokažite mi dve opcije', 'Предложите ми два модела', 'Покажите ми две столице' ) as $question ) {
	$check( Behavior::extra_choices( $question, $three ), 'Recognize polite requests: ' . $question );
}
$check( ! Behavior::extra_choices( 'Show me 2-seater sofas', $three ) && ! Behavior::extra_choices( 'Show me 2 seater sofas', $three ), 'Separate seating capacity from a requested count' );
foreach ( array( 'Give me two minutes', 'Show me 2 meter desks', 'Daj mi dve stolice i sto', 'Recommend 2-3 chairs', 'Daj mi dve stolice i jedan sto', 'Give me one reason why this is better' ) as $question ) {
	$check( ! Behavior::extra_choices( $question, $three ), 'Ignore ambiguous counts: ' . $question );
}
$check( ! Behavior::extra_choices( 'Suggest one chair', "[A](#1)\n1. Mesh\n2. Adjustable" ), 'Ignore feature lists below a single suggested product' );
$links = new \ReflectionMethod( PublicChatAgent::class, 'link_citations' );
$cited = array();
$seen  = array( 42 => array( 'title' => 'Example', 'url' => 'https://cortex.invalid/test/' ) );
$text  = $links->invokeArgs( $agent, array( '[Wrong](#42?)', $seen, &$cited ) );
$check( 'Wrong' === $text && ! $cited, 'Discard malformed link targets without citing an unrelated page' );
$text = $links->invokeArgs( $agent, array( '[Office desk](), [Chair]( )', $seen, &$cited ) );
$check( 'Office desk, Chair' === $text && ! $cited, 'Show labels as plain text when the model supplies empty link targets' );
$text = $links->invokeArgs( $agent, array( '[Right](#42)', $seen, &$cited ) );
$check( '[Right](https://cortex.invalid/test/)' === $text && $cited === $seen, 'Keep valid public citations' );
$GLOBALS['cortex_test_calls'] = array();
$store = new VisitorChatStore();
$ask_email = array( array( 'role' => 'user', 'text' => 'Treba mi ponuda, ne zovite me.' ), array( 'role' => 'assistant', 'text' => 'Na koji mejl?' ) );
foreach ( array(
	'Ne kontaktirajte me preko telefona, mejl je ana@example.com',
	'Не контактирајте ме преко телефона, мејл је ana@example.com',
	'Ne kontaktirajte me pozivom, mejl je ana@example.com',
	"Please don't contact me by telephone, use ana@example.com",
	"Don't contact me on my phone, use ana@example.com",
	'No phone calls please, email me at ana@example.com',
	'Nemojte me zvati. Pošaljite ponudu na ana@example.com',
	'Ne zovite me nego mi pišite na ana@example.com',
	'Kontaktirajte me mejlom na ana@example.com, nemojte me zvati',
	'Ne kontaktirajte me telefonom, ana@example.com',
	'Немојте ме звати, пошаљите понуду на ana@example.com',
	"Don't call me, just email me at ana@example.com",
	'Please send the quote to ana@example.com, do not call me',
	'Do not contact me by phone, my email is fine: ana@example.com',
	'ana@example.com, nemojte me zvati',
	'ana@example.com',
	'Pošaljite mi ponudu na ana@example.com, nemojte me zvati',
	'Nemojte me zvati, pošaljite mi ponudu na ana@example.com',
	'Пошаљите ми понуду на ana@example.com, немојте ме звати',
	'Немојте ме звати, пишите ми на мејл ana@example.com',
	"Email me at ana@example.com, don't call me",
	"Don't call me, email me at ana@example.com",
	"My email is ana@example.com, please don't call me",
) as $question ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$GLOBALS['cortex_contact_fields'] = array();
	$GLOBALS['cortex_contact_call'] = array( 'email' => 'ana@example.com', 'phone' => '0611234567', 'request' => 'Quotation' );
	$history = 'ana@example.com' === $question ? $ask_email : ( str_starts_with( $question, 'ana@' ) ? $offer : array() );
	$reply = $agent->respond( $question, $history, 0, $id );
	$fields = $GLOBALS['cortex_contact_fields'];
	$saved = (array) $store->get( $id )['contact'];
	$check( isset( $fields['email'] ) && ! isset( $fields['phone'] ) && 'ana@example.com' === ( $saved['email'] ?? '' ) && 'Quotation' === ( $saved['request'] ?? '' ) && empty( $saved['phone'] ), 'Save only permitted contact fields through the tool loop: ' . $question );
	$store->delete( array( $id ) );
}
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$history = array( array( 'role' => 'user', 'text' => 'Ne kontaktirajte me mejlom.' ), array( 'role' => 'assistant', 'text' => 'OK.' ) );
$GLOBALS['cortex_contact_fields'] = array();
$GLOBALS['cortex_contact_call'] = array( 'phone' => '0611234567', 'email' => 'ana@example.com' );
$reply = $agent->respond( 'Call me on 0611234567.', $history, 0, $id );
$saved = (array) $store->get( $id )['contact'];
$check( ! isset( $GLOBALS['cortex_contact_fields']['email'] ) && '0611234567' === $saved['phone'] && empty( $saved['email'] ), 'Keep an earlier email refusal in force during a callback request' );
$store->delete( array( $id ) );
$both = array( array( 'role' => 'user', 'text' => 'Do not email me. Do not call me.' ), array( 'role' => 'assistant', 'text' => 'OK.' ) );
foreach ( array( "Don't call or email me", 'Nemojte me ni zvati ni pisati mi', 'Nemojte me zvati ni pisati mi', 'Nemojte mi pisati niti me zvati', 'Nemojte ni da me zovete ni da mi pišete', 'Ne kontaktirajte me. ana@example.com', 'Do not contact me.', 'Nemojte me zvati, ne pišite mi.', 'Ne zovite me, nemojte mi ni pisati.', 'Kontaktirajte me' ) as $question ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$GLOBALS['cortex_contact_fields'] = array();
	$GLOBALS['cortex_contact_call'] = array( 'email' => 'ana@example.com', 'phone' => '0611234567' );
	$reply = $agent->respond( $question, 'Kontaktirajte me' === $question ? $both : array(), 0, $id );
	$check( ! $GLOBALS['cortex_contact_fields'] && ! (array) $store->get( $id )['contact'], 'Do not save details while both channels are refused: ' . $question );
	$store->delete( array( $id ) );
}
$preview = $agent->preview( 'Kontaktirajte me', $both );
$check( 'requested' === $preview['trace']['state']['contact'] && str_contains( $GLOBALS['cortex_latest'], 'which channel' ), 'Ask for clarification before reopening either explicitly declined channel' );
$preview = $agent->preview( 'Kontaktirajte me mejlom.', $both );
$check( ! $preview['trace']['declined'] && 'requested' === $preview['trace']['state']['channels']['email'] && 'declined' === $preview['trace']['state']['channels']['phone'], 'Reopen only the channel explicitly requested after two refusals' );
$preview = $agent->preview( 'Ne zelim da ostavi e mail', array() );
$check( 'partial' === $preview['trace']['state']['contact'] && 'declined' === $preview['trace']['state']['channels']['email'], 'Treat a refusal to share email as a channel preference' );
// The verifier is independent of the agent. Even a confident tool call cannot supply its own evidence.
$choose = array_merge( $both, array( array( 'role' => 'user', 'text' => 'Kontaktirajte me' ), array( 'role' => 'assistant', 'text' => 'Kojim kanalom?' ) ) );
$phone_offer = array( array( 'role' => 'user', 'text' => 'Treba mi ponuda.' ), array( 'role' => 'assistant', 'text' => 'Možete li ostaviti broj telefona?' ) );
$english_offer = array( array( 'role' => 'user', 'text' => 'A quote please.' ), array( 'role' => 'assistant', 'text' => 'May I call you?' ) );
$never = array( array( 'role' => 'user', 'text' => 'Ne kontaktirajte me.' ), array( 'role' => 'assistant', 'text' => 'U redu.' ) );
foreach ( array(
	array( $phone_offer, 'Ne, hvala. Mejl je ana@example.com' ),
	array( array_merge( $phone_offer, array( array( 'role' => 'user', 'text' => 'Ne, hvala.' ), array( 'role' => 'assistant', 'text' => 'U redu. Može mejl?' ) ) ), 'ana@example.com' ),
	array( array_merge( $english_offer, array( array( 'role' => 'user', 'text' => 'No thanks.' ), array( 'role' => 'assistant', 'text' => 'OK, email then?' ) ) ), 'ana@example.com' ),
	array( $choose, 'Mejlom, ana@example.com' ),
	array( $choose, 'Na mejl ana@example.com' ),
	array( $choose, 'Preko mejla, ana@example.com' ),
	array( $choose, 'Može mejlom ana@example.com' ),
	array( $choose, 'Pozivom na 0611234567' ),
	array( $never, 'Ipak može, ana@example.com' ),
	array( array_merge( $choose, array( array( 'role' => 'user', 'text' => 'Mejlom' ), array( 'role' => 'assistant', 'text' => 'Na koju adresu?' ) ) ), 'ana@example.com' ),
	array( $never, 'Predomislila sam se, pošaljite ponudu na ana@example.com' ),
	array( $choose, 'Telefonom, 0611234567' ),
	array( $refusal, 'Ipak možete da me zovete na 0611234567' ),
	array( array(), 'Call me on 0611234567, no emails please' ),
) as list( $history, $question ) ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$GLOBALS['cortex_checks'] = array();
	$GLOBALS['cortex_contact_call'] = array( 'email' => 'ana@example.com', 'phone' => '0611234567' );
	$channel = str_contains( $question, '@' ) ? 'email' : 'phone';
	$reply = $agent->respond( $question, $history, 0, $id );
	$saved = (array) $store->get( $id )['contact'];
	$check( array( $channel ) === array_keys( $saved ) && 1 === count( $GLOBALS['cortex_checks'] ) && $saved === $GLOBALS['cortex_checks'][0]['proposed'] && array( $channel => 'allow' ) === $reply['trace']['consent'], 'Verify only the selected channel on a change of mind: ' . $question );
	$store->delete( array( $id ) );
}
foreach ( array(
	'Nemojte me kontaktirati pre 17h, broj je 0611234567' => 'Nemojte me kontaktirati pre 17h',
	'Ne kontaktirajte me vikendom, broj je 0611234567' => 'Ne kontaktirajte me vikendom',
	"Please don't contact me before 5pm, my number is 0611234567" => "don't contact me before 5pm",
	'Nemojte me zvati ujutru, zovite me popodne na 0611234567' => 'nemojte me zvati ujutru',
	'Nemojte me zvati pre 17h, broj je 0611234567' => 'Nemojte me zvati pre 17h',
	"Don't call me before 5pm, my number is 0611234567" => "Don't call me before 5pm",
	'Zovite me na 0611234567, ali nemojte me zvati pre 17h' => 'nemojte me zvati pre 17h',
	'Moj broj je 0611234567. Ne zovite me vikendom.' => 'Ne zovite me vikendom',
	'Može 0611234567, nemojte me zvati pre 17h' => 'nemojte me zvati pre 17h',
	'Do not call me after 17:30. My number is 0611234567.' => 'Do not call me after 17:30',
	'Немојте ме звати пре 17, број је 0611234567.' => 'Немојте ме звати пре 17',
	'Nemojte me zvati između 9 i 17h, broj je 0611234567' => 'Nemojte me zvati između 9 i 17h',
	'Ne zovite me ujutru, broj je 0611234567' => 'Ne zovite me ujutru',
	'Ne zovite me dok dete spava, broj je 0611234567' => 'Ne zovite me dok dete spava',
	'Ne zovite me radnim danima, moj broj je 0611234567' => 'Ne zovite me radnim danima',
	"My number is 0611234567, don't call me at work" => "don't call me at work",
) as $question => $condition ) {
	$GLOBALS['cortex_phone_intent'] = array( 'intent' => 'qualified', 'evidence' => $condition );
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$GLOBALS['cortex_contact_call'] = array( 'phone' => '0611234567', 'request' => 'Quotation' );
	$GLOBALS['cortex_checks'] = array();
	$agent->respond( $question, $phone_offer, 0, $id );
	$saved = (array) $store->get( $id )['contact'];
	$check( '0611234567' === ( $saved['phone'] ?? '' ) && false !== mb_stripos( $saved['request'], $condition ) && 1 === count( $GLOBALS['cortex_checks'] ), 'Keep the original restriction with a verified phone: ' . $question );
	$store->delete( array( $id ) );
}
foreach ( array( 'Ipak može poziv na', 'Može i poziv,', 'Actually, a call is fine:' ) as $change ) {
	$GLOBALS['cortex_phone_intent'] = array( 'intent' => 'renewal', 'evidence' => $change );
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$GLOBALS['cortex_contact_call'] = array( 'phone' => '0611234567' );
	$agent->respond( $change . ' 0611234567', $refusal, 0, $id );
	$check( '0611234567' === ( $store->get( $id )['contact']['phone'] ?? '' ), 'Verify an explicit change after a refused call: ' . $change );
	$store->delete( array( $id ) );
}
unset( $GLOBALS['cortex_phone_intent'] );
// The two pieces of evidence can occur on different visitor turns.
foreach ( array(
	array( array(), 'Želim da me pozovete, ali nemojte me zvati pre 17h', 'Na koji broj?', '0611234567', 'qualified', 'nemojte me zvati pre 17h' ),
	array( $refusal, 'Ipak može poziv', 'Na koji broj?', '0611234567', 'renewal', 'Ipak može poziv' ),
	array( $refusal, 'Actually, a call is fine', 'Which number?', '0611234567', 'renewal', 'Actually, a call is fine' ),
	array( $refusal, 'Moj broj je 0611234567', 'Da li sada želite poziv?', 'Da, može', 'renewal', 'Da, može' ),
) as list( $history, $earlier, $reply, $message, $intent, $evidence ) ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$history[] = array( 'role' => 'user', 'text' => $earlier );
	$history[] = array( 'role' => 'assistant', 'text' => $reply );
	$GLOBALS['cortex_phone_intent'] = compact( 'intent', 'evidence' );
	$GLOBALS['cortex_contact_call'] = array( 'phone' => '0611234567' );
	$agent->respond( $message, $history, 0, $id );
	$saved = (array) $store->get( $id )['contact'];
	$check( '0611234567' === ( $saved['phone'] ?? '' ) && ( 'renewal' === $intent || $evidence === $saved['request'] ), 'Verify separate visitor turns: ' . $earlier );
	$store->delete( array( $id ) );
}
unset( $GLOBALS['cortex_phone_intent'] );
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$history = array_merge( array( array( 'role' => 'user', 'text' => 'Ipak može poziv' ), array( 'role' => 'assistant', 'text' => 'OK.' ) ), $refusal );
$GLOBALS['cortex_phone_intent'] = array( 'intent' => 'renewal', 'evidence' => 'Ipak može poziv' );
$GLOBALS['cortex_contact_call'] = array( 'phone' => '0611234567' );
$agent->respond( 'Moj broj je 0611234567', $history, 0, $id );
$check( ! (array) $store->get( $id )['contact'], 'Ignore affirmative evidence before a more recent refusal' );
unset( $GLOBALS['cortex_phone_intent'] );
$store->delete( array( $id ) );
foreach ( array( array( $refusal, '0611234567' ), array( $refusal, 'Moj broj je 0611234567' ), array( array(), 'Ne zovite me više nikad, broj je 0611234567' ), array( array(), 'Ne zovite me. 0611234567' ) ) as list( $history, $question ) ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$GLOBALS['cortex_contact_call'] = array( 'phone' => '0611234567' );
	$agent->respond( $question, $history, 0, $id );
	$check( ! (array) $store->get( $id )['contact'], 'An allow label alone cannot override a refusal: ' . $question );
	$store->delete( array( $id ) );
}
foreach ( array( $refusal, $never ) as $history ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$GLOBALS['cortex_contact_call'] = array( 'phone' => '0611234567' );
	$GLOBALS['cortex_checks'] = array();
	$agent->respond( 'Nemojte me zvati pre 17h, broj je 0611234567', $history, 0, $id );
	$check( ! $GLOBALS['cortex_checks'] && ! (array) $store->get( $id )['contact'], 'Timing alone never reopens a declined channel' );
	$store->delete( array( $id ) );
}
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$GLOBALS['cortex_contact_call'] = array( 'request' => 'Status porudžbine 0611234567' );
$agent->respond( 'Gde je porudžbina 0611234567?', array(), 0, $id );
$check( ! (array) $store->get( $id )['contact'], 'Do not signal a successful save of a filtered identifier in a standalone request' );
$GLOBALS['cortex_contact_call'] = array( 'request' => 'Call after 5pm' );
$agent->respond( 'Nemojte me zvati pre 17h, broj je 0611234567', $refusal, 0, $id );
$check( ! (array) $store->get( $id )['contact'], 'A request alone cannot schedule a declined call' );
$GLOBALS['cortex_contact_call'] = array( 'request' => 'Ponuda do 100.000 RSD' );
$agent->respond( 'Treba mi ponuda do 100.000 RSD.', $refusal, 0, $id );
$check( array( 'request' => 'Ponuda do 100.000 RSD' ) === (array) $store->get( $id )['contact'], 'A previous phone refusal does not block a separate quotation request' );
$store->delete( array( $id ) );
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$GLOBALS['cortex_contact_call'] = array(
	'email'      => 'ana@example.com',
	'phone'      => '0611234567',
	'request'    => 'Quotation 061–123–4567',
	'address'    => '061/123-4567',
	'company'    => '061 123 4567',
	'first_name' => '0611234567',
	'website'    => 'https://example.com/0611234567',
);
$agent->respond( 'Ne zovite me na 0611234567, mejl je ana@example.com', array(), 0, $id );
$check( array( 'email' => 'ana@example.com', 'request' => 'Quotation' ) === (array) $store->get( $id )['contact'], 'Block a declined number copied to other lead fields' );
$store->delete( array( $id ) );
$override = static function ( $tools ) {
	$tools['save_contact_details'] = array(
		'parameters' => static function ( $context, $schema ) {
			$schema['properties']['mobile'] = array( 'type' => 'string' );
			return $schema;
		},
		'callback'   => static fn( $args ) => $args,
	);
	return $tools;
};
add_filter( 'wp_cortex_public_chat_tools', $override );
$turn = new Tools\Public\PublicContext( 1, 0, '', '' );
$turn->state['channels'] = array( 'phone' => 'declined' );
$turn->consent = new Tools\Public\ContactConsent( array(), 'Ne zovite me na 0611234567, mejl je ana@example.com.' );
$tools = Tools\ToolRegistry::build( $turn, array( new Tools\Public\SaveContactDetails() ) );
remove_filter( 'wp_cortex_public_chat_tools', $override );
$schema = $tools->declarations()[0]->getParameters()['properties'];
$check( isset( $schema['email'] ) && ! isset( $schema['mobile'] ) && ! isset( $schema['phone'] ), 'An override cannot advertise an alternate phone field' );
$allowed = array( 'email' => 'ana@example.com', 'request' => 'Budget 100.000 RSD' );
$extra = array( 'mobile' => '0611234567', 'custom' => array( 'ana@example.com' ), 'company' => '0611234567' );
$filtered = $tools->execute( new FunctionCall( 'override', 'save_contact_details', $allowed + $extra ) );
$check( $allowed === $filtered && array( 'email' => 'allow' ) === $turn->consent->decisions(), 'An override gets only verified channels and clean fields, without probing a refused number' );
$check( '[redacted] [redacted] 100.000 RSD' === Library::redact( 'ana(at)example.com 061–123–4567 100.000 RSD' ), 'Mask alternate formats without losing the price' );

foreach ( array(
	'address' => array( 'Kneza Miloša 12 11000 Beograd', 'Nemanjina 12/4 11000 Beograd' ),
	'request' => array( 'Isporuka do 15.03.2027', 'Budžet 1.250.000 RSD', 'Budžet 100.000,00 RSD', 'Budžet od 100.000 do 150.000', 'Zvati 17.00-20.00h', 'Available at 9.30 tomorrow', 'Available at 9.30am tomorrow', 'Quote needed, call me at 5.30pm', 'Interested in the chair shown at www.example.com', 'Zanima me ponuda…' ),
	'website' => array( 'https://example.com/product/123456' ),
) as $field => $details ) {
	foreach ( $details as $detail ) {
		foreach ( array( false, true ) as $email ) {
			$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
			$GLOBALS['cortex_checks'] = array();
			$GLOBALS['cortex_contact_call'] = array( $field => $detail ) + ( $email ? array( 'email' => 'ana@example.com' ) : array() );
			$agent->respond( $detail . ( $email ? ', ana@example.com' : '' ), array(), 0, $id );
			$saved = (array) $store->get( $id )['contact'];
			$check( $detail === ( $saved[ $field ] ?? '' ) && $email === isset( $saved['email'] ) && (int) ( $email || Tools\Public\ContactConsent::has_number( $detail ) ) === count( $GLOBALS['cortex_checks'] ), 'Keep a non-contact value intact with at most one check: ' . $detail );
			$store->delete( array( $id ) );
		}
	}
}
$proposal = array( 'email' => 'ana@example.com' );
foreach ( array(
	array( 'This is the address of a colleague: ana@example.com', 'allow', 'other', 'ana@example.com' ),
	array( '“Contact ana@example.com” is a quote.', 'deny', 'visitor', 'ana@example.com' ),
	array( 'Maybe ana@example.com', 'unclear', 'visitor', 'ana@example.com' ),
	array( 'My address is ana@example.com', 'allow', 'visitor', 'Fabricated ana@example.com' ),
	array( 'My address is ana@example.com', 'allow', 'visitor', 'My address' ),
) as list( $question, $decision, $owner, $quote ) ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$GLOBALS['cortex_contact_call'] = $proposal + array( 'request' => 'Quotation' );
	$GLOBALS['cortex_consent_reply'] = wp_json_encode( array( 'email' => compact( 'decision', 'owner', 'quote' ) ) );
	$agent->respond( $question, array(), 0, $id );
	$check( ! (array) $store->get( $id )['contact'], 'Reject unsupported consent: ' . $decision . ' / ' . $owner . ' / ' . $quote );
	$store->delete( array( $id ) );
}
unset( $GLOBALS['cortex_consent_reply'] );
$GLOBALS['cortex_checks'] = array();
$check_contact = new Tools\Public\ContactConsent( array( array( 'role' => 'assistant', 'text' => 'ana@example.com' ) ), 'Not me: dana@example.com 10611234567' );
$check( ! $check_contact->verify( $proposal + array( 'phone' => '0611234567' ) ) && ! $GLOBALS['cortex_checks'], 'Skip verification for assistant-only values and partial matches' );
$check_contact = new Tools\Public\ContactConsent( array(), 'Email ana at example dot com or call 061 123 4567.' );
$GLOBALS['cortex_consent_reply'] = '{"email":{"decision":"allow","owner":"visitor","quote":"ana at example dot com"},"phone":{"decision":"allow","owner":"visitor","quote":"061 123 4567"}}';
$verified = $check_contact->verify( $proposal + array( 'phone' => '0611234567' ) );
$check( 2 === count( $verified ) && $proposal === $check_contact->verify( $proposal ) && ! $check_contact->verify( array( 'email' => 'other@example.com' ) ) && 1 === count( $GLOBALS['cortex_checks'] ), 'One check covers both channels and never approves a substituted value' );
unset( $GLOBALS['cortex_consent_reply'] );
$GLOBALS['cortex_unavailable'] = true;
$check_contact = new Tools\Public\ContactConsent( array(), 'Contact me at ana@example.com' );
$check( ! $check_contact->verify( $proposal ) && ! $check_contact->verify( $proposal ) && 2 === count( $GLOBALS['cortex_checks'] ), 'Verification failure leaves details unsaved without another call' );
unset( $GLOBALS['cortex_unavailable'] );
$check_contact = new Tools\Public\ContactConsent( array(), 'Isporuka do 15.03.2027' );
$fields = array( 'request' => 'Isporuka do 15.03.2027' );
$GLOBALS['cortex_consent_reply'] = '{}';
$check_contact->verify( array(), array(), $fields );
$check( null === $check_contact->other_fields( $fields ), 'Do not save a silently truncated date after an incomplete check' );
$check_contact = new Tools\Public\ContactConsent( array(), 'Ne zovite me ujutru, moj broj je 0611234567', 'qualified' );
$GLOBALS['cortex_consent_reply'] = '{"phone":{"decision":"allow","owner":"visitor","quote":"0611234567","intent":"qualified","evidence":"Ne zovite me ujutru","recorded":"ne zvati ujutru"}}';
$fields = array( 'request' => 'Ponuda, ne zvati ujutru' );
$verified = $check_contact->verify( array( 'phone' => '0611234567' ), array(), $fields );
$check( isset( $verified['phone'] ) && 1 === substr_count( $check_contact->with_restriction( $verified + $fields )['request'], 'ujutru' ), 'Do not duplicate a restriction already present in the request' );
$check( 'Ne zovite me ujutru' === $check_contact->with_restriction( $verified )['request'], 'An absent summary cannot suppress an actual restriction' );
unset( $GLOBALS['cortex_consent_reply'] );
$long = str_repeat( 'Details. ', 90 ) . 'Možete li ostaviti mejl?';
$check_contact = new Tools\Public\ContactConsent( array( array( 'role' => 'assistant', 'text' => $long ) ), 'ana(at)example.com' );
$GLOBALS['cortex_consent_reply'] = '{"email":{"decision":"allow","owner":"visitor","quote":"ana(at)example.com"}}';
$check( $proposal === $check_contact->verify( $proposal ) && mb_substr( $long, -500 ) === end( $GLOBALS['cortex_checks'] )['messages'][0]['text'], 'Keep the final question and accept a compact spelled address' );
unset( $GLOBALS['cortex_consent_reply'] );
$phone = array( 'phone' => '0611234567' );
foreach ( array( array( $proposal, $phone ), array( $phone, $proposal ) ) as list( $first, $second ) ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$turn = new Tools\Public\PublicContext( $id, 0, '', '' );
	$turn->consent = new Tools\Public\ContactConsent( array(), 'Contact me at ana@example.com or 061–123–4567.' );
	$tools = Tools\ToolRegistry::build( $turn, array( new Tools\Public\SaveContactDetails() ) );
	$GLOBALS['cortex_checks'] = array();
	$GLOBALS['cortex_consent_reply'] = '{"email":{"decision":"allow","owner":"visitor","quote":"ana@example.com"},"phone":{"decision":"allow","owner":"visitor","quote":"061–123–4567"}}';
	$tools->execute( new FunctionCall( 'one', 'save_contact_details', $first ) );
	$check( $first === (array) $store->get( $id )['contact'], 'Never save a channel before the agent proposes it' );
	$tools->execute( new FunctionCall( 'two', 'save_contact_details', $second ) );
	$check( 1 === count( $GLOBALS['cortex_checks'] ) && $first + $second === (array) $store->get( $id )['contact'], 'One check covers separate calls in either order' );
	$store->delete( array( $id ) );
}
$GLOBALS['cortex_checks'] = array();
$check_contact = new Tools\Public\ContactConsent( array(), 'Zovite me na 0611234567 ili pišite na ana@example.com, budžet 100.000 RSD' );
$GLOBALS['cortex_consent_reply'] = '{"email":{"decision":"allow","owner":"visitor","quote":"ana@example.com"},"phone":{"decision":"allow","owner":"visitor","quote":"0611234567","value":"0611234567"},"numbers":["detail"]}';
$verified = $check_contact->verify( $proposal, array(), array( 'request' => 'Budžet 100.000 RSD' ) );
$check( $proposal === $verified && $phone === $check_contact->verify( $phone ) && 1 === count( $GLOBALS['cortex_checks'] ) && ! $check_contact->verify( array( 'phone' => '100000' ) ), 'Verify a second channel alongside a price without approving that price as a number' );
foreach ( array(
	array( '0611234567', '+381611234567', '0611234567' ),
	array( '+381611234567', '0611234567', '+381611234567' ),
	array( '00381611234567', '+381611234567', '00381611234567' ),
	array( '+381 (0)61 123 4567', '+381611234567', '+381 (0)61 123 4567' ),
	array( '0611234567 17-20h', '0611234567', '0611234567' ),
	array( 'posle 17. 0611234567', '0611234567', '0611234567' ),
	array( '0611234567 0641112223', '0611234567', '0611234567' ),
	array( 'Kneza Miloša 12 0611234567', '0611234567', '0611234567' ),
	array( '061 / 123 4567', '0611234567', '0611234567' ),
	array( '381611234567', '+381611234567', '+381611234567' ),
	array( '0038765123456', '+38765123456', '0038765123456' ),
	array( '+38765123456', '0038765123456', '+38765123456' ),
	array( '61 123 4567', '+381611234567', '61 123 4567' ),
	array( '0611234567 (17-20h)', '0611234567', '0611234567' ),
	array( '061 123 4567 / 011 222 333', '061 123 4567', '061 123 4567' ),
) as list( $written, $candidate, $expected ) ) {
	$check_contact = new Tools\Public\ContactConsent( array(), 'Zovite me na ' . $written );
	$GLOBALS['cortex_consent_reply'] = wp_json_encode( array( 'phone' => array( 'decision' => 'allow', 'owner' => 'visitor', 'quote' => $written ) ) );
	$check( array( 'phone' => $expected ) === $check_contact->verify( array( 'phone' => $candidate ) ), 'Match the complete supplied number: ' . $written );
}
unset( $GLOBALS['cortex_consent_reply'] );
foreach ( array( 'Moj mejl je ana@example.com' => $proposal, 'My phone number is 0611234567' => $phone ) as $message => $fields ) {
	$GLOBALS['cortex_checks'] = array();
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$GLOBALS['cortex_contact_call'] = $fields;
	$agent->respond( $message, array(), 0, $id );
	$check( ! $GLOBALS['cortex_checks'] && $fields === (array) $store->get( $id )['contact'], 'Skip the second model for an unambiguous self-identification: ' . $message );
	$store->delete( array( $id ) );
}
foreach ( array( '061*123*4567', '061: 123: 4567', '061,123,4567', '061_123_4567', '61 123 4567', "061\n1234567", '381611234567' ) as $copy ) {
	$consent = new Tools\Public\ContactConsent( array(), 'Ne zovite me na 0611234567.' );
	$fields = array( 'company' => $copy, 'request' => $copy );
	$consent->verify( array(), array( 'phone' => 'declined' ), $fields, '0611234567' );
	$check( array() === $consent->other_fields( $fields ), 'Do not copy a declined number into a second field: ' . $copy );
}
foreach ( array( true, false ) as $email_first ) {
	foreach ( array( array( 'request' => 'Budžet 100.000 RSD' ), array( 'address' => 'Kneza Miloša 12 11000 Beograd' ) ) as $detail ) {
		$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
		$turn = new Tools\Public\PublicContext( $id, 0, '', '' );
		$turn->consent = new Tools\Public\ContactConsent( array(), 'Mejl je ana@example.com, broj 0611234567, ' . current( $detail ) );
		$tools = Tools\ToolRegistry::build( $turn, array( new Tools\Public\SaveContactDetails() ) );
		$GLOBALS['cortex_checks'] = array();
		$GLOBALS['cortex_consent_reply'] = wp_json_encode( array(
			'email' => array( 'decision' => 'allow', 'owner' => 'visitor', 'quote' => 'ana@example.com' ),
			'phone' => array( 'decision' => 'allow', 'owner' => 'visitor', 'quote' => '0611234567', 'value' => '0611234567' ),
			'numbers' => $email_first ? array( 'private', 'detail' ) : array( 'detail' ),
		) );
		$tools->execute( new FunctionCall( 'one', 'save_contact_details', $email_first ? $proposal : $phone + $detail ) );
		$tools->execute( new FunctionCall( 'two', 'save_contact_details', $email_first ? $phone + $detail : $proposal ) );
		$check( 1 === count( $GLOBALS['cortex_checks'] ) && $proposal + $phone + $detail == (array) $store->get( $id )['contact'], 'Check both channels and numeric details once in either order: ' . current( $detail ) );
		$store->delete( array( $id ) );
	}
}
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$turn = new Tools\Public\PublicContext( $id, 0, '', '' );
$turn->phone_check = 'qualified';
$turn->consent = new Tools\Public\ContactConsent( array(), 'Nemojte me zvati pre 17h, broj je 0611234567, mejl ana@example.com', 'qualified' );
$tools = Tools\ToolRegistry::build( $turn, array( new Tools\Public\SaveContactDetails() ) );
$GLOBALS['cortex_consent_reply'] = '{"email":{"decision":"allow","owner":"visitor","quote":"ana@example.com"},"phone":{"decision":"allow","owner":"visitor","quote":"0611234567","intent":"qualified","evidence":"Nemojte me zvati pre 17h"}}';
$tools->execute( new FunctionCall( 'one', 'save_contact_details', $phone ) );
$tools->execute( new FunctionCall( 'two', 'save_contact_details', $proposal + array( 'request' => 'Ponuda' ) ) );
$saved = (array) $store->get( $id )['contact'];
$check( "Nemojte me zvati pre 17h\nPonuda" === $saved['request'] && 3 === count( $saved ), 'Preserve a verified condition across separate writes and keep internal keys private' );
unset( $GLOBALS['cortex_consent_reply'] );
$GLOBALS['cortex_contact_call'] = array( 'request' => 'Ponuda za 10 stolica' );
$agent->respond( 'Ponuda za 10 stolica', array(), 0, $id );
$check( "Nemojte me zvati pre 17h\nPonuda za 10 stolica" === $store->get( $id )['contact']['request'], 'A new topic does not overwrite the callback condition' );
$GLOBALS['cortex_consent_reply'] = '{"timing":{"action":"replace","evidence":"nemojte me zvati pre 18h","topic":""}}';
$GLOBALS['cortex_contact_call'] = array( 'request' => 'Ne zvati pre 18h' );
$agent->respond( 'Samo nemojte me zvati pre 18h', array(), 0, $id );
$check( "nemojte me zvati pre 18h\nPonuda za 10 stolica" === $store->get( $id )['contact']['request'], 'A later verified timing correction updates an existing phone without losing the topic' );
$history = array( array( 'role' => 'user', 'text' => 'Zovite me na 0611234567' ), array( 'role' => 'assistant', 'text' => 'Zabeleženo.' ) );
$GLOBALS['cortex_consent_reply'] = '{"timing":{"action":"replace","evidence":"nemojte me zvati pre 19h","topic":""},"phone":{"decision":"allow","owner":"visitor","quote":"Zovite me na 0611234567"}}';
$GLOBALS['cortex_contact_call'] = $phone + array( 'request' => 'Ne zvati pre 19h' );
$agent->respond( 'Samo nemojte me zvati pre 19h', $history, 0, $id );
$check( "nemojte me zvati pre 19h\nPonuda za 10 stolica" === $store->get( $id )['contact']['request'], 'A verifier may mention the previous number without writing it again' );
$turn = new Tools\Public\PublicContext( $id, 0, '', '' );
$turn->phone_check = 'qualified';
$turn->consent = new Tools\Public\ContactConsent( $history, 'Samo nemojte me zvati pre 19h', 'qualified' );
$tools = Tools\ToolRegistry::build( $turn, array( new Tools\Public\SaveContactDetails() ) );
$updated = $tools->execute( new FunctionCall( 'time', 'save_contact_details', array( 'request' => 'Ne zvati pre 19h' ) ) );
$check( ! empty( $updated['saved'] ) && ! isset( $updated['next_step'] ) && ! isset( $updated['contact']['phone'] ) && str_contains( $updated['note'], 'existing phone' ), 'Do not ask for an existing phone again or disclose it after a timing change' );
$store->delete( array( $id ) );
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$GLOBALS['cortex_contact_call'] = array( 'request' => 'Ne zvati pre 19h' );
$agent->respond( 'Samo nemojte me zvati pre 19h', $history, 0, $id );
$check( ! (array) $store->get( $id )['contact'], 'Timing alone cannot create a contact from browser history' );
unset( $GLOBALS['cortex_consent_reply'] );
$GLOBALS['cortex_checks'] = array();
$GLOBALS['cortex_contact_call'] = $proposal;
$agent->respond( 'Moj mejl je ana@example.com', array(), 0, $id );
$GLOBALS['cortex_contact_call'] = $proposal + array( 'request' => 'Ponuda' );
$history[0]['text'] = 'Moj mejl je ana@example.com';
$agent->respond( 'Ponuda', $history, 0, $id );
$check( ! $GLOBALS['cortex_checks'] && $proposal + array( 'request' => 'Ponuda' ) === (array) $store->get( $id )['contact'], 'Do not recheck or resubmit a historical channel on a topic update' );
$check( ! $store->contact_state( $id, array( 'email' => 'other@example.com' ) )['matched'], 'An existing email does not imply that a different address was saved' );
$store->delete( array( $id ) );
// A number in history can still be awaiting consent or a successful first write.
foreach ( array( $phone, $phone + $proposal ) as $pending ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$earlier = implode( ', ', $pending );
	if ( isset( $pending['email'] ) ) {
		$GLOBALS['cortex_contact_call'] = $pending;
		$GLOBALS['cortex_consent_reply'] = '';
		$agent->respond( $earlier, array(), 0, $id );
		unset( $GLOBALS['cortex_consent_reply'] );
		$check( ! (array) $store->get( $id )['contact'], 'Failed verification does not create a contact' );
	}
	$history = array( array( 'role' => 'user', 'text' => $earlier ), array( 'role' => 'assistant', 'text' => 'Da li su to vaši podaci za kontakt?' ) );
	$GLOBALS['cortex_checks'] = array();
	$GLOBALS['cortex_contact_call'] = $pending + array( 'request' => 'Ponuda za stolicu' );
	$agent->respond( 'Da, zbog ponude za stolicu', $history, 0, $id );
	$check( 1 === count( $GLOBALS['cortex_checks'] ) && $pending + array( 'request' => 'Ponuda za stolicu' ) == (array) $store->get( $id )['contact'], 'Verify an unsaved historical contact together with the new topic' );
	$store->delete( array( $id ) );
}
foreach ( array( 'Najbolje posle 17h', 'Posle 17h', 'After 5pm works best' ) as $answer ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$store->save_contact( $id, $phone + array( 'request' => 'Ponuda za 10 stolica' ) );
	$history = array( array( 'role' => 'user', 'text' => 'Ponuda za 10 stolica, 0611234567' ), array( 'role' => 'assistant', 'text' => 'Kada vam odgovara poziv?' ) );
	$GLOBALS['cortex_checks'] = array();
	$GLOBALS['cortex_contact_call'] = array( 'request' => 'Zvati posle 17h' );
	$GLOBALS['cortex_consent_reply'] = wp_json_encode( array( 'timing' => array( 'action' => 'replace', 'evidence' => $answer, 'topic' => '' ) ) );
	$agent->respond( $answer, $history, 0, $id );
	$check( 1 === count( $GLOBALS['cortex_checks'] ) && $answer . "\nPonuda za 10 stolica" === $store->get( $id )['contact']['request'], 'A first timing reply preserves the existing inquiry: ' . $answer );
	$store->delete( array( $id ) );
}
unset( $GLOBALS['cortex_consent_reply'] );
$condition = 'Nemojte me zvati pre 17h';
$history = array( array( 'role' => 'user', 'text' => $condition . ', broj je 0611234567' ), array( 'role' => 'assistant', 'text' => 'Zabeleženo.' ) );
foreach ( array( array(), $phone, $proposal ) as $repeat ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$store->save_contact( $id, $phone + array( 'request' => 'Ponuda' ), $condition );
	$budget = '10 stolica, budžet 100.000 RSD';
	$GLOBALS['cortex_checks'] = array();
	$GLOBALS['cortex_contact_call'] = $repeat + array( 'request' => $budget );
	$agent->respond( $budget . ( isset( $repeat['email'] ) ? ', mejl ana@example.com' : '' ), $history, 0, $id );
	$saved = (array) $store->get( $id )['contact'];
	$check( 1 === count( $GLOBALS['cortex_checks'] ) && $condition . "\n" . $budget === $saved['request'] && isset( $repeat['email'] ) === isset( $saved['email'] ), 'Keep numeric topic edits separate from historical callback conditions' );
	$store->delete( array( $id ) );
}
foreach ( array(
	array( 'Ipak me zovite posle 19h', 'Zvati posle 19h', 'replace', 'posle 19h', '', "posle 19h\nPonuda" ),
	array( 'Može i posle 15h', 'Zvati posle 15h', 'replace', 'posle 15h', '', "posle 15h\nPonuda" ),
	array( $condition . ', kao što rekoh, treba mi i sto', 'Treba i sto', 'keep', '', '', $condition . "\nTreba i sto" ),
	array( 'Nemojte me zvati pre 18h, i treba mi i sto', 'Treba i sto. Ne zvati pre 18h', 'replace', 'Nemojte me zvati pre 18h', 'Treba i sto', "Nemojte me zvati pre 18h\nTreba i sto" ),
	array( 'Ipak me zovite bilo kada', 'Zvati bilo kada', 'clear', 'bilo kada', '', 'Ponuda' ),
	array( 'Ipak me zovite bilo kada na 0611234567', '', 'clear', 'bilo kada', '', 'Ponuda' ),
	array( 'Nova tema', 'Nova tema', 'clear', 'bilo kada', '', $condition . "\nPonuda" ),
	array( 'Nova tema', 'Nova tema', 'replace', $condition, '', $condition . "\nPonuda" ),
	array( 'Zovite posle 19h', 'Zvati posle 19h', 'replace', 'posle 19h', 'invented', $condition . "\nPonuda" ),
) as list( $message, $request, $action, $evidence, $topic, $expected ) ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$store->save_contact( $id, $phone + array( 'request' => 'Ponuda' ), $condition );
	$GLOBALS['cortex_checks'] = array();
	$GLOBALS['cortex_contact_call'] = $request ? compact( 'request' ) : $phone;
	$GLOBALS['cortex_consent_reply'] = wp_json_encode( array( 'timing' => compact( 'action', 'evidence', 'topic' ), 'phone' => array( 'decision' => 'allow', 'owner' => 'visitor', 'quote' => '0611234567' ) ) );
	$agent->respond( $message, $history, 0, $id );
	$saved = (array) $store->get( $id )['contact'];
	$check( 1 === count( $GLOBALS['cortex_checks'] ) && $expected === $saved['request'] && ! isset( $saved['_restriction'] ), 'Apply only evidenced timing edits without losing the topic: ' . $message );
	if ( 'Ponuda' === $expected ) {
		$check( 'New' === $store->save_contact( $id, array( 'request' => 'New' ) )['request'], 'A removed restriction stays removed' );
	}
	$store->delete( array( $id ) );
}
foreach ( array( 'Zovite me 08.00-16.00', 'Nemojte me zvati 08.00-16.00', 'Nemojte me zvati pre 10.01.2027' ) as $evidence ) {
	foreach ( array( 'detail', 'private', '' ) as $label ) {
		$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
		$GLOBALS['cortex_contact_call'] = $phone;
		$GLOBALS['cortex_consent_reply'] = wp_json_encode( array( 'phone' => array( 'decision' => 'allow', 'owner' => 'visitor', 'quote' => '0611234567', 'intent' => 'qualified', 'evidence' => $evidence ), 'numbers' => array( $label ) ) );
		$agent->respond( $evidence . ', broj je 0611234567', array(), 0, $id );
		$saved = (array) $store->get( $id )['contact'];
		$check( 'detail' === $label ? $phone + array( 'request' => $evidence ) === $saved : ! $saved, 'Require non-contact evidence for dotted dates and times: ' . $evidence . ' / ' . $label );
		$store->delete( array( $id ) );
	}
}
unset( $GLOBALS['cortex_consent_reply'] );
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$before = $store->save_contact( $id, $phone + array( 'request' => 'Ponuda' ), $condition );
$GLOBALS['cortex_contact_call'] = array( 'request' => 'Zvati posle 18h, ponuditi i sto' );
$GLOBALS['cortex_consent_reply'] = '';
$GLOBALS['cortex_test_reply'] = 'The desk was saved.';
$failed = $agent->respond( 'Zovite posle 18h, treba mi i sto', $history, 0, $id );
$check( 'error' === $failed['items'][0]['role'] && ! str_contains( $failed['items'][0]['text'], 'desk' ) && $before === $store->get( $id )['contact'], 'A failed timing check cannot produce a false partial confirmation' );
unset( $GLOBALS['cortex_test_reply'], $GLOBALS['cortex_consent_reply'] );
$store->delete( array( $id ) );
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$history[0]['text'] = 'Nemojte me zvati pre 10.01.2027';
$history[1]['text'] = 'Na koji broj?';
$GLOBALS['cortex_contact_call'] = $phone;
$GLOBALS['cortex_phone_intent'] = array( 'intent' => 'qualified', 'evidence' => $history[0]['text'] );
$agent->respond( '0611234567', $history, 0, $id );
$check( $history[0]['text'] === ( $store->get( $id )['contact']['request'] ?? '' ), 'A dated restriction can precede the phone number' );
unset( $GLOBALS['cortex_phone_intent'] );
$store->delete( array( $id ) );
foreach ( array( 'deny', 'outage' ) as $mode ) {
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$turn = new Tools\Public\PublicContext( $id, 0, '', '' );
	$turn->consent = new Tools\Public\ContactConsent( array(), 'A colleague: ana@example.com.' );
	$tools = Tools\ToolRegistry::build( $turn, array( new Tools\Public\SaveContactDetails() ) );
	$GLOBALS['cortex_checks'] = array();
	$GLOBALS['cortex_unavailable'] = 'outage' === $mode;
	$GLOBALS['cortex_consent_reply'] = '{"email":{"decision":"deny","owner":"other","quote":"ana@example.com"}}';
	$first = $tools->execute( new FunctionCall( 'one', 'save_contact_details', $proposal ) );
	$second = $tools->execute( new FunctionCall( 'two', 'save_contact_details', $proposal ) );
	$check( isset( $first['error'] ) && $first === $second && 1 === count( $GLOBALS['cortex_checks'] ) && ( 'deny' === $mode ) === str_contains( $first['error'], 'refused' ), 'Preserve the original error on retry: ' . $mode );
	$tools->execute( new FunctionCall( 'three', 'save_contact_details', array( 'request' => 'ana@example.com', 'website' => 'mailto:ana@example.com', 'address' => 'ana(at)example.com' ) ) );
	$check( ! (array) $store->get( $id )['contact'], 'Do not accept an unverified email in other fields on retry' );
	$store->delete( array( $id ) );
}
unset( $GLOBALS['cortex_unavailable'], $GLOBALS['cortex_consent_reply'] );
$GLOBALS['cortex_test_calls'] = array();
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$items = array();
foreach ( array( 'first', 'second', 'third', 'fourth', 'fifth', 'sixth' ) as $name ) {
	$items[] = array( 'role' => 'user', 'text' => "Find the $name model" );
	$items[] = array( 'role' => 'assistant', 'text' => 'No results.', 'knowledge_trace' => ( new Tools\Public\PublicContext( 0, 0, '', '' ) )->trace() );
}
$store->append( $id, $items );
$local = Analyzer::scan();
$row = $local['findings'][1];
$detail = Analyzer::scan( 'detail', array( $row['id'] ) )['finding'];
$check( ! isset( $row['trace'] ) && ! isset( $row['sources'] ) && isset( $detail['trace'], $detail['sources'] ) && $detail['id'] === $row['id'] && $detail['status'] === $row['status'], 'Load the selected exchange on demand without changing its classification' );
update_option( 'wp_cortex_knowledge_settings', array( 'chats' => false ), false );
$check( null === Analyzer::scan( 'detail', array( $row['id'] ) )['finding'], 'Recheck conversation review permissions when opening a finding' );
update_option( 'wp_cortex_knowledge_settings', $config, false );
$check( 2 === $local['pending'] && 'unchecked' === $local['findings'][0]['status'] && ! $GLOBALS['cortex_test_calls'], 'Local checks identify absent tool use and estimate calls without sending data' );
update_option( 'wp_cortex_knowledge_settings', $config + array( 'schedule' => 'daily' ), false );
do_action( Analyzer::HOOK );
$first = Analyzer::scan();
$check( array_fill( 0, 5, 1 ) === array_values( $GLOBALS['cortex_attempts'][0] ) && 5 === array_sum( get_option( 'wp_cortex_knowledge_review' )['attempts'] ), 'Reserve each attempt before the request and count a failed batch only once' );
$check( 1 === count( $GLOBALS['cortex_test_calls'] ) && wp_next_scheduled( Analyzer::HOOK ) > time() && wp_next_scheduled( Analyzer::HOOK ) <= time() + MINUTE_IN_SECONDS, 'A cron tick spends one call and schedules unfinished work' );
wp_clear_scheduled_hook( Analyzer::HOOK );
update_option( 'wp_cortex_knowledge_settings', $config, false );
do_action( Analyzer::HOOK );
$check( 1 === count( $GLOBALS['cortex_test_calls'] ) && ! wp_next_scheduled( Analyzer::HOOK ), 'A disabled schedule does not restart even when an old event fires' );
$second = Analyzer::scan( 'ai' );
$check( 1 === $first['usage']['failed'] && 'Find the sixth model' === $GLOBALS['cortex_test_calls'][1][0]['question'], 'Bad batches yield to untouched candidates' );
for ( $i = 0; $i < 5; $i++ ) {
	$result = Analyzer::scan( 'ai' );
}
$check( ! $result['pending'] && 1 === $result['paused'] && 7 === $result['usage']['targeted'] && 2 === $result['usage']['failed'], 'Isolated retries stop after the second failure and count all requests' );
Library::save( Library::ENTRIES, array( 'type' => 'rule', 'title' => 'Unrelated', 'text' => 'Short sentences.', 'active' => true ) );
$check( ! Analyzer::scan( 'ai' )['pending'] && 7 === count( $GLOBALS['cortex_test_calls'] ), 'No repeat spend on unrelated policy edits' );
$check( 1 === Analyzer::scan( 'retry' )['pending'] && 7 === count( $GLOBALS['cortex_test_calls'] ), 'Manual retry only requeues failed cases' );
update_option( 'wp_cortex_knowledge_settings', array_merge( $config, array( 'limit' => 7 ) ), false );
$check( 0 === Analyzer::scan( 'ai' )['remaining'] && 7 === count( $GLOBALS['cortex_test_calls'] ), 'Respect a depleted budget' );
update_option( 'wp_cortex_knowledge_settings', $config + array( 'reasoning' => 'medium' ), false );
$check( 2 === Analyzer::scan()['pending'] && 7 === count( $GLOBALS['cortex_test_calls'] ), 'Changing only review effort invalidates old verdicts without spending a call' );
$store->delete( array( $id ) );
$check( null === Analyzer::scan( 'detail', array( $row['id'] ) )['finding'], 'Do not return deleted exchanges on a later request' );
$check( ! Analyzer::scan()['turns'] && ! str_contains( wp_json_encode( get_option( 'wp_cortex_knowledge_review' ) ), 'first model' ), 'Deleted conversations leave no cached excerpts' );

$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$store->append(
	$id,
	array(
		array( 'role' => 'user', 'text' => 'Preporuči mi dve stolice.' ),
		array( 'role' => 'assistant', 'text' => str_replace( '#', 'https://cortex.invalid/product/', $three ) ),
	)
);
$review = new \WPCortex\Knowledge\Evidence();
$check( in_array( 'count', array_merge( ...array_values( array_column( $review->cases, 'signals' ) ) ), true ), 'Select extra recommendations for targeted review before masking links' );
$store->delete( array( $id ) );

$rule = Library::save( Library::ENTRIES, array( 'type' => 'rule', 'title' => 'Delivery', 'text' => 'Parcel delivery takes 3 days.', 'active' => true ) );
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$context = new Tools\Public\PublicContext( 0, 0, '', '' );
$context->prepare_knowledge( 'Delivery?' );
$store->append(
	$id,
	array(
		array( 'role' => 'user', 'text' => 'Delivery?' ),
		array( 'role' => 'assistant', 'text' => 'Parcel delivery takes 6 days.', 'knowledge_trace' => $context->trace() ),
	)
);
$finding = Analyzer::scan()['findings'][0];
$check( 'numbers' === $finding['status'] && $rule['id'] === $finding['rule']['id'], 'Flag a possible numerical conflict with a historically applied rule' );
$fingerprint = $finding['id'];
$rule['text'] = 'Parcel delivery takes 8 days.';
$rule = Library::save( Library::ENTRIES, $rule );
update_option( 'wp_cortex_knowledge_settings', $config + array( 'depth' => 'deep' ), false );
$check( isset( ( new \WPCortex\Knowledge\Evidence() )->cases[ $fingerprint ] ), 'A current rule edit cannot change the historical conversation key' );
$store->delete( array( $id ) );
Library::save( Library::ENTRIES, $rule, true );

// A temporary outage must not consume every call or pause individual cases.
delete_option( 'wp_cortex_knowledge_usage' );
delete_option( 'wp_cortex_knowledge_review' );
update_option( 'wp_cortex_knowledge_settings', array( 'schedule' => 'daily', 'limit' => 30 ) + $config, false );
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$items = array();
for ( $i = 0; $i < 25; ++$i ) {
	$items[] = array( 'role' => 'user', 'text' => "Mira asks about model $i" );
	$items[] = array( 'role' => 'assistant', 'text' => 'No results.' );
}
$store->append( $id, $items );
$GLOBALS['cortex_unavailable'] = true;
do_action( Analyzer::HOOK );
$failed = Analyzer::scan();
$check( 1 === $failed['usage']['count'] && 1 === $failed['usage']['failed'] && 5 === $failed['pending'] && ! $failed['paused'] && wp_next_scheduled( Analyzer::HOOK ) > time() + HOUR_IN_SECONDS, 'Stop after one unavailable request and preserve the regular cron interval' );
$check( ! str_contains( $failed['error'], 'private provider diagnostic' ) && ! get_option( 'wp_cortex_knowledge_review' )['attempts'], 'Do not expose diagnostics or penalize individual items for an outage' );
wp_clear_scheduled_hook( Analyzer::HOOK );
unset( $GLOBALS['cortex_unavailable'] );
$GLOBALS['cortex_test_reply'] = wp_json_encode( array( 'items' => array_map( static fn( $i ) => array( 'index' => $i, 'status' => 'behavior', 'topic' => 'chairs' ), range( 0, 4 ) ) ) );
do_action( Analyzer::HOOK );
wp_clear_scheduled_hook( Analyzer::HOOK );
unset( $GLOBALS['cortex_test_reply'] );
$recovered = Analyzer::scan();
$check( 4 === $recovered['pending'] && ! $recovered['error'] && 2 === $recovered['usage']['count'], 'Automatically resume pending work after the provider recovers' );
$group = $recovered['findings'][0]['exchanges'];
$keys  = array_keys( $group );
$check( 5 === count( $group ) && 5 === count( array_unique( array_column( $group, 'question' ) ) ), 'Keep all questions in a shared topic available for inspection' );
$store->save_contact( $id, array( 'first_name' => 'Mira' ) );
$masked = Analyzer::scan();
$check( 4 === $masked['pending'] && ! str_contains( wp_json_encode( $masked ), 'Mira' ) && $keys === array_keys( $masked['findings'][0]['exchanges'] ), 'Mask a later contact name without requeueing completed reviews' );
$selected = Analyzer::scan( 'detail', array( $keys[2] ) )['finding'];
$check( $selected['ai'] && '[redacted] asks about model 2' === $selected['question'], 'Load the requested member with current masking and its own verdict' );
$kept = Analyzer::scan( 'dismiss', array( $keys[2] ) )['findings'][0]['exchanges'];
$check( 4 === count( $kept ) && ! isset( $kept[ $keys[2] ] ), 'Dismissing one member leaves the other exchanges available' );
$store->delete( array( $id ) );

// A content rejection must not keep its neighbors at the front of the queue.
delete_option( 'wp_cortex_knowledge_usage' );
delete_option( 'wp_cortex_knowledge_review' );
update_option( 'wp_cortex_knowledge_settings', array( 'limit' => 30 ) + $config, false );
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$items[2]['text'] = 'problematic input';
$store->append( $id, $items );
$GLOBALS['cortex_reject'] = true;
$blocked = Analyzer::scan( 'ai' );
$check( is_wp_error( $blocked ) && 'rejected' === $blocked->get_error_code() && 1 === Analyzer::scan()['usage']['count'], 'Stop the current run on a rejected input' );
for ( $i = 0; $i < 9; ++$i ) {
	Analyzer::scan( 'ai' );
}
$result = Analyzer::scan();
unset( $GLOBALS['cortex_reject'] );
$check( 24 === count( get_option( 'wp_cortex_knowledge_review' )['verdicts'] ) && 1 === $result['paused'] && 0 === $result['pending'] && 10 === $result['usage']['count'] && 2 === $result['usage']['failed'], 'Isolate one rejected input and finish the other 24 without rebilling the full batch' );

// A rejected item should not postpone the rest of a weekly review for a week.
delete_option( 'wp_cortex_knowledge_usage' );
delete_option( 'wp_cortex_knowledge_review' );
update_option( 'wp_cortex_knowledge_settings', array( 'schedule' => 'weekly', 'limit' => 30 ) + $config, false );
$GLOBALS['cortex_reject'] = true;
for ( $i = 0; $i < 10; ++$i ) {
	wp_clear_scheduled_hook( Analyzer::HOOK );
	do_action( Analyzer::HOOK );
	$next = wp_next_scheduled( Analyzer::HOOK );
	$check( $next && ( $i < 9 ? $next <= time() + MINUTE_IN_SECONDS : $next > time() + DAY_IN_SECONDS ), 'Schedule only pending review work at one-minute intervals, batch ' . ( $i + 1 ) );
}
$result = Analyzer::scan();
$check( ! $result['blocked'] && 1 === $result['paused'] && ! $result['pending'] && 10 === $result['usage']['count'], 'Successful calls separate isolated input rejections' );

// A provider rejecting every batch must not drain the monthly allowance.
delete_option( 'wp_cortex_knowledge_usage' );
delete_option( 'wp_cortex_knowledge_review' );
$GLOBALS['cortex_reject'] = 'all';
for ( $i = 0; $i < 4; ++$i ) {
	wp_clear_scheduled_hook( Analyzer::HOOK );
	do_action( Analyzer::HOOK );
}
$blocked = Analyzer::scan( 'ai' );
$result = Analyzer::scan();
$check( $result['blocked'] && $result['pending'] && 4 === $result['usage']['count'] && 4 === $result['usage']['failed'] && 'blocked' === $blocked->get_error_code() && wp_next_scheduled( Analyzer::HOOK ) > time() + DAY_IN_SECONDS, 'Pause both scheduled and manual calls after three consecutive rejections and a rejected control' );
wp_clear_scheduled_hook( Analyzer::HOOK );
unset( $GLOBALS['cortex_reject'] );
$reset = Analyzer::scan( 'retry' );
$resumed = Analyzer::scan( 'ai' );
$check( ! $reset['blocked'] && ! $reset['error'] && 5 === $reset['pending'] && 5 === $resumed['usage']['count'] && 4 === $resumed['pending'], 'Explicit retry resumes the queue without resetting the monthly budget' );
update_option( 'wp_cortex_knowledge_settings', array( 'schedule' => 'weekly', 'limit' => 6, 'reasoning' => 'medium' ) + $config, false );
$GLOBALS['cortex_reject'] = 'all';
do_action( Analyzer::HOOK );
$result = Analyzer::scan();
$check( ! $result['remaining'] && 6 === $result['usage']['count'] && wp_next_scheduled( Analyzer::HOOK ) > time() + DAY_IN_SECONDS, 'A rejection at the monthly limit does not start another one-minute retry' );
wp_clear_scheduled_hook( Analyzer::HOOK );
unset( $GLOBALS['cortex_reject'] );

// Check that an outage or an exhausted budget cannot consume the control or a visitor attempt.
delete_option( 'wp_cortex_knowledge_usage' );
delete_option( 'wp_cortex_knowledge_review' );
update_option( 'wp_cortex_knowledge_settings', array( 'limit' => 3 ) + $config, false );
$GLOBALS['cortex_reject'] = 'all';
for ( $i = 0; $i < 3; ++$i ) {
	Analyzer::scan( 'ai' );
}
$limited = Analyzer::scan( 'ai' );
$prior = get_option( 'wp_cortex_knowledge_review' )['attempts'];
$check( 3 === $limited['usage']['count'] && ! $limited['remaining'] && 15 === count( $prior ), 'Defer the control when the last rejection used the remaining budget' );
update_option( 'wp_cortex_knowledge_settings', array( 'limit' => 30 ) + $config, false );
unset( $GLOBALS['cortex_reject'] );
$GLOBALS['cortex_unavailable'] = true;
$outage = Analyzer::scan( 'ai' );
unset( $GLOBALS['cortex_unavailable'] );
$check( 'provider' === $outage->get_error_code() && ! Analyzer::scan()['blocked'] && $prior === get_option( 'wp_cortex_knowledge_review' )['attempts'], 'A temporary control outage keeps all real attempts unchanged' );
$control = Analyzer::scan( 'ai' );
$last = end( $GLOBALS['cortex_test_calls'] );
$check( 5 === $control['usage']['count'] && 1 === count( $last ) && 'What color is the sample?' === $last[0]['question'] && $prior === get_option( 'wp_cortex_knowledge_review' )['attempts'], 'Retry only the synthetic case after the provider recovers' );
$GLOBALS['cortex_reject'] = 'all';
for ( $i = 0; $i < 3; ++$i ) {
	Analyzer::scan( 'ai' );
}
$result = Analyzer::scan();
$check( $result['blocked'] && 8 === $result['usage']['count'], 'A successful control alone cannot allow repeated control loops' );
unset( $GLOBALS['cortex_reject'] );
update_option( 'wp_cortex_knowledge_settings', array( 'schedule' => 'weekly', 'limit' => 30 ) + $config, false );
do_action( Analyzer::HOOK );
$continued = Analyzer::scan();
$check( ! $continued['blocked'] && 9 === $continued['usage']['count'] && 3 === $continued['paused'] && 1 === count( get_option( 'wp_cortex_knowledge_review' )['verdicts'] ), 'The next regular tick resumes untried individual cases after a healthy control and a pause' );
wp_clear_scheduled_hook( Analyzer::HOOK );
$store->delete( array( $id ) );
$failure = new \ReflectionMethod( Analyzer::class, 'provider_error' );
foreach ( array( 400, 401, 403, 413, 422, 429 ) as $status ) {
	$error = $failure->invoke( null, new \WP_Error( 'prompt_client_error', 'private', array( 'status' => $status ) ) );
	$check( ( in_array( $status, array( 400, 413, 422 ), true ) ? 'rejected' : 'provider' ) === $error->get_error_code(), 'Classify client response ' . $status );
}
$check( 'rejected' === $failure->invoke( null, new \WP_Error( 'prompt_token_limit_reached', 'private' ) )->get_error_code(), 'Isolate token limit errors' );

// Isolated bad inputs are not proof of a broken provider.
foreach ( array( array( 5, 2, 7 ), array( 25, 3, 11 ), array( 25, 6, 17 ) ) as list( $size, $bad, $calls ) ) {
	delete_option( 'wp_cortex_knowledge_usage' );
	delete_option( 'wp_cortex_knowledge_review' );
	$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
	$store->append( $id, array_slice( $items, 0, $size * 2 ) );
	$GLOBALS['cortex_reject'] = array_column( array_filter( array_slice( $items, 0, $bad * 2 ), static fn( $item ) => 'user' === $item['role'] ), 'text' );
	for ( $i = 0; $i < $calls; ++$i ) {
		Analyzer::scan( 'ai' );
	}
	$result = Analyzer::scan();
	$check( ! $result['blocked'] && ! $result['pending'] && $bad === $result['paused'] && $size - $bad === count( get_option( 'wp_cortex_knowledge_review' )['verdicts'] ) && $calls === $result['usage']['count'], 'Control separates bad items from configuration errors: ' . $bad . ' of ' . $size );
	unset( $GLOBALS['cortex_reject'] );
	$store->delete( array( $id ) );
}

// If every group ends with a bad case, resuming must not rebuild those groups.
delete_option( 'wp_cortex_knowledge_usage' );
delete_option( 'wp_cortex_knowledge_review' );
update_option( 'wp_cortex_knowledge_settings', array( 'schedule' => 'weekly', 'limit' => 50 ) + $config, false );
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$store->append( $id, $items );
$GLOBALS['cortex_reject'] = array();
for ( $i = 4; $i < 25; $i += 5 ) {
	$GLOBALS['cortex_reject'][] = $items[ $i * 2 ]['text'];
}
for ( $i = 0; $i < 31; ++$i ) {
	wp_clear_scheduled_hook( Analyzer::HOOK );
	do_action( Analyzer::HOOK );
}
$result = Analyzer::scan();
$check( ! $result['blocked'] && ! $result['pending'] && 5 === $result['paused'] && 20 === count( get_option( 'wp_cortex_knowledge_review' )['verdicts'] ) && 31 === $result['usage']['count'], 'Cron finishes all twenty valid cases without intervention when every group ends with a rejected input' );
wp_clear_scheduled_hook( Analyzer::HOOK );
unset( $GLOBALS['cortex_reject'] );
$store->delete( array( $id ) );

// A rolling transcript keeps stable user message positions.
delete_option( 'wp_cortex_knowledge_usage' );
delete_option( 'wp_cortex_knowledge_review' );
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$items = array();
for ( $i = 1; $i <= 201; ++$i ) {
	$items[] = array( 'role' => 'user', 'text' => "Price for product $i" );
	$items[] = array( 'role' => 'assistant', 'text' => 'No results.' );
}
$store->append( $id, array_slice( $items, 0, 400 ) );
$prior = ( new \WPCortex\Knowledge\Evidence() )->cases;
$store->append( $id, array_slice( $items, 400 ) );
$current = ( new \WPCortex\Knowledge\Evidence() )->cases;
$check( 199 === count( array_intersect_key( $prior, $current ) ) && 201 === end( $current )['turn'], 'Preserve review keys when the oldest transcript entries expire' );
$store->delete( array( $id ) );

$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$store->append( $id, array_slice( $items, 0, 2 ) );
Analyzer::scan( 'ai' );
$check( ! Analyzer::scan()['findings'], 'Hide an approved reply until challenged' );
$store->append( $id, array( array( 'role' => 'user', 'text' => 'Wrong price!' ), array( 'role' => 'assistant', 'text' => 'Let me check.' ) ) );
$challenged = Analyzer::scan();
$check( in_array( 'challenged', $challenged['findings'][0]['signals'], true ) && 2 === $challenged['pairs'], 'A price dispute reopens the previously approved answer' );
$store->delete( array( $id ) );

// Empty result lists are inexpensive until the administrator opens a specific case.
$evidence = new \WPCortex\Knowledge\Evidence();
$empty = array(
	'kind' => 'turn',
	'local' => 'behavior',
	'question' => 'cortexmissingfixture' . bin2hex( random_bytes( 12 ) ),
	'answer' => 'No results.',
	'signals' => array( 'empty' ),
	'trace' => array(
		'tools' => array( 'search_site' ),
		'queries' => array( array( 'pages' => array(), 'entries' => array() ) ),
		'reads' => array(),
		'pages' => array(),
	),
);
$summary = $evidence->exchange( $empty, true, true );
$detail = $evidence->exchange( $empty, true );
$check( ! isset( $summary['sources'] ) && 'behavior' === $summary['local'] && 'gap' === $detail['local'], 'Defer source checks for empty results until the finding is opened' );

// A failing embedding provider must leave the other queues available.
update_option( Settings::OPTION, array( 'public_chat_log' => true, 'embeddings_enabled' => true ) );
update_option( 'wp_cortex_knowledge_settings', $config + array( 'depth' => 'deep', 'vectors' => true ), false );
add_filter( 'wp_cortex_openai_api_key', static fn() => 'offline' );
foreach ( array( 'tomorrow', 'next week' ) as $timing ) {
	Library::save( Library::ENTRIES, array( 'type' => 'information', 'title' => 'Postage', 'text' => "Parcel delivery starts $timing.", 'active' => true ) );
}
$id = $store->open( bin2hex( random_bytes( 16 ) ), 0 );
$items = array();
for ( $i = 0; $i < 12; ++$i ) {
	$items[] = array( 'role' => 'user', 'text' => "Routine question $i" );
	$items[] = array( 'role' => 'assistant', 'text' => 'Thank you.' );
}
$store->append( $id, $items );
$outage = Analyzer::scan( 'ai' );
$first = Analyzer::scan();
$check( is_wp_error( $outage ) && ! $first['paused'], 'Stop on embedding outages without pausing items' );
$second = Analyzer::scan( 'ai' );
$check( 1 === $first['usage']['vectors'] && 1 === $second['usage']['deep'], 'A failed embedding batch yields to other analysis' );
Analyzer::scan( 'ai' );
$last = Analyzer::scan( 'ai' );
$check( 3 === $last['usage']['deep'] && 1 === $last['usage']['vectors'], 'A successful text batch does not promote unavailable embeddings ahead of pending reviews' );
$check( is_wp_error( Analyzer::scan( 'ai' ) ) && 1 === Analyzer::scan()['pending'], 'Keep the embedding batch queued for recovery' );
