<?php
/**
 * Visitor chat tool: check_availability.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;

defined( 'ABSPATH' ) || exit;

/**
 * Check availability of the current configuration on the product page.
 */
final class CheckAvailability extends ProductTool {

	public function name(): string {
		return 'check_availability';
	}

	public function label(): string {
		return __( 'Check availability', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Check availability of the current configuration on the product page.';
	}
}
