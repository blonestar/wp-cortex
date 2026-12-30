<?php
/**
 * Plugin bootstrap.
 *
 * @package WPCortex
 */

namespace WPCortex;

use WPCortex\Abilities\Abilities;
use WPCortex\Admin\ChatPanel;
use WPCortex\Admin\DashboardWidget;
use WPCortex\Admin\InterfaceLanguage;
use WPCortex\Admin\Menu;
use WPCortex\Chat\ConversationStore;
use WPCortex\Chat\IssueReportStore;
use WPCortex\Chat\SkillStore;
use WPCortex\Chat\VisitorChatStore;
use WPCortex\Chat\VisitorImages;
use WPCortex\Cli\Command;
use WPCortex\Frontend\FrontendChat;
use WPCortex\Indexing\IndexRun;
use WPCortex\Indexing\IndexWorker;
use WPCortex\Indexing\PostSync;
use WPCortex\Integrations\Dispatcher;
use WPCortex\Integrations\IntegrationRegistry;
use WPCortex\Knowledge\Analyzer;
use WPCortex\Rest\ChatController;
use WPCortex\Rest\IndexController;
use WPCortex\Rest\IssueReportController;
use WPCortex\Rest\IntegrationController;
use WPCortex\Rest\KnowledgeController;
use WPCortex\Rest\LeadController;
use WPCortex\Rest\PublicChatController;
use WPCortex\Rest\SearchController;
use WPCortex\Rest\SkillController;
use WPCortex\Search\SiteSearch;
use WPCortex\Rest\VisitorChatController;
use WPCortex\Storage\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin services together.
 */
final class Plugin {

	/**
	 * Registers all hooks. Runs on plugins_loaded.
	 */
	public static function boot(): void {
		InterfaceLanguage::register();
		( new SiteSearch() )->register();
		add_action( 'rest_api_init', array( new SearchController(), 'register_routes' ) );
		( new PostSync() )->register();
		( new IndexWorker() )->register();
		( new IndexController() )->register();
		( new ChatController() )->register();
		( new PublicChatController() )->register();
		add_action( 'rest_api_init', array( new KnowledgeController(), 'register_routes' ) );
		add_action( Analyzer::HOOK, array( Analyzer::class, 'scheduled' ) );
		( new SkillController() )->register();
		( new VisitorChatController() )->register();
		( new IssueReportController() )->register();
		( new LeadController() )->register();
		( new IntegrationController() )->register();
		( new Dispatcher() )->register();
		( new Abilities() )->register();

		ConversationStore::maybe_upgrade();
		SkillStore::maybe_upgrade();
		VisitorChatStore::maybe_upgrade();
		IssueReportStore::maybe_upgrade();

		add_action( IndexRun::INITIAL_HOOK, array( IndexRun::class, 'initial' ) );
		add_action( 'admin_notices', array( self::class, 'initial_notice' ) );
		add_action( VisitorChatStore::PURGE_HOOK, array( self::class, 'purge_visitor_chats' ) );
		add_action( 'admin_init', array( self::class, 'privacy_policy_content' ) );
		add_action( 'admin_init', array( self::class, 'relocate_data_dir' ) );

		if ( ! wp_next_scheduled( VisitorChatStore::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', VisitorChatStore::PURGE_HOOK );
		}

		if ( is_admin() ) {
			( new Menu() )->register();
			( new ChatPanel() )->register();
			( new DashboardWidget() )->register();
		} else {
			( new FrontendChat() )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'cortex', Command::class );
		}
	}

