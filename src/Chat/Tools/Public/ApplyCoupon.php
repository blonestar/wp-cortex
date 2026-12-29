<?php
/**
 * Visitor chat tool: apply_coupon.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Open the local coupon input. Never ask for a code in chat or invent a code.
 */
final class ApplyCoupon extends CartTool {

	/** Require the matching store feature and widget support. */
	public function is_available( ToolContext $context ): bool {
		return parent::is_available( $context ) && $this->visitor( $context )->advanced_cart() && Settings::get( 'public_chat_coupons' ) && wc_coupons_enabled();
	}

	public function name(): string {
		return 'apply_coupon';
	}

	public function label(): string {
		return __( 'Apply coupon', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Open the local coupon input. Never ask for a code in chat or invent a code.';
	}
}
