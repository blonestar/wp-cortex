<?php
/**
 * Visitor chat tool: update_cart_quantity.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;

defined( 'ABSPATH' ) || exit;

/**
 * Propose setting one existing line to an absolute quantity. The shopper can pick the line on the card.
 */
final class UpdateCartQuantity extends CartTool {

	public function name(): string {
		return 'update_cart_quantity';
	}

	public function label(): string {
		return __( 'Change cart quantity', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Propose setting one existing line to an absolute quantity. The shopper can pick the line on the card.';
	}
}
