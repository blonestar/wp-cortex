<?php
/**
 * Visitor chat tool: set_product_quantity.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;

defined( 'ABSPATH' ) || exit;

/**
 * Set the quantity on the product page without changing the cart.
 */
final class SetProductQuantity extends ProductTool {

	public function name(): string {
		return 'set_product_quantity';
	}

	public function label(): string {
		return __( 'Set product quantity', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Set the quantity on the product page without changing the cart.';
	}
}
