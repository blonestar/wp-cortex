<?php
/**
 * Visitor chat tool: get_shipping_methods.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Display the available rates and selected method for each current shipping package. Do not ask for addresses.
 */
final class GetShippingMethods extends CartTool {

	/** Require the matching store feature and widget support. */
	public function is_available( ToolContext $context ): bool {
		return parent::is_available( $context ) && $this->visitor( $context )->advanced_cart() && Settings::get( 'public_chat_shipping' ) && wc_shipping_enabled();
	}

	public function name(): string {
		return 'get_shipping_methods';
	}

	public function label(): string {
		return __( 'View shipping methods', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Display the available rates and selected method for each current shipping package. Do not ask for addresses.';
	}
}
