<?php
/**
 * Visitor chat tool: get_cart_totals.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;

defined( 'ABSPATH' ) || exit;

/**
 * Show a live breakdown of discounts, fees, taxes, shipping and total.
 */
final class GetCartTotals extends CartTool {

	public function name(): string {
		return 'get_cart_totals';
	}

	public function label(): string {
		return __( 'View cart totals', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Show a live breakdown of discounts, fees, taxes, shipping and total.';
	}
}
