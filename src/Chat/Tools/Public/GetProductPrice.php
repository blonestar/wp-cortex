<?php
/**
 * Visitor chat tool: get_product_price.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;

defined( 'ABSPATH' ) || exit;

/**
 * Show the current configuration price before shipping.
 */
final class GetProductPrice extends ProductTool {

	public function name(): string {
		return 'get_product_price';
	}

	public function label(): string {
		return __( 'View product price', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Show the current configuration price before shipping.';
	}
}
