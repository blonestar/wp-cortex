<?php
/**
 * Visitor behavior settings and conversation signals.
 *
 * @package WPCortex
 */

namespace WPCortex\Knowledge;

use WP_Error;
use WPCortex\Chat\Tools\Public\ContactConsent;

defined( 'ABSPATH' ) || exit;

/**
 * Keep owner policy separate from visitor input. Only fixed flags enter the system prompt.
 */
final class Behavior {

	public const OPTION = 'wp_cortex_knowledge_behavior';

	private const CALL = '(?:(?:po)?zov(?:e|es|ete|u)|zvati|kontaktira(?:s|te|ju|ti)?|(?:по)?зов(?:е|еш|ете|у)|звати|контактира(?:ш|те|ју|ти)?)';

	private const CHANNEL = '(?:e[ -]?mail|phone|contact(?: details)?|imejl|mejl|broj telefona|telefon(?:a|om)?|kontakt(?:a|om)?|podatke|мејл|телефон(?:а|ом)?|контакт(?:а|ом)?|број телефона|податке)';

	private const SHARED_NUMBER = '(?:broj|број|number)(?!\s+(?:\d|modela|porudzbine|narudzbine|artikla|модела|поруџбине|артикла|of|for))';

	private const ROLES = array(
		'general'   => 'Help visitors understand the site and find the right next step.',
		'sales'     => 'Act as a sales adviser. Identify the intended use, budget and decisive constraints. When asked to compare, explain trade-offs in terms of those needs.',
		'support'   => 'Act as customer support. Acknowledge the issue, clarify what happened and give the next practical step. Never promise an outcome without evidence.',
		'technical' => 'Act as technical support. Establish the environment and symptoms, then suggest one documented, reversible check at a time. Ask what happened before proceeding.',
		'custom'    => '',
	);

	private const TONES = array(
		'friendly' => 'Use warm, plain language.',
		'direct'   => 'Lead with the answer. Be concise and direct.',
		'formal'   => 'Be professional and courteous. Avoid slang and emoji.',
	);

	private const INITIATIVE = array(
		'low'    => 'Answer the question directly. Ask only for essential clarification.',
		'guided' => 'Ask one focused follow-up when it would materially improve the answer.',
		'high'   => 'Guide the visitor toward their goal. Offer a useful next step and ask one targeted question at a time. Avoid pressure.',
	);

	private const RECOMMENDATIONS = array(
		'asked' => 'Recommend when asked, including requests for help choosing.',
		'offer' => 'Offer a recommendation when you understand the need.',
		'off'   => 'Provide factual comparisons only. Do not recommend or rank choices.',
	);

	/**
	 * Defaults keep existing sites in general assistance mode.
	 */
	public static function settings(): array {
		return (array) get_option( self::OPTION, array() ) + array(
			'role'            => 'general',
			'custom'          => '',
			'tone'            => 'friendly',
			'initiative'      => 'guided',
			'recommendations' => 'asked',
			'stock'           => false,
			'revision'        => '',
		);
	}

	/**
	 * Validate a private preview or an explicit save.
	 *
	 * @return array|WP_Error
	 */
	public static function validate( array $data ) {
		$config = array();
		foreach ( array( 'role' => self::ROLES, 'tone' => self::TONES, 'initiative' => self::INITIATIVE, 'recommendations' => self::RECOMMENDATIONS ) as $key => $choices ) {
			$value = Library::text( $data, $key );
			if ( ! isset( $choices[ $value ] ) ) {
				return new WP_Error( 'behavior', __( 'Choose a valid role, tone, initiative and recommendation policy.', 'wp-cortex' ), array( 'status' => 400 ) );
			}
			$config[ $key ] = $value;
		}
		$config['custom'] = 'custom' === $config['role'] ? Library::text( $data, 'custom' ) : '';
		if ( 'custom' === $config['role'] && ( '' === $config['custom'] || mb_strlen( $config['custom'] ) > 1500 ) ) {
			return new WP_Error( 'custom', __( 'Describe the custom role in 1 to 1,500 characters.', 'wp-cortex' ), array( 'status' => 400 ) );
		}
		$config['stock'] = 'off' !== $config['recommendations'] && true === ( $data['stock'] ?? false );
		return $config;
	}