	/**
	 * Only site administrators who can manage options may access private Cortex data.
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' ) && in_array( 'administrator', wp_get_current_user()->roles, true );
	}

	/**
	 * Asset version for cache busting: the plugin version plus the file's modification
	 * time, so changed JS/CSS is reloaded between releases.
	 *
	 * @param string $path Path relative to the plugin directory, e.g. 'assets/js/chat.js'.
	 */
	public static function asset_version( string $path ): string {
		$mtime = @filemtime( WP_CORTEX_DIR . $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return false === $mtime ? WP_CORTEX_VERSION : WP_CORTEX_VERSION . '.' . $mtime;
	}

	/**
	 * Daily cron: deletes visitor chats older than the retention setting.
	 */
	public static function purge_visitor_chats(): void {
		( new VisitorChatStore() )->purge( (int) Settings::get( 'public_chat_retention' ) );
	}

	/**
	 * Suggested policy text for each enabled visitor service.
	 */
	public static function privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$search = Search\Rules::current();
		if ( $search['enabled'] ) {
			$policy = '';
			if ( $search['stats'] ) {
				/* translators: %d: number of retention days. */
				$policy .= '<p>' . esc_html( sprintf( __( 'We keep normalized search phrases and daily counts on this site for up to %d days. We do not include account IDs or IP addresses in these counts.', 'wp-cortex' ), $search['days'] ) ) . '</p>';
				if ( $search['events'] ) {
					$policy .= '<p>' . esc_html__( 'With statistics consent, signed search links help us count clicks. A WooCommerce session connects a clicked product to cart additions and paid returns for 30 minutes.', 'wp-cortex' ) . '</p>';
				}
			}
			if ( 'keyword' !== $search['mode'] ) {
				$policy .= '<p>' . esc_html__( 'We may send descriptive search phrases to OpenAI to find related results.', 'wp-cortex' ) . '</p>';
			}
			if ( $policy ) {
				wp_add_privacy_policy_content( __( 'Search & Relevance', 'wp-cortex' ), wp_kses_post( $policy ) );
			}
		}
		if ( ! Settings::get( 'public_chat_enabled' ) ) {
			return;
		}

		$text = '<p>' . esc_html__( 'This site offers a chat assistant that answers questions using an AI service. The messages you send in the chat are sent to that service to generate the answers.', 'wp-cortex' ) . '</p>';

		if ( Settings::get( 'public_chat_cart' ) && function_exists( 'WC' ) ) {
			$text .= '<p>' . esc_html__( 'Cart actions use your WooCommerce session and require confirmation before changes. During cart assistance, your next message may include public product names, quantities and temporary item numbers for the AI service. Cart session credentials and addresses are never included in this summary. When product configuration is enabled, the browser matches requested choices on the open page. Live form values stay in the browser. The coupon box sends codes directly to the store. Shipping rates and edit links are handled in the browser. Anything typed into the chat itself is part of your message.', 'wp-cortex' ) . '</p>';
		}

		if ( Settings::get( 'public_chat_reports' ) ) {
			$text .= '<p>' . esc_html__( 'If you report a problem with the site in the chat (for example a typo or a broken image), the report is stored on this site with the address of the page it is about, so that the site team can fix it.', 'wp-cortex' ) . '</p>';
		}

		if ( VisitorImages::enabled() ) {
			$text .= '<p>' . esc_html__( 'You can attach images to your chat messages, for example screenshots. They are sent to the AI service together with your message; if conversations are stored, they are stored with the conversation and deleted with it. Avoid sending images that show personal data you do not want to share.', 'wp-cortex' ) . '</p>';
		}

		if ( Settings::get( 'public_chat_log' ) ) {
			$text .= '<p>' . esc_html__( 'Chat conversations are stored on this site so that the site team can read them. If you choose to leave contact details in the chat (such as your name, email address, phone number, address or website URL(s)), they are stored with the conversation and used only to get back to you. No cookie is stored.', 'wp-cortex' ) . '</p>';

			if ( Settings::get( 'public_chat_contact' ) ) {
				$text .= '<p>' . esc_html__( 'Before saving contact details, we may send proposed contact values, ambiguous numbers and recent chat messages to the same AI service to check which details you offered for contact and distinguish phone numbers from other information.', 'wp-cortex' ) . '</p>';
			}

			if ( Analyzer::chats_enabled() ) {
				$text .= '<p>' . esc_html__( 'We record search queries, tools used, references to pages and instructions, and conversation hints such as whether contact was declined. To improve answers, we may send excerpts from the conversation, including nearby messages and search terms, to an AI review service. We mask common contact details, but free text can still contain personal information.', 'wp-cortex' ) . '</p>';
			}

			if ( Settings::get( 'public_chat_store_ip' ) ) {
				$text .= '<p>' . esc_html__( 'Your IP address is stored with the conversation to protect the chat from abuse and to help the site team handle your request.', 'wp-cortex' ) . '</p>';
			}

			if ( IntegrationRegistry::active() ) {
				$text .= '<p>' . esc_html__( 'If you leave contact details in the chat, they are passed on, with what you asked for and how you found the site, to the tools the site team uses to handle inquiries (for example its customer relationship management system).', 'wp-cortex' ) . '</p>';
			}

			if ( Settings::leads_enabled() && Settings::get( 'leads_attribution' ) ) {
				$text .= '<p>' . esc_html__( 'If you accept marketing cookies (or the site asks for no consent), when you write in the chat the site also stores how you found it, to learn which of its marketing brings inquiries: the campaign parameters and ad click identifiers of the link you followed (such as utm_source or gclid), the website you came from, the page you arrived on, the pages you viewed during your visit, the number of visits, your device type, browser and language and, if the hosting provider reports it, your country.', 'wp-cortex' ) . '</p>';

				if ( (int) Settings::get( 'leads_attribution_days' ) > 0 ) {
					/* translators: %d: number of days. */
					$text .= '<p>' . esc_html( sprintf( __( 'To credit a later visit to the campaign that first brought you, your browser\'s local storage keeps your first visit (its date, the page you arrived on, the website you came from and the campaign parameters) and the number of visits for %d days. This data stays in your browser and is only sent to the site if you write in the chat. If you decline or withdraw marketing consent, nothing is recorded and this data is removed from your browser; the chat still works.', 'wp-cortex' ), (int) Settings::get( 'leads_attribution_days' ) ) ) . '</p>';
				}
			}
		}

		wp_add_privacy_policy_content( __( 'WP Cortex', 'wp-cortex' ), wp_kses_post( $text ) );
	}

