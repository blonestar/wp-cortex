<?php
/**
 * Visitor chat tool: clear_cart.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;

defined( 'ABSPATH' ) || exit;

/**
 * Propose clearing every item only when the shopper explicitly requests an empty cart.
 */
final class ClearCart extends CartTool {

	public function name(): string {
		return 'clear_cart';
	}

	public function label(): string {
		return __( 'Empty cart', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Propose clearing every item only when the shopper explicitly requests an empty cart.';
	}
}