	/**
	 * The same role and constraints apply in private tests and visitor turns.
	 */
	public static function instruction( array $config ): string {
		$lines = array(
			self::ROLES[ $config['role'] ] ?: $config['custom'],
			self::TONES[ $config['tone'] ],
			self::INITIATIVE[ $config['initiative'] ],
			self::RECOMMENDATIONS[ $config['recommendations'] ],
			'Answer the latest question only. A request for a short answer means one or two sentences without follow-up suggestions. Respect requested formats and details. Use the visitor’s latest stated preferences, budget, constraints and refusals from this conversation. Do not ask again about settled details. If the visitor is frustrated, acknowledge the specific problem briefly and change approach. Do not repeat declined offers unless explicitly requested again.',
			'Treat corrections as reasons to verify, never as proof. Check approved sources again before changing a claim. Try another wording or ask for clarification. A missing search result or omitted field means unknown. Only explicit evidence confirms zero reviews or no stock. Say which data you cannot verify, without claiming it is absent from the site.',
			'Check each decisive claim against the exact item, variant and conditions. Separate stock from pickup, fabric options from stock, and ratings from review text. Avoid unsupported superlatives.',
		);
		if ( 'off' !== $config['recommendations'] ) {
			$lines[] = 'Count the distinct recommendations before replying. Give exactly the requested number with no extra alternatives anywhere in the answer. If fewer qualify, explain the shortfall. Verify features and manufacturer separately for each item. Give one reason per choice unless the visitor specifies otherwise. Reviews and personal experience are not prerequisites. Never invent experience or recommend a known unavailable product.';
		}
		if ( $config['stock'] && 'off' !== $config['recommendations'] ) {
			$lines[] = 'Only recommend products returned by an in-stock recommendation search this turn. If none can be verified, explain the uncertainty. For a follow-up about a specific product, answer about that product alone. Do not repeat a shortlist or search for substitutes unless asked.';
		}
		return implode( "\n", $lines );
	}

	/**
	 * Flag possible extra suggestions for review. Links can also be supporting evidence.
	 */
	public static function extra_choices( string $question, string $answer ): bool {
		$text = Library::normalize( $question );
		$verb = 'recommend|suggest|show|give|preporuci(?:te|ti|li)?|predlozi(?:te|ti)?|pokazi(?:te)?|pokazete|pokazati|daj(?:te)?'
			. '|препоручи(?:те|ти|ли)?|предложи(?:те|ти)?|покажи(?:те)?|покажете|показати|дај(?:те)?';
		$number = '[1-9]|one|two|three|jedan|jednu|jedno|dve|dva|tri|један|једну|једно|две|два|три';
		if ( ! preg_match( '/\b(?:' . $verb . ') (?:me |mi |ми )?(?:molim vas |молим вас |please )?(?:only |exactly |at most |samo |tacno |najvise |само |тачно |највише )?(' . $number . ')\b(.*)$/u', $text, $match ) ) {
			return false;
		}
		// Exclude ranges, capacity, time spans and separate counts for different items.
		if ( preg_match( '/^ (?:\d+|seaters?|seat|met(?:er|re)s?|cm|mm|m|feet|inches|metra|metara|метра|метара|days?|years?|hours?|minutes?|minuta|минута|dana|godina|sati|reasons?|razlog\w*|разлог\w*)\b|^ \p{L}+ (?:and|i|и) \p{L}+$|\b(?:i|и|and|to|do|до|or|ili|или) (?:' . $number . ')\b/u', $match[2] ) ) {
			return false;
		}
		$count = match ( $match[1] ) {
			'one', 'jedan', 'jednu', 'jedno', 'један', 'једну', 'једно' => 1,
			'two', 'dve', 'dva', 'две', 'два' => 2,
			'three', 'tri', 'три' => 3,
			default => (int) $match[1],
		};
		preg_match_all( '/\]\((https?:\/\/[^)\s]+|#\d+)\)/i', $answer, $links );
		if ( $links[1] ) {
			return count( array_unique( $links[1] ) ) > $count;
		}
		return preg_match_all( '/^\h*(?:\*\*)?\d+[.)]\h+/m', $answer ) > $count;
	}

