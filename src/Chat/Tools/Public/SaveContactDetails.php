<?php
/**
 * Visitor chat tool: save_contact_details.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;
use WPCortex\Chat\VisitorChatStore;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Saves the contact details the visitor gives to their own stored conversation.
 * Offered while public_chat_contact is on and the conversation is stored.
 */
final class SaveContactDetails extends PublicTool {

	public function name(): string {
		return 'save_contact_details';
	}

	public function label(): string {
		return __( 'Save contact details', 'wp-cortex' );
	}

	/**
	 * Offered when contact details are on and the conversation is stored.
	 *
	 * @param ToolContext $context Turn context.
	 */
	public function is_available( ToolContext $context ): bool {
		return $this->visitor( $context )->chat_id() > 0 && (bool) Settings::get( 'public_chat_contact' );
	}

	/**
	 * What else decides whether the tool is offered.
	 */
	public function availability_note(): string {
		return __( 'Needs Visitor chat > Assistant actions > Collect contact details and the conversation log.', 'wp-cortex' );
	}

	/**
	 * Description for the model.
	 *
	 * @param ToolContext $context Turn context.
	 */
	public function description( ToolContext $context ): string {
		return 'Saves the contact details a visitor gives about themselves, so the site team can get back to them. Call it once with the details the visitor has just offered for contact. Calling it again adds or updates details, so call it each time the visitor adds or corrects something.';
	}

	/**
	 * Arguments.
	 *
	 * @param ToolContext $context Turn context.
	 * @return array<string, mixed>
	 */
	public function parameters( ToolContext $context ): ?array {
		$string = array( 'type' => 'string' );

		return array(
			'type'       => 'object',
			'properties' => array(
				'first_name' => array_merge( $string, array( 'description' => 'First name.' ) ),
				'last_name'  => array_merge( $string, array( 'description' => 'Last name.' ) ),
				'email'      => array_merge( $string, array( 'description' => 'Email address in its standard form, for example ana@example.com.' ) ),
				'phone'      => array_merge( $string, array( 'description' => 'Phone number.' ) ),
				'address'    => array_merge( $string, array( 'description' => 'Postal address, only if the visitor gave it.' ) ),
				'company'    => array_merge( $string, array( 'description' => 'Company or organization, only if the visitor gave it.' ) ),
				'website'    => array_merge( $string, array( 'description' => 'One or more website URLs, one per line, as the visitor gave them (for example www.example.com); only if the visitor gave them.' ) ),
				'request'    => array_merge( $string, array( 'description' => 'Short summary of what the visitor wants the team to get back to them about, in the visitor\'s language. Only what the visitor said in this conversation; leave it out when the visitor only asked to be contacted, never write a generic one.' ) ),
			),
		);
	}

	/**
	 * System instruction lines.
	 *
	 * @param ToolContext $context Turn context.
	 * @return string[]
	 */
	public function instructions( ToolContext $context ): array {
		return array( 'Contact details: when the visitor clearly supplies their own name, email address, phone number, website URL(s), postal address or company as contact details, call save_contact_details with those details. A number alone is not consent to contact. Never save a model or order number as a phone number. A request to track an order is not a request for contact. Never record an order identifier. For clearly supplied contact details, do not ask the visitor to confirm them first. Write an email address in its standard form (for example "ana at example dot com" as ana@example.com). After saving a name alone, do not mention it: greet the visitor by name and carry on; a name alone is not a request to be contacted, so do not ask for other details because of it. Send all newly supplied channels together in one call. For an existing inquiry, first save any added quantity, budget, delivery date or other requirement in the updated request, even if you can also recommend products. Submit only changed fields, unless the visitor confirms previously unsaved details. Never submit examples, quoted or third-party details, or repeat a rejected call. When a visitor declines one channel but supplies another, submit only the one offered. A restricted time for calls is not a refusal. The verifier saves timing conditions with the number. Include only the topic in request. For any later change to calling hours, including a preferred time or permission to call anytime, call save_contact_details with the timing and any NEW topic as request. Leave out any old topic. Keep phone numbers and email addresses out of all other fields. Confirm only details that the tool actually saved. If verification fails, follow the tool response and never claim a save. If the visitor wants to be contacted, asks for an offer or a quote, wants to send an inquiry, or the content cannot answer their question, you may offer to take their contact details so the team can get back to them; ask for a first and/or last name and an email address or phone number, and only if relevant a website, postal address or company, a few items at a time, and do not ask again for an item the visitor skipped. Also save a short summary of what the visitor needs as the request: as soon as the visitor wants to be contacted and the conversation shows what about (for example a service they are interested in, a question the content could not answer, or an offer they asked about), call save_contact_details with the request right away, even before any other details, and do not ask them again what it is about; if it is still unknown once an email address or phone number is saved, ask once, briefly, what they would like the team to get back to them about, and save their answer. The request must say what the visitor needs (a topic, service, question or offer); wanting to be contacted is not a request in itself, so never write one like "wants to be contacted" and never invent one. If the visitor corrects a detail, save the corrected value. Never ask for sensitive data (passwords, payment cards, ID numbers, health data). Do not push the visitor to leave details.' );
	}

