<?php
/**
 * Visitor chat tool: add_to_cart.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;

defined( 'ABSPATH' ) || exit;

/**
 * Propose a plain product or a supported selection on the active product page.
 */
final class AddToCart extends CartTool {

	public function name(): string {
		return 'add_to_cart';
	}

	public function label(): string {
		return __( 'Add to cart', 'wp-cortex' );
	}

	public function description( ToolContext $context ): string {
		return $this->visitor( $context )->has_product_form()
			? 'Propose adding the open product with its current selection or requested choices. Supply the quantity to add, or omit it for the quantity on the open page. Other products must be simple and have no options.'
			: 'Propose adding units of a simple public product without options. Do not use for a requested color or other configuration.';
	}
}
