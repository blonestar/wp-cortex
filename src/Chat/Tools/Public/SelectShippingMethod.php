<?php
/**
 * Visitor chat tool: select_shipping_method.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Let the shopper choose delivery or pickup from live rates and confirm a method for one package. Do not ask for an address.
 */
final class SelectShippingMethod extends CartTool {

	/** Require the matching store feature and widget support. */
	public function is_available( ToolContext $context ): bool {
		return parent::is_available( $context ) && $this->visitor( $context )->advanced_cart() && Settings::get( 'public_chat_shipping' ) && wc_shipping_enabled();
	}

	/** Keep explicit selection requests on the interactive card. */
	public function instructions( ToolContext $context ): array {
		return array_merge(
			parent::instructions( $context ),
			array( 'When the shopper asks to choose or switch to delivery or pickup, call select_shipping_method directly, even if you have never seen the rates. The shopper picks the requested method on that card. Use get_shipping_methods only for questions about available methods.' )
		);
	}

	public function name(): string {
		return 'select_shipping_method';
	}

	public function label(): string {
		return __( 'Choose shipping method', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Let the shopper choose delivery or pickup from live rates and confirm a method for one package. Do not ask for an address.';
	}
}
