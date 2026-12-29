<?php
/**
 * Visitor chat tool: remove_coupon.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Let the shopper pick an applied coupon in the browser and confirm its removal.
 */
final class RemoveCoupon extends CartTool {

	/** Require the matching store feature and widget support. */
	public function is_available( ToolContext $context ): bool {
		return parent::is_available( $context ) && $this->visitor( $context )->advanced_cart() && Settings::get( 'public_chat_coupons' ) && wc_coupons_enabled();
	}

	public function name(): string {
		return 'remove_coupon';
	}

	public function label(): string {
		return __( 'Remove coupon', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Let the shopper pick an applied coupon in the browser and confirm its removal.';
	}
}