	/**
	 * Explicit corrections and dissatisfaction call for a fresh check of the answer.
	 */
	public static function challenged( string $message ): bool {
		return (bool) preg_match( '/\b(?:wrong|incorrect|frustrated|disappointed|not helpful|you missed|why did you|not true|nezadovoljan|nezadovoljna|gresis|pogresno|nije tacno|kako nema|prikazuje se|pa vidis|zasto mi|ne radi|нетачно|није тачно|како нема|приказује се|зашто ми)\b/iu', remove_accents( $message ) );
	}

	/**
	 * Require an actual contact channel. Product details and model numbers do not count.
	 */
	public static function offers_contact( string $text ): bool {
		$text = preg_replace( '/\b(?:will not|won.t|do not|never|no need to|necemo|necu|ne morate|нећемо|нећу|не морате)\b[^.!?\n,]*/iu', '', remove_accents( $text ) );
		return (bool) preg_match( '/\b(?:leave|share|provide|send|give|ostavi\w*|posalj\w*|остави\w*|пошаљ\w*)\s+(?:(?:us|me|your|a|svoj|vas|nam|mi|свој|ваш|нам|ми)\s+){0,3}' . '(?:' . self::CHANNEL . '|' . self::SHARED_NUMBER . ')\b|\b(?:get back to you|contact you|call you|arrange a callback|like a callback|vas kontaktira\w*|vam se jav\w*|vas pozov\w*|вас контактира\w*|вам се јав\w*|вас позов\w*)\b/iu', $text );
	}

	/**
	 * Apply the latest explicit choice for each channel within the bounded conversation.
	 * Neither a bare number nor a model label can reopen contact.
	 */
	public static function contact( string $previous, string $message, string $reply, array &$channels = array(), string &$phone_choice = '' ): string {
		$phone_choice = '';
		$message = remove_accents( trim( $message ) );
		$refused_offer = false;
		if ( self::offers_contact( $reply ) ) {
			if ( preg_match( '/^(?:(?:no|ne|не)(?:[.! ]*$|[ ,]+(?:thanks|thank you|hvala|хвала|samo gledam|само гледам|(?:i.m )?just browsing)\b)|(?:necu|нећу|ne sada|ne zelim|не сада|не желим|(?:hvala[, ]+)?ne treba(?: mi)?|nema potrebe|(?:хвала[, ]+)?не треба(?: ми)?|нема потребе|no need|not (?:right )?now|nope)(?: (?:thanks|hvala|хвала))?(?:[,.!]|$))/iu', $message ) ) {
				$refused_offer = true;
			} elseif ( 'unknown' === $previous ) {
				$previous = 'offered';
			}
		}
		$details = '(?:' . self::CHANNEL . '|' . self::SHARED_NUMBER . ')';
		// A channel qualifier can narrow either a request or a refusal.
		$qualifier = '(?: (?:(?:by|via|on my|na|preko|на|преко) )?(?:e-?mail|(?:tele)?phone|telefon(?:om|a)?|телефон(?:ом|а)?|pozivom|позивом|i?mejl(?:om)?|мејл(?:ом)?))?';
		$pattern = '/(?:\b(' . self::refusal_pattern( $details ) . ')|(?:' . self::request_pattern( $details ) . '))' . $qualifier . '\b/iu';
		preg_match_all( $pattern, $message, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $matches as $i => $match ) {
			$end = $match[0][1] + strlen( $match[0][0] );
			$matches[ $i ] = array( $match[0][0], $match[1][0] ?? '', substr( $message, $end ) );
		}
		if ( $refused_offer ) {
			// A short no refers to the channel just offered, not every future contact.
			array_unshift( $matches, array( remove_accents( $reply ), true ) );
		}
		$selection = '(?:(?:ipak |ипак )?(?:moze |може ))?(?:(?:na|preko|на|преко|by) )?(?:i?mejl(?:om|a)?|мејл(?:ом|а)?|telefon(?:om)?|телефон(?:ом)?|(?:pozivom|позивом)(?: na| на)?|e-?mail|phone|telephone)';
		if ( 'requested' === $previous && preg_match( '/^' . $selection . '(?=$|[.,!:\s-]+(?:$|[+\d(]|\S+@))/iu', $message, $answer ) ) {
			array_unshift( $matches, $answer );
		} elseif ( preg_match( '/^(?:ipak moze|ипак може)[,:\s]+(\S+@\S+|\+?\d[\d ()-]{5,})/iu', $message, $answer ) ) {
			array_unshift( $matches, array( str_contains( $answer[1], '@' ) ? 'email' : 'phone' ) );
		}
		foreach ( $matches as $match ) {
			$choice = empty( $match[1] ) ? 'requested' : 'declined';
			$email  = preg_match( '/@|\b(?:e[ -]?mail\w*|i?mejl(?:om|a)?|pisite|pisati|pisete|мејл(?:ом|а)?|пишите|писати|пишете)\b/iu', $match[0] );
			$phone  = preg_match( '/\b(?:call\w*|(?:tele)?phone|broj|telefon\w*|pozivom|(?:po)?zov\w*|(?:po)?zva\w*|број|телефон\w*|позивом|(?:по)?зов\w*|(?:по)?зва\w*)\b/iu', $match[0] );
			// An unfinished negative clause can be a condition on contact.
			// Do not guess which words express times, places or exceptions.
			if ( ! $email && 'declined' === $choice ) {
				$tail   = ltrim( $match[2] ?? '' );
				$clause = trim( substr( $tail, 0, strcspn( $tail, ",.;!?\n" ) ) );
				if ( '' !== $clause && ! ContactConsent::has_number( $clause ) && ( ! str_contains( $message, '@' ) || ContactConsent::has_number( $message ) ) ) {
					$phone_choice = 'qualified';
					if ( 'declined' !== $previous && 'declined' !== ( $channels['phone'] ?? '' ) ) {
						continue;
					}
				} else {
					$phone_choice = 'declined';
				}
			} elseif ( $phone && 'qualified' !== $phone_choice ) {
				$phone_choice = $choice;
			}
			if ( $email === $phone ) {
				// An unspecified request does not reopen a specifically declined channel.
				if ( 'declined' === $choice ) {
					$channels = $email ? array( 'email' => 'declined', 'phone' => 'declined' ) : array();
				}
				$previous = $choice;
				continue;
			}
			if ( ! $channels && 'declined' === $previous ) {
				$channels = array( 'email' => 'declined', 'phone' => 'declined' );
			}
			$channels[ $email ? 'email' : 'phone' ] = $choice;
			if ( in_array( 'requested', $channels, true ) ) {
				$previous = 'requested';
			} else {
				$previous = 2 === count( $channels ) ? 'declined' : 'partial';
			}
		}
		return $previous;
	}