	/**
	 * Saves the details to the visitor's own conversation.
	 *
	 * @param array       $args    Arguments: contact fields.
	 * @param ToolContext $context Turn context.
	 * @return array<string, mixed>
	 */
	public function execute( array $args, ToolContext $context ) {
		$visitor = $this->visitor( $context );

		if ( isset( $args['email'] ) && is_string( $args['email'] ) ) {
			$args['email'] = self::normalize_email( $args['email'] );
		}

		$contact = VisitorChatStore::sanitize_contact( $args );

		if ( '' !== trim( (string) ( $args['email'] ?? '' ) ) && ! isset( $contact['email'] ) ) {
			return array( 'error' => 'The email address is not valid. Ask the visitor to check it.' );
		}

		if ( '' !== trim( (string) ( $args['website'] ?? '' ) ) && ! isset( $contact['website'] ) ) {
			return array( 'error' => 'The website URL is not valid. Ask the visitor to check it.' );
		}

		if ( ! $contact ) {
			return array( 'error' => 'Provide at least one valid detail from the visitor.' );
		}

		$edit = $visitor->consent?->timing( $contact['request'] ?? '' );
		$restriction = null;
		if ( $edit && ( isset( $contact['request'] ) || isset( $contact['phone'] ) ) ) {
			$restriction = $edit['restriction'];
			if ( '' === $edit['topic'] ) {
				unset( $contact['request'] );
			} elseif ( str_contains( $contact['request'] ?? '', $edit['topic'] ) ) {
				$contact['request'] = $edit['topic'];
			}
		} elseif ( isset( $contact['phone'] ) ) {
			$restriction = $visitor->consent?->restriction( $contact['request'] ?? '' ) ?: null;
		}
		$saved = ( new VisitorChatStore() )->save_contact( $visitor->chat_id(), $contact, $restriction );

		if ( null === $saved ) {
			return array( 'error' => 'The details could not be saved.' );
		}

		$visitor->set_item(
			'contact',
			array(
				'role' => 'notice',
				'text' => __( 'Contact details saved.', 'wp-cortex' ),
			)
		);

		// A withheld channel must not prompt another collection attempt.
		$reachable = VisitorChatStore::can_be_reached( $saved );
		$saved     = $visitor->allowed_contact_fields( $saved, true );
		$result = array(
			'saved'   => true,
			'contact' => $saved,
			'note'    => 'Say only that you recorded the details. Stop there unless next_step asks for a question. Never predict or promise what the team will or will not do. Mention only saved channels. Omit any declined channels entirely.',
		);

		if ( null !== $restriction && ! isset( $contact['phone'] ) ) {
			// The store only applies this edit to an existing number. Its value
			// stays hidden from the assistant during a timing-only update.
			unset( $result['contact']['phone'] );
			$result['note'] = 'The timing instruction was recorded for the existing phone. Confirm only the updated timing and stop. Do not ask for the number again.';
		} elseif ( ! $reachable ) {
			if ( isset( $saved['request'] ) && 'partial' !== $visitor->state['contact'] ) {
				$result['next_step'] = 'There is no way to reach the visitor yet. Ask only for the missing details for the requested channel. Never ask about a declined channel.';
			}
		} elseif ( ! isset( $saved['request'] ) ) {
			$result['next_step'] = 'The request is still unknown. Unless the visitor already declined to say, ask briefly what they would like the team to get back to them about, then save it with save_contact_details.';
		}

		return $result;
	}

	/**
	 * Turns a spelled-out email address ("ana at example dot com") into its standard form.
	 *
	 * @param string $email Email address as given.
	 * @return string The address unchanged when it is already valid or cannot be repaired.
	 */
	public static function normalize_email( string $email ): string {
		$email = trim( $email );

		if ( '' === $email || is_email( $email ) ) {
			return $email;
		}

		$fixed = preg_replace(
			array( '/\s*[\[(]?\s*\bat\b\s*[\])]?\s*/i', '/\s*[\[(]?\s*\bdot\b\s*[\])]?\s*/i', '/\s+/' ),
			array( '@', '.', '' ),
			$email
		);

		return is_string( $fixed ) && is_email( $fixed ) ? $fixed : $email;
	}
}
