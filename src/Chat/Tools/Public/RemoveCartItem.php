<?php
/**
 * Visitor chat tool: remove_cart_item.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;

defined( 'ABSPATH' ) || exit;

/**
 * Propose removing one entire line. The shopper can pick the line on the card.
 */
final class RemoveCartItem extends CartTool {

	public function name(): string {
		return 'remove_cart_item';
	}

	public function label(): string {
		return __( 'Remove cart item', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Propose removing one entire line. The shopper can pick the line on the card.';
	}
}
