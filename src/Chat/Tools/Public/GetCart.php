<?php
/**
 * Visitor chat tool: get_cart.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;

defined( 'ABSPATH' ) || exit;

/**
 * Show the current cart with options, quantities and totals in the browser.
 */
final class GetCart extends CartTool {

	public function name(): string {
		return 'get_cart';
	}

	public function label(): string {
		return __( 'View cart', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Only for viewing cart contents. Displays items in the browser and ends the turn. Cannot look up items for other tools.';
	}
}
