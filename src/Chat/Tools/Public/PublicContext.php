<?php
/**
 * Turn context of the visitor chat.
 *
 * @package WPCortex
 */

namespace WPCortex\Chat\Tools\Public;

use WPCortex\Chat\Tools\ToolContext;
use WPCortex\Knowledge\Behavior;
use WPCortex\Knowledge\Library;
use WPCortex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * What the visitor chat tools know about the turn. Its search() only reads the public
 * index; the visitor's own conversation is the only stored data it points to.
 */
final class PublicContext extends ToolContext {

	/**
	 * Public rows the model has seen in this turn (search results, pages read and the
	 * current page), keyed by post ID; only these can be cited.
	 *
	 * @var array<int, array{id: int, title: string, url: string, snippet: string}>
	 */
	private array $seen = array();

	/**
	 * Page the visitor is taken to after this turn; with reload set, the current page is
	 * reloaded instead.
	 *
	 * @var array{id: int, title: string, url: string, reload?: bool}|null
	 */
	private ?array $navigation = null;

	/**
	 * Public document of the page the visitor is viewing, false until loaded.
	 *
	 * @var array|null|false
	 */
	private $current = false;

	/** Selected rows and search evidence, never returned to the widget. */
	private array $entries = array();
	private array $queries = array();
	private array $excerpts = array();
	public array $state = array( 'contact' => 'unknown' );
	public array $tools = array();
	public array $reads = array();
	public bool $contact_declined = false;
	public string $phone_check = '';
	public ?ContactConsent $consent = null;
	public bool $challenged = false;
	public array $behavior;
	public array $custom;

	/**
	 * One browser operation per turn, separate from the logged transcript.
	 *
	 * @var array|null
	 */
	private ?array $cart_action = null;

	/**
	 * Reserve the cart card for the first valid tool call.
	 *
	 * @param array $action Validated action and arguments.
	 */
	public function propose_cart_action( array $action ): bool {
		if ( null !== $this->cart_action || null === $this->cart ) {
			return false;
		}

		$this->cart_action = $action;
		return true;
	}

	/**
	 * Pending browser operation, if any.
	 */
	public function cart_action(): ?array {
		return $this->cart_action;
	}

	/**
	 * Numeric hints from the widget. Null for a client without cart support.
	 */
	public function cart(): ?array {
		return $this->cart;
	}

	/**
	 * Constructor.
	 *
	 * @param int        $chat_id    Stored conversation of this visitor, 0 when the log is off.
	 * @param int        $post_id    Post the visitor is viewing according to the browser, 0 for none.
	 * @param string     $page_url   URL of the page the visitor is viewing, already sanitized.
	 * @param string     $image_name Image of this message stored with the conversation, "" for none.
	 * @param array|null $cart       Optional temporary cart references for follow-up messages.
	 * @param bool       $product_form Product form support in this widget.
	 * @param bool       $advanced_cart Support for advanced shopping cards.
	 */
	public function __construct( private int $chat_id, private int $post_id, private string $page_url, private string $image_name, private ?array $cart = null, private bool $product_form = false, private bool $advanced_cart = false ) {
		$this->behavior = Behavior::settings();
		$this->custom   = Library::with_custom_instructions( array() );
		$current        = $this->current();

		if ( $current ) {
			$this->seen[ $current['id'] ] = $current;
		}
	}

	/**
	 * Exclude refused channels even when another channel remains available.
	 */
	public function allowed_contact_fields( array $fields, bool $saved = false ): array {
		if ( $saved && in_array( $this->phone_check, array( 'renewal', 'qualified', 'prior' ), true ) && 'allow' !== ( $this->consent?->decisions()['phone'] ?? '' ) ) {
			unset( $fields['phone'] );
		}
		foreach ( $this->state['channels'] ?? array() as $channel => $choice ) {
			if ( 'declined' === $choice ) {
				unset( $fields[ $channel ] );
			}
		}
		foreach ( $this->consent?->decisions() ?? array() as $channel => $decision ) {
			if ( 'allow' !== $decision ) {
				unset( $fields[ $channel ] );
			}
		}
		return $fields;
	}