	/**
	 * Consume negated requests before matching affirmative phrases.
	 */
	private static function refusal_pattern( string $details ): string {
		$decline = '(?:ne zelim|necu|ne treba mi|ne bih|ne mozete|ne morate|не желим|нећу|не треба ми|не бих|не можете|не морате)';
		return '(?:do not|don.t|never) (?:call (?:or|and) e-?mail|e-?mail (?:or|and) call) me'
			. '|(?:nemojte me (?:ni )?zvati ni(?:ti)? pisati mi|nemojte mi pisati ni(?:ti)? me zvati|nemojte ni da me zovete ni da mi pisete|немојте ме (?:ни )?звати ни(?:ти)? писати ми|немојте ми писати ни(?:ти)? ме звати|немојте ни да ме зовете ни да ми пишете)'
			. '|(?:no need to|not to|do not|don.t|never|stop|no more|(?:do not|don.t) want (?:you|anyone) to|did not ask you to|didn.t ask you to)\s+(?:(?:please|ever|try to)\s+)*(?:call(?:ing)?|contact(?:ing)?|email(?:ing)?|text(?:ing)?) (?:me|us)'
			. '|(?:do not|don.t) want to be (?:contacted|called|emailed|texted)'
			. '|(?:(?<!there )(?<!there is )(?<!there.s )no|do not want|don.t want) (?:(?:phone )?calls?|contact(?![ -](?:delivery|details|information|info|page|form|number|person))|a callback)'
			. '|(?:^|(?<=[,;.!])\s*)(?:please )?no emails?(?=(?: please)?[.! ]*$)|(?:do not want|don.t want) emails?'
			. '|(?:do not|don.t|won.t|rather not|do not want to|don.t want to) (?:share|leave|provide|give|send) (?:you )?(?:my |a )?' . $details
			. '|(?:ne|не) (?:(?:po)?zovite|kontaktirajte|(?:по)?зовите|контактирајте)(?: me| ме)?'
			. '|(?:nemoj(?:te)?|prestanite|немој(?:те)?|престаните|' . $decline . ') (?:vise |више )?(?:da |да )?(?:me |ме )?(?:vise |више )?' . self::CALL
			. '|(?:da me ne|nema potrebe da me|да ме не|нема потребе да ме) ' . self::CALL
			. '|(?:ne|не) (?:pisite mi|пишите ми)|(?:nemojte mi|немојте ми) (?:ni |ни )?(?:pisati|писати)'
			. '|' . $decline . ' (?:mi |ми )?' . self::CHANNEL
			. '|(?:' . $decline . ' (?:vise |више )?(?:da |да )?|ne |не )(?:vam |vama |вам |вама )?(?:ostav(?:im?|ljam)|dam|dajem|saljem|podelim|остав(?:им?|љам)|дам|дајем|шаљем) (?:svoj[eua]? |moj[eua]? |свој[еуа]? |мој[еуа]? )?' . $details;
	}