	/**
	 * Moves data stored in uploads by earlier versions to a private location, once, when an
	 * administrator opens the admin.
	 */
	public static function relocate_data_dir(): void {
		if ( self::can_manage() && ! wp_doing_ajax() ) {
			Storage::maybe_relocate();
		}
	}

	/**
	 * Explain a skipped first run without silently enabling later writes.
	 */
	public static function initial_notice(): void {
		if ( self::can_manage() && 'blocked' === get_option( IndexRun::INITIAL_OPTION ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'WP Cortex paused automatic indexing because it could not verify private, writable storage. Check storage again or run Sync manually after verifying the directory.', 'wp-cortex' ),
				esc_url( Admin\SettingsPage::storage_url() ),
				esc_html__( 'Check storage', 'wp-cortex' )
			);
		}
	}

	/**
	 * Activation: prepare the protected data directory and default settings.
	 */
	public static function activate(): void {
		SiteSearch::schedule();
		$fresh = add_option( Settings::OPTION, Settings::defaults(), '', false );
		Storage::ensure_data_dir();
		Analyzer::schedule();
		ConversationStore::install();
		SkillStore::install();
		VisitorChatStore::install();
		IssueReportStore::install();

		if ( $fresh && ! IndexRun::state() && ! is_file( Storage::db_path( 'admin' ) ) && ! is_file( Storage::db_path( 'public' ) ) ) {
			add_option( IndexRun::INITIAL_OPTION, 'pending', '', false );
		}
		if ( 'pending' === get_option( IndexRun::INITIAL_OPTION ) && ! wp_next_scheduled( IndexRun::INITIAL_HOOK ) ) {
			if ( ! wp_schedule_single_event( time(), IndexRun::INITIAL_HOOK ) ) {
				update_option( IndexRun::INITIAL_OPTION, 'blocked', false );
			}
		}
	}

	/**
	 * Deactivation: stop background work. Data is kept until uninstall.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( Analyzer::HOOK );
		wp_clear_scheduled_hook( 'wp_cortex_search_daily' );
		wp_clear_scheduled_hook( 'wp_cortex_search_weekly' );
		wp_clear_scheduled_hook( IndexRun::INITIAL_HOOK );
		wp_unschedule_hook( PostSync::RETRY_HOOK );
		wp_clear_scheduled_hook( PostSync::CRON_HOOK );
		wp_clear_scheduled_hook( IndexWorker::CRON_HOOK );
		wp_clear_scheduled_hook( VisitorChatStore::PURGE_HOOK );
		wp_unschedule_hook( Dispatcher::CRON_HOOK );
		IndexRun::cancel();
	}
}
