<?php
/**
 * Current product form operations for visitor chat.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;
use WPCortex\Indexing\FieldPolicy;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One browser proposal, scoped to the public product the visitor is viewing.
 */
abstract class ProductTool extends PublicTool {

	/** Require a compatible widget and a public product. */
	public function is_available( ToolContext $context ): bool {
		return Settings::get( 'public_chat_enabled' ) && $this->visitor( $context )->has_product_form();
	}

	/** Explain the page requirement in the catalog. */
	public function availability_note(): string {
		return __( 'Requires product configuration on a public product page.', 'wp-cortex' );
	}

	/** Shared instruction for the active product. */
	public function instructions( ToolContext $context ): array {
		$lines = array(
			'For the open product use exactly one available form operation. It ends the turn. The result appears in the browser only. Never call a read or search tool first to prepare a selection. Never claim success or guess a selection. For a different product, offer to open its page first.',
		);
		if ( Settings::tool_enabled( 'public', 'select_product_options' ) ) {
			$lines[] = 'When asked to select or configure, pass all the requested labels and optional quantity directly to select_product_options, even if you have never seen the choices. The page resolves the labels, including dependent choices.';
			if ( Settings::tool_enabled( 'public', 'add_to_cart' ) ) {
				$lines[1] .= ' When asked to also add, call only add_to_cart with those choices. For an already configured product omit choices and omit quantity unless the visitor specifies a new quantity. Distinguish page quantity from cart quantity.';
			}
		}
		return $lines;
	}

	/** Labels only. Native names, values and prices stay in the browser. */
	public static function choice_schema(): array {
		return array(
			'type'        => 'array',
			'items'       => array( 'type' => 'string' ),
			'description' => 'One string per control. Put the material name before the color. Omit generic nouns like fabric, cloth or štof and their inflected forms. For example, for the Serbian request "dve stolice u plavom štofu Milano" use ["Milano","plava"] and quantity 2. Use a swatch code when supplied, otherwise a short label in the original language. For checkboxes give the complete desired selection. Never guess a code.',
		);
	}

	/** Each read has no arguments except the optional group filter. */
	public function parameters( ToolContext $context ): ?array {
		$name       = $this->name();
		$properties = array();
		$required   = array();
		if ( 'get_product_options' === $name ) {
			$properties['group'] = array( 'type' => 'string', 'description' => 'Optional visible group label.' );
		} elseif ( 'select_product_options' === $name || 'set_product_quantity' === $name ) {
			if ( 'select_product_options' === $name ) {
				$properties['choices'] = self::choice_schema();
				$required[]            = 'choices';
			} else {
				$required[] = 'quantity';
			}
			if ( 'set_product_quantity' === $name || Settings::tool_enabled( 'public', 'set_product_quantity' ) ) {
				$properties['quantity'] = array( 'type' => 'integer', 'description' => 'Desired whole quantity on the page.' );
			}
		}
		return $properties ? array( 'type' => 'object', 'properties' => $properties, 'required' => $required ) : null;
	}

	/** Validate the operation before reserving the browser card. */
	public function execute( array $args, ToolContext $context ): array {
		$visitor = $this->visitor( $context );
		if ( ! $this->is_available( $context ) ) {
			return array( 'error' => 'Open a public product page first.' );
		}
		return self::propose( $visitor, array( 'name' => $this->name(), 'id' => $visitor->post_id() ), $args );
	}

	/**
	 * Share field checks with configured additions. Never pass arbitrary arguments through.
	 *
	 * @param PublicContext $visitor Current turn.
	 * @param array         $action Validated target.
	 * @param array         $args   Model input.
	 */
	public static function propose( PublicContext $visitor, array $action, array $args ): array {
		$name   = $action['name'];
		$add    = 'add_to_cart' === $name;
		$select = in_array( $name, array( 'select_product_options', 'edit_cart_item' ), true );
		if ( $select || ( $add && isset( $args['choices'] ) ) ) {
			$choices = $args['choices'] ?? null;
			if ( ! Settings::tool_enabled( 'public', 'select_product_options' ) || ! is_array( $choices ) || ! $choices || count( $choices ) > 12 ) {
				return array( 'error' => 'Use up to twelve explicit choices on the open form.' );
			}
			foreach ( $choices as $label ) {
				if ( ! self::valid_label( $label ) ) {
					return array( 'error' => 'Use short option labels.' );
				}
			}
			$action['choices'] = array_values( $choices );
		}
		if ( 'get_product_options' === $name && self::valid_label( $args['group'] ?? null ) ) {
			$action['group'] = $args['group'];
		}
		if ( 'set_product_quantity' === $name || ( $select && isset( $args['quantity'] ) ) ) {
			if ( ! Settings::tool_enabled( 'public', 'set_product_quantity' ) || ! is_int( $args['quantity'] ?? null ) || $args['quantity'] < 1 ) {
				return array( 'error' => 'Use a positive whole quantity when page quantity changes are enabled.' );
			}
			$action['quantity'] = $args['quantity'];
		}
		$policy         = FieldPolicy::from_settings();
		$action['form'] = array(
			'variations' => $policy->allows( 'public', 'woocommerce:variations', false ),
			'extras'     => $policy->allows( 'public', 'themecomplete:options', false ),
			'quantity'   => Settings::tool_enabled( 'public', 'set_product_quantity' ),
			'confirm'    => (bool) Settings::get( 'public_chat_product_confirm' ),
		);
		if ( ! $visitor->propose_cart_action( $action ) ) {
			return array( 'error' => 'A shopping card is already pending.' );
		}
		return array( 'status' => 'The browser will check the live form.' );
	}

	/**
	 * Accept only short single-line labels.
	 *
	 * @param mixed $label Input label.
	 */
	private static function valid_label( $label ): bool {
		return is_string( $label ) && '' !== trim( $label ) && mb_strlen( $label ) <= 100 && ! preg_match( '/[<>\x00-\x1F]/', $label );
	}
}
