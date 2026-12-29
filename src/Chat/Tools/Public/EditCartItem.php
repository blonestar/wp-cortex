<?php
/**
 * Visitor chat tool: edit_cart_item.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;
use WPCortex\Indexing\FieldPolicy;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Change an existing configuration of the open product. Use choices for the new selection and option for the original. To change only some units, use split_quantity instead of quantity.
 */
final class EditCartItem extends CartTool {

	/** Require the matching store feature and widget support. */
	public function is_available( ToolContext $context ): bool {
		$visitor = $this->visitor( $context );
		return parent::is_available( $context ) && $visitor->advanced_cart() && Settings::get( 'public_chat_edit' )
			&& $visitor->has_product_form() && Settings::tool_enabled( 'public', 'select_product_options' )
			&& FieldPolicy::from_settings()->allows( 'public', 'themecomplete:options', false )
			&& Settings::get( 'public_chat_navigation' ) && Settings::tool_enabled( 'public', 'go_to_page' );
	}

	public function name(): string {
		return 'edit_cart_item';
	}

	public function label(): string {
		return __( 'Edit cart item', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return 'Change an existing configuration of the open product. Use choices for the new selection and option for the original. To change only some units, use split_quantity instead of quantity.';
	}
}
