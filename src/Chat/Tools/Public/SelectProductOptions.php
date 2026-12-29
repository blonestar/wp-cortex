<?php
/**
 * Visitor chat tool: select_product_options.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;

defined( 'ABSPATH' ) || exit;

/**
 * Select choices on the product page without adding to the cart.
 */
final class SelectProductOptions extends ProductTool {

	public function name(): string {
		return 'select_product_options';
	}

	public function label(): string {
		return __( 'Select product options', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Select choices on the product page without adding to the cart.';
	}
}