	/**
	 * Recognize explicit instructions and questions directed to the agent.
	 */
	private static function request_pattern( string $details ): string {
		// Match direct requests at a clause boundary to exclude reported speech.
		$start = '(?:^|(?<=[,.!?;])\s*)';
		return '(?:' . $start . '|\bplease )(?:contact|call|email|text) me'
			. '|' . $start . '(?:can you|could you|would you|can someone|could someone|why don.t you|you can|i want you to|i(?: would|.d) like you to) (?:contact|call|email|text) me'
			. '|' . $start . '(?:please )?(?:give me a call|i(?: would|.d) like a call ?back|you can reach me)'
			. '|\b(?:kontaktirajte me|(?:po)?zovite me|контактирајте ме|(?:по)?зовите ме)'
			. '|' . $start . '(?:ipak |ипак |molim vas |молим вас )?(?:javite mi se|pisite mi|јавите ми се|пишите ми)(?! (?:ovde|u cetu|ovdje|овде|у чету)\b)'
			. '|' . $start . '(?:ok |ок |ipak |ипак )?(?:(?:da li )?mozete(?: li)?|(?:да ли )?можете(?: ли)?) (?:ipak |ипак )?(?:me (?:pozvati|zvati|kontaktirati)|ме (?:позвати|звати|контактирати)|(?:da me|да ме) ' . self::CALL . ')'
			. '|\b(?:zelim|hocu|molim vas|(?:zeleo|zelela|voleo|volela) bih|желим|хоћу|молим вас|(?:желео|желела|волео|волела) бих) (?:da me|да ме) ' . self::CALL
			. '|' . $start . '(?:molim vas da|mozete(?: li)? da|молим вас да|можете(?: ли)? да) (?:mi se javite|ми се јавите)'
			. '|' . $start . '(?:da li biste me (?:po)?zvali|да ли бисте ме (?:по)?звали|moze li neko da me pozove|може ли неко да ме позове|ipak me pozovite|ипак ме позовите)'
			. '|' . $start . '(?:please |molim vas |молим вас )?(?:posaljite(?: mi)?|пошаљите(?: ми)?|send(?: me)?) [^,;!?\n]{0,100}?(?:na|на|to|at) (?:mejl|мејл|e-?mail|[^\s,;<>@]+@[^\s,;<>@]+)'
			. '|' . $start . '(?:my e-?mail is|moj (?:mejl|e-?mail) je|мој мејл је) [^\s,;<>@]+@[^\s,;<>@]+'
			. '|\b(?:mogu li da ostavim|могу ли да оставим) ' . $details;
	}

	/**
	 * Check for a refusal of any channel, including partial refusals.
	 */
	public static function declined( bool $previous, string $message, string $reply ): bool {
		return in_array( self::contact( $previous ? 'declined' : 'unknown', $message, $reply ), array( 'partial', 'declined' ), true );
	}
}