	/**
	 * Whether this turn has a compatible form and a public product.
	 */
	public function has_product_form(): bool {
		return $this->product_form && null !== $this->cart && Settings::get( 'public_chat_product' ) && Settings::get( 'public_chat_cart' )
			&& function_exists( 'WC' );
	}

	/** Whether the client can handle edit, coupon, shipping and checkout cards. */
	public function advanced_cart(): bool {
		return $this->advanced_cart && null !== $this->cart;
	}

	public function scope(): string {
		return self::PUBLIC;
	}

	/**
	 * Prepare standing instructions and the initial matches.
	 */
	public function prepare_knowledge( string $message, ?array $preview = null ): void {
		$this->entries = Library::rules( Library::rows() );
		$this->challenged = Behavior::challenged( $message );
		if ( $preview ) {
			$this->entries[ $preview['id'] ] = $preview;
		}
		$this->entries += Library::match( $message );
	}

	/**
	 * The optional stock filter is tied to recommendation mode, including previews.
	 */
	public function stock_filter(): bool {
		return 'off' !== $this->behavior['recommendations'] && $this->behavior['stock'];
	}

	/**
	 * A tool can rephrase a question. Return only facts, never rules or internal keys.
	 */
	public function search_knowledge( string $query, array $pages, bool $filtered, bool $in_stock = false ): array {
		$matches = ! $filtered && Library::rows() ? Library::match( $query, $this->search(), 'hybrid' ) : array();
		$this->entries += $matches;
		foreach ( $pages as $page ) {
			$this->excerpts[ $page['id'] ][] = hash( 'sha256', $page['title'] . "\n" . $page['snippet'] );
		}
		$this->queries[] = array(
			'in_stock' => $in_stock,
			'query'    => mb_substr( Library::redact( $query ), 0, 500 ),
			'pages'   => array_column( $pages, 'id' ),
			'entries' => array_keys( $matches ),
		);
		return array_values( array_map( static fn( $row ) => array( 'title' => $row['title'], 'text' => $row['text'] ), $matches ) );
	}

	/**
	 * The initial prompt and admin preview use the same selected rows.
	 */
	public function knowledge(): array {
		return $this->entries;
	}

	/**
	 * Keep a bounded trace only with opted-in logged conversations or test results.
	 */
	public function trace(): array {
		return array(
			'state'    => $this->state,
			'tools'    => array_keys( $this->tools ),
			'reads'    => $this->reads,
			'behavior' => $this->behavior['revision'] ?? '',
			'declined' => $this->contact_declined,
			'consent'  => $this->consent?->decisions() ?? array(),
			'recheck'  => $this->challenged,
			'queries'  => array_slice( $this->queries, 0, 10 ),
			'pages'    => array_keys( $this->seen ),
			'excerpts' => $this->excerpts,
			'entries' => array_column( $this->entries + $this->custom, 'revision', 'id' ),
		);
	}

	/**
	 * Stored conversation of this visitor, 0 when the log is off.
	 */
	public function chat_id(): int {
		return $this->chat_id;
	}

	/**
	 * Post the visitor is viewing according to the browser (not checked), 0 for none.
	 */
	public function post_id(): int {
		return $this->post_id;
	}

	/**
	 * URL of the page the visitor is viewing (on the site's own host, or "").
	 */
	public function page_url(): string {
		return $this->page_url;
	}

	/**
	 * Name of the image attached to this message and stored with the conversation, "" for none.
	 */
	public function image_name(): string {
		return $this->image_name;
	}

	/**
	 * Page the visitor is viewing, when it is in the public index.
	 *
	 * @return array{id: int, title: string, url: string, snippet: string}|null
	 */
	public function current(): ?array {
		if ( false === $this->current ) {
			$doc                = $this->get_public_document( $this->post_id );
			$this->product_form = $this->product_form && 'product' === ( $doc['subtype'] ?? '' );
			$this->current      = null === $doc ? null : array(
				'id'      => $this->post_id,
				'title'   => (string) $doc['title'],
				'url'     => (string) $doc['url'],
				'snippet' => '',
			);
		}

		return $this->current;
	}

