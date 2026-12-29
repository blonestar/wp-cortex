<?php
/**
 * Browser-only operations on the visitor's WooCommerce cart.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Validate a proposal only. No WooCommerce session belongs to the anonymous chat request.
 */
abstract class CartTool extends PublicTool {

	/** Require a compatible widget as well as the site setting. */
	public function is_available( ToolContext $context ): bool {
		return function_exists( 'WC' ) && Settings::get( 'public_chat_enabled' ) && Settings::get( 'public_chat_cart' ) && null !== $this->visitor( $context )->cart();
	}

	/** Explain the runtime requirement in the tools table. */
	public function availability_note(): string {
		return __( 'Requires Visitor chat > Assistant actions > WooCommerce cart.', 'wp-cortex' );
	}

	/** Shared instruction, deduplicated by ToolRegistry. */
	public function instructions( ToolContext $context ): array {
		return array(
			'For cart requests, handle only the latest message. Past requests are finished, even if canceled. A cart status in history is context only. Never repeat a change or treat history as confirmation.',
			'Use live shipping tools when offered for methods or pickup. Coupon codes and addresses belong in store controls only. For configuration edits open the product first. A split is a single guided edit with separate confirmations.',
			'For a single cart operation, use the corresponding cart tool directly. Its card ends this turn. Never inspect the cart first to prepare a change. For a quantity change or removal, omit the line if uncertain and let the shopper choose on the card. An instruction to leave other items alone is not a second change.',
			'For a question about the total, shipping cost or tax on the current cart, show live cart totals without searching the catalog or changing items. Only propose changes explicitly requested in the latest message. For several changes ask which to do first. Never claim success, invent contents or combine with navigation.',
		);
	}

	/** Build the schema only for arguments this operation accepts. */
	public function parameters( ToolContext $context ): ?array {
		$properties   = array();
		$required     = array();
		$name         = $this->name();
		$targets_line = in_array( $name, array( 'update_cart_quantity', 'remove_cart_item', 'edit_cart_item' ), true );
		if ( 'add_to_cart' === $name ) {
			$properties['post_id'] = array(
				'type'        => 'integer',
				'description' => 'Public product page ID from the current page or search results.',
			);
			$required[] = 'post_id';
		}
		if ( 'edit_cart_item' === $name ) {
			$properties['choices']  = ProductTool::choice_schema();
			$required[]             = 'choices';
			if ( Settings::tool_enabled( 'public', 'set_product_quantity' ) && Settings::tool_enabled( 'public', 'update_cart_quantity' ) ) {
				$properties['quantity'] = array( 'type' => 'integer', 'description' => 'New total quantity of the entire line. Omit to keep the current quantity.' );
			}
			if ( isset( $properties['quantity'] ) && Settings::tool_enabled( 'public', 'add_to_cart' ) ) {
				$properties['split_quantity'] = array( 'type' => 'integer', 'description' => 'Units to move into the new configuration while retaining the rest.' );
			}
		}
		if ( $targets_line ) {
			$properties['option'] = array(
				'type'        => 'string',
				'description' => 'Only for an option explicitly requested in the latest message. Give the short choice label in the language of the request, using the catalog form (e.g. Serbian belih becomes bela). The browser matches it locally. Omit line when using this.',
			);
		}
		if ( $targets_line && $this->visitor( $context )->cart() ) {
			$properties['line'] = array(
				'type'        => 'integer',
				'description' => 'Optional line number from current cart hints. Omit for a picker if missing or ambiguous.',
			);
		}
		if ( in_array( $name, array( 'add_to_cart', 'update_cart_quantity' ), true ) ) {
			$properties['quantity'] = array(
				'type'        => 'integer',
				'description' => 'Positive whole units. For an add supply the increment, for an update the new total.',
			);
			if ( 'add_to_cart' === $name && $this->visitor( $context )->has_product_form() ) {
				if ( Settings::tool_enabled( 'public', 'select_product_options' ) ) {
					$properties['choices'] = ProductTool::choice_schema();
				}
			} else {
				$required[] = 'quantity';
			}
		}

		return $properties ? array( 'type' => 'object', 'properties' => $properties, 'required' => $required ) : null;
	}

