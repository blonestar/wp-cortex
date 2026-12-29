<?php
/**
 * Visitor chat tool: get_product_options.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;

defined( 'ABSPATH' ) || exit;

/**
 * Show available choices and the current selection on the open product page.
 */
final class GetProductOptions extends ProductTool {

	public function name(): string {
		return 'get_product_options';
	}

	public function label(): string {
		return __( 'View product options', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Only when asked to list choices or show the current selection. Ends the turn without selecting or returning any options to you.';
	}
}
