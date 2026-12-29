<?php
/**
 * Personal language preference for the Cortex administration screens.
 *
 * @package WPCortex
 */

namespace WPCortex\Admin;

use WPCortex\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Loads only the Cortex catalog, without switching the WordPress locale.
 */
final class InterfaceLanguage {

	private const KEY = 'wp_cortex_admin_language';

	/**
	 * Registers the selector and the translation hooks.
	 */
	public static function register(): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			add_action( 'init', array( self::class, 'load' ) );
			add_action( 'admin_post_' . self::KEY, array( self::class, 'save' ) );
		} else {
			add_filter( 'rest_request_before_callbacks', array( self::class, 'load_for_rest' ), 10, 3 );
		}
	}

	/**
	 * Resolve the user only after REST authentication, never for visitor requests.
	 *
	 * @param mixed            $response Current response.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  REST request.
	 */
	public static function load_for_rest( $response, array $handler, \WP_REST_Request $request ) {
		$route = $request->get_route();
		if ( str_starts_with( $route, '/wp-cortex/v1/' ) && ! str_starts_with( $route, '/wp-cortex/v1/public-chat/' ) ) {
			self::load();
		}
		return $response;
	}

	/**
	 * Use English source strings unless the administrator chose Serbian or follows a Serbian profile.
	 */
	public static function load(): void {
		if ( ! Plugin::can_manage() ) {
			return;
		}

		$choice = get_user_option( self::KEY );
		$locale = $choice ?: get_user_locale();
		if ( 'en_US' === $choice ) {
			// A separately installed language pack must not override an explicit English choice.
			unload_textdomain( 'wp-cortex' );
			add_filter( 'pre_load_textdomain', static fn( $loaded, $domain ) => 'wp-cortex' === $domain ? false : $loaded, 10, 2 );
			add_filter( 'load_script_translation_file', static fn( $file, $handle, $domain ) => 'wp-cortex' === $domain ? false : $file, 10, 3 );
		} elseif ( 'sr_RS' === $locale ) {
			// Load under the current request locale. Passing sr_RS as the third
			// argument would also change the translation controller for other domains.
			load_textdomain( 'wp-cortex', WP_CORTEX_DIR . 'languages/wp-cortex-sr_RS.mo' );
			add_filter( 'load_script_translation_file', array( self::class, 'script_file' ), 10, 3 );
		}
	}

	/**
	 * Use WP-CLI's per-script JSON files even when the WordPress profile is in English.
	 *
	 * @param string|false $file   Original translation path.
	 * @param string       $handle Script handle.
	 * @param string       $domain Text domain.
	 * @return string|false
	 */
	public static function script_file( $file, string $handle, string $domain ) {
		if ( 'wp-cortex' !== $domain || in_array( $handle, array( 'wp-cortex-public-chat', 'wp-cortex-cart' ), true ) ) {
			return $file;
		}

		$src = wp_scripts()->registered[ $handle ]->src ?? '';
		if ( ! str_starts_with( $src, WP_CORTEX_URL . 'assets/js/' ) ) {
			return $file;
		}

		return WP_CORTEX_DIR . 'languages/wp-cortex-sr_RS-' . md5( substr( $src, strlen( WP_CORTEX_URL ) ) ) . '.json';
	}

	/**
	 * The personal setting has its own form so it cannot overwrite shared settings.
	 */
	public static function render(): void {
		$choice = get_user_option( self::KEY );
		echo '<form class="wp-cortex-language" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::KEY ) . '">';
		wp_nonce_field( self::KEY, '_wp_cortex_language_nonce' );
		echo '<label for="wp-cortex-language">' . esc_html__( 'My interface language', 'wp-cortex' ) . '</label>';
		echo '<select id="wp-cortex-language" name="language">';
		echo '<option value="auto">' . esc_html__( 'Automatic (WordPress profile)', 'wp-cortex' ) . '</option>';
		echo '<option value="en_US" lang="en"' . selected( $choice, 'en_US', false ) . '>English</option>';
		echo '<option value="sr_RS"' . selected( $choice, 'sr_RS', false ) . '>' . esc_html__( 'Serbian (Latin)', 'wp-cortex' ) . '</option>';
		echo '</select>';
		submit_button( __( 'Apply', 'wp-cortex' ), 'secondary', 'apply_language', false );
		echo '</form>';
	}

	/**
	 * Save only the current administrator's preference on this site.
	 */
	public static function save(): void {
		if ( ! Plugin::can_manage() ) {
			wp_die( '-1', 403 );
		}
		check_admin_referer( self::KEY, '_wp_cortex_language_nonce' );

		$choice = isset( $_POST['language'] ) && is_string( $_POST['language'] ) ? wp_unslash( $_POST['language'] ) : '';
		if ( 'auto' === $choice ) {
			delete_user_option( get_current_user_id(), self::KEY );
		} elseif ( in_array( $choice, array( 'en_US', 'sr_RS' ), true ) ) {
			update_user_option( get_current_user_id(), self::KEY, $choice );
		} else {
			wp_die( '-1', 400 );
		}

		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS ) );
		exit;
	}
}