	/** Drop all unrecognized input, especially prices, URLs and WooCommerce item keys. */
	public function execute( array $args, ToolContext $context ): array {
		$visitor = $this->visitor( $context );
		$name    = $this->name();
		$action  = array( 'name' => $name );

		if ( ! $this->is_available( $context ) ) {
			return array( 'error' => 'Cart assistance is unavailable.' );
		}
		$configured = 'add_to_cart' === $name && $visitor->has_product_form() && $visitor->post_id() === ( $args['post_id'] ?? null );
		if ( 'add_to_cart' === $name && ! $configured && isset( $args['choices'] ) ) {
			return array( 'error' => 'Configure only the open product.' );
		}
		if ( 'update_cart_quantity' === $name || ( 'add_to_cart' === $name && ( ! $configured || isset( $args['quantity'] ) ) ) ) {
			if ( ! is_int( $args['quantity'] ?? null ) || $args['quantity'] < 1 ) {
				return array( 'error' => 'Use a positive whole quantity. Removal is a separate request.' );
			}
			$action['quantity'] = $args['quantity'];
		}
		if ( 'add_to_cart' === $name ) {
			$id  = $args['post_id'] ?? null;
			$doc = is_int( $id ) ? $visitor->get_public_document( $id ) : null;
			if ( 'product' !== ( $doc['subtype'] ?? '' ) || ! isset( $visitor->seen()[ $id ] ) ) {
				return array( 'error' => 'Find the public product page first.' );
			}
			$action['id'] = $id;
			if ( $configured ) {
				return ProductTool::propose( $visitor, $action, $args );
			}
		}
		$targets_line = in_array( $name, array( 'update_cart_quantity', 'remove_cart_item', 'edit_cart_item' ), true );
		if ( $targets_line && isset( $args['option'] ) ) {
			if ( is_string( $args['option'] ) && preg_match( '/^[\p{L}\p{N}][\p{L}\p{N} -]{0,47}$/uD', $args['option'] ) ) {
				$action['option'] = $args['option'];
			}
		} elseif ( $targets_line && is_int( $args['line'] ?? null ) ) {
			$line = $visitor->cart()[ $args['line'] - 1 ] ?? null;
			if ( $line && Settings::tool_enabled( 'public', 'get_cart' ) && 'product' === ( $visitor->get_public_document( (int) $line['id'] )['subtype'] ?? '' ) ) {
				$action['line'] = $args['line'];
			}
		}
		if ( 'edit_cart_item' === $name ) {
			if ( isset( $args['quantity'] ) && ! Settings::tool_enabled( 'public', 'update_cart_quantity' ) ) {
				return array( 'error' => 'Cart quantity changes are disabled.' );
			}
			if ( isset( $args['split_quantity'] ) ) {
				if ( isset( $args['quantity'] ) || ! is_int( $args['split_quantity'] ) || $args['split_quantity'] < 1
					|| ! Settings::tool_enabled( 'public', 'add_to_cart' ) || ! Settings::tool_enabled( 'public', 'update_cart_quantity' ) ) {
					return array( 'error' => 'Use a supported split with one positive quantity.' );
				}
				$action['split']  = true;
				$args['quantity'] = $args['split_quantity'];
			}
			$action['id']          = $visitor->post_id();
			$action['allow_merge'] = Settings::tool_enabled( 'public', 'add_to_cart' ) && Settings::tool_enabled( 'public', 'remove_cart_item' );
			return ProductTool::propose( $visitor, $action, $args );
		}
		if ( ! $visitor->propose_cart_action( $action ) ) {
			return array( 'error' => 'A cart card is already pending.' );
		}
		return array( 'status' => 'Proposed in the browser. No change has been made.' );
	}
}