	/**
	 * Post types of the public index, without media.
	 *
	 * @return string[]
	 */
	public function post_types(): array {
		return array_values( array_diff( Settings::post_types( self::PUBLIC ), array( 'attachment' ) ) );
	}

	/**
	 * Gets a public visitor-chat document of an allowed content type.
	 *
	 * Media attachments are valid public index documents when media indexing is enabled,
	 * but they are not pages the visitor chat may read or open.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return array<string, mixed>|null
	 */
	public function get_public_document( int $post_id ): ?array {
		if ( $post_id < 1 ) {
			return null;
		}

		try {
			$doc = $this->search()->get_document( $post_id );
		} catch ( \Throwable $e ) {
			return null;
		}

		if ( null === $doc
			|| 'post' !== (string) ( $doc['object_type'] ?? '' )
			|| ! in_array( (string) ( $doc['subtype'] ?? '' ), $this->post_types(), true ) ) {
			return null;
		}

		return $doc;
	}

	/**
	 * Authors with content in the public index that match a name, with their archive URL.
	 *
	 * The URL is empty when the site has no author archives (for example disabled in Yoast SEO).
	 *
	 * @param string $author Author name.
	 * @return array<int, array{id: int, name: string, count: int, url: string}>
	 */
	public function public_authors( string $author ): array {
		$types = $this->post_types();

		if ( ! $types || '' === $author ) {
			return array();
		}

		try {
			$authors = $this->search()->find_authors( mb_substr( $author, 0, 100 ), array( 'post_types' => $types ) );
		} catch ( \Throwable $e ) {
			return array();
		}

		$archives = ! ( class_exists( 'WPSEO_Options' ) && \WPSEO_Options::get( 'disable-author' ) );

		foreach ( $authors as &$row ) {
			$row['url'] = $archives && get_userdata( $row['id'] ) ? (string) get_author_posts_url( $row['id'] ) : '';
		}
		unset( $row );

		return $authors;
	}

	/**
	 * Remembers a public page the model has seen, so the answer can cite it.
	 *
	 * @param int    $id      Post ID.
	 * @param string $title   Title.
	 * @param string $url     URL.
	 * @param string $snippet Snippet shown with the source; an earlier one is kept when this is "".
	 */
	public function remember( int $id, string $title, string $url, string $snippet = '' ): void {
		$this->seen[ $id ] = array(
			'id'      => $id,
			'title'   => $title,
			'url'     => $url,
			'snippet' => '' !== $snippet ? $snippet : (string) ( $this->seen[ $id ]['snippet'] ?? '' ),
		);
	}

	/**
	 * Public pages the model has seen in this turn, keyed by post ID.
	 *
	 * @return array<int, array{id: int, title: string, url: string, snippet: string}>
	 */
	public function seen(): array {
		return $this->seen;
	}

	/**
	 * Takes the visitor to a page after this turn; a later call replaces an earlier one.
	 * Only call it with pages from the public index (or public author archives).
	 *
	 * @param int    $id    Post ID, 0 for an author archive.
	 * @param string $title Title.
	 * @param string $url   URL.
	 */
	public function navigate( int $id, string $title, string $url ): void {
		$this->navigation = array(
			'id'    => $id,
			'title' => $title,
			'url'   => esc_url_raw( $url ),
		);
	}

	/**
	 * Reloads the page the visitor is on after this turn; replaces an earlier navigation.
	 * The URL is only kept for the conversation log (the browser reloads whatever it shows)
	 * and is already limited to the site's own host.
	 */
	public function reload(): void {
		$current = $this->current();

		$this->navigation = array(
			'id'     => $current ? (int) $current['id'] : 0,
			'title'  => $current ? wp_specialchars_decode( (string) $current['title'], ENT_QUOTES ) : '',
			'url'    => $this->page_url,
			'reload' => true,
		);
	}

	/**
	 * Page the visitor is taken to after this turn.
	 *
	 * @return array{id: int, title: string, url: string, reload?: bool}|null
	 */
	public function navigation(): ?array {
		return $this->navigation;
	}
}
