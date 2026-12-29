<?php
/**
 * Plume's tools for other AI apps, through WordPress's own MCP plugin.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

use Plume\Core\Access;
use Plume\Core\PlainText;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\PlainWriting;
use Plume\Modules\Chat\TurnPersister;
use Plume\PageEdit\EditCard;
use Plume\PageEdit\InlineText;
use Plume\PageEdit\KeptChange;
use Plume\PageEdit\PageChangeRequest;
use Plume\PageEdit\PageChangeTools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Offers some of Plume's abilities to AI apps outside WordPress, at its own address.
 *
 * The WordPress MCP plugin does the protocol and the sign-in. This class only says which tools
 * there are, runs them by the same rules as chat, and puts a suggestion where the person looks
 * at it: a chat of its own, with the usual review. Nothing sent from outside is ever saved
 * until a person says so, whatever the site lets Plume's chat apply by itself.
 *
 * @since NEXT_VERSION
 */
final class OutsideServer {

	/**
	 * The site's switch. It is '1' or '0' once it has been used, and missing until then.
	 *
	 * @since NEXT_VERSION
	 */
	public const OPTION = 'plume_other_ai_apps';

	/**
	 * The address under the site's REST root.
	 *
	 * @since NEXT_VERSION
	 */
	public const ROUTE = 'plume-mcp/v1';

	/**
	 * Suggestions one person's apps can make in a day.
	 */
	private const DAILY_SUGGESTIONS = 20;

	/**
	 * Characters one call may send.
	 */
	private const MAX_ARGUMENTS = 100000;

	/**
	 * The oldest WordPress MCP plugin this works with.
	 */
	private const PLUGIN_VERSION = '0.7.0';

	/**
	 * User meta holding the day and the suggestions made on it.
	 */
	private const COUNT_KEY = 'plume_outside_today';

	/**
	 * Arguments only Plume's chat uses: its reply, its in-editor changes, and custom fields.
	 */
	private const LEFT_OUT = [ 'analysis', 'meta_fields', 'word_changes' ];

	/**
	 * The tools that leave a suggestion for the person.
	 */
	private const SUGGESTS = [ 'plan_post', 'plan_update', PageChangeTools::PROPOSE ];

	/**
	 * What each tool is, in the words the other app gets.
	 */
	private const TOOLS = [
		'get_recent_posts'       => 'List recent posts, with their links.',
		'get_post_content'       => 'Read one post or page. Set for_edit to true before changing a post: it then comes as numbered blocks with a base_version for plume-plan-update.',
		'search_posts'           => 'Search posts or pages by keyword.',
		'get_pages'              => 'List the pages of the site.',
		'get_site_info'          => 'Get the site name, address, WordPress version and theme.',
		'plan_post'              => 'Suggest a new post. Nothing is saved until the person approves it on the site, so give them the link this returns.',
		'plan_update'            => 'Suggest a change to a post. Read it first with plume-get-post-content and for_edit true. Pages are changed with plume-propose-page-changes. Nothing is saved until the person approves it, so give them the link this returns.',
		PageChangeTools::READ    => 'Read a page or post as numbered parts, before suggesting changes to a page.',
		PageChangeTools::PROPOSE => 'Suggest changes to the numbered parts of a page made with the WordPress editor or Elementor. Read the page first and follow its changes_format. remove, move and add are for Elementor pages only. Nothing is saved until the person approves it, so give them the link this returns.',
	];

	/**
	 * Whether WordPress's MCP plugin itself is running, new enough to use.
	 *
	 * @var bool
	 */
	private static bool $ready = false;

	/**
	 * Hook into the MCP plugin.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'plugins_loaded', [ self::class, 'look_for_plugin' ], 99 );
		\add_action( 'mcp_adapter_init', [ self::class, 'register' ] );
	}

	/**
	 * Note whether the MCP plugin is here.
	 *
	 * The plugin itself has to be active: others, Elementor among them, carry a copy of its
	 * library. The version is read while plugins load, as inside `mcp_adapter_init` an older
	 * library has given itself one too.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function look_for_plugin(): void {
		$active = \array_merge(
			(array) \get_option( 'active_plugins', [] ),
			\array_keys( (array) \get_site_option( 'active_sitewide_plugins', [] ) )
		);

		// By its file, whatever the folder is called.
		self::$ready = [] !== \preg_grep( '#(^|/)mcp-adapter\.php$#', $active )
			&& \defined( 'WP_MCP_VERSION' )
			&& \version_compare( (string) \constant( 'WP_MCP_VERSION' ), self::PLUGIN_VERSION, '>=' )
			&& \method_exists( '\WP\MCP\Domain\Tools\McpTool', 'fromArray' );
	}

	/**
	 * Whether the site lets other AI apps in.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function is_on(): bool {
		return '1' === (string) \get_option( self::OPTION, '0' );
	}

	/**
	 * Whether it has ever been switched on here.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function has_been_on(): bool {
		return null !== \get_option( self::OPTION, null );
	}

	/**
	 * Switch it on or off.
	 *
	 * @since NEXT_VERSION
	 * @param bool $on The new state.
	 * @return void
	 */
	public static function set( bool $on ): void {
		if ( $on || self::has_been_on() ) {
			\update_option( self::OPTION, $on ? '1' : '0' );
		}
	}

	/**
	 * What the Settings screen needs to connect an app, for the person asking.
	 *
	 * @since NEXT_VERSION
	 * @return array{ready: bool, address: string, password_url: string, install_url: string}
	 */
	public static function how_to_connect(): array {
		$install = 'plugin-install.php?tab=plugin-information&plugin=mcp-adapter';

		return [
			'ready'        => self::$ready,
			'address'      => \rest_url( self::ROUTE ),
			// Empty where WordPress gives no application passwords, as on a site without HTTPS.
			'password_url' => \wp_is_application_passwords_available_for_user( \get_current_user_id() )
				? \admin_url( 'authorize-application.php' )
				: '',
			// Empty for someone who may not install plugins.
			'install_url'  => \current_user_can( 'install_plugins' )
				? ( \is_multisite() ? \network_admin_url( $install ) : \admin_url( $install ) )
				: '',
		];
	}

	/**
	 * Create the server, while the switch is on.
	 *
	 * @since NEXT_VERSION
	 * @param object $adapter The MCP plugin's adapter.
	 * @return void
	 */
	public static function register( object $adapter ): void {
		if ( ! self::$ready || ! self::is_on() ) {
			return;
		}

		[ $space, $version ] = \explode( '/', self::ROUTE );
		$adapter->create_server(
			'plume',
			$space,
			$version,
			'Plume',
			'Read this WordPress site and suggest changes for the site owner to approve.',
			PLUME_VERSION,
			[ 'WP\\MCP\\Transport\\HttpTransport' ],
			null,
			null,
			self::tools(),
			[],
			[],
			[ self::class, 'allowed' ]
		);
	}

	/**
	 * Whether the signed-in person may use the server at all.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function allowed(): bool {
		return Access::allows() && \current_user_can( 'edit_posts' );
	}

	/**
	 * The tools, as the MCP plugin takes them.
	 *
	 * @return array<int, object>
	 */
	private static function tools(): array {
		$tools = [];
		foreach ( self::TOOLS as $name => $description ) {
			$ability = \wp_get_ability( ToolAbilities::ability_name( $name ) );
			if ( null === $ability ) {
				continue;
			}
			$tool = \WP\MCP\Domain\Tools\McpTool::fromArray(
				[
					'name'        => self::outside_name( $name ),
					'title'       => $ability->get_label(),
					'description' => $description,
					'inputSchema' => self::input_schema( $name, $ability->get_input_schema() ),
					'annotations' => [
						'readOnlyHint'    => ! \in_array( $name, self::SUGGESTS, true ),
						'destructiveHint' => false,
					],
					'permission'  => [ self::class, 'allowed' ],
					'handler'     => static fn( $args = [] ) => self::call( $name, (array) $args ),
				]
			);
			if ( ! \is_wp_error( $tool ) ) {
				$tools[] = $tool;
			}
		}

		return $tools;
	}

	/**
	 * A tool's name as another app sees it: `plan_post` becomes `plume-plan-post`.
	 *
	 * @param string $name Tool.
	 * @return string
	 */
	private static function outside_name( string $name ): string {
		return 'plume-' . \str_replace( '_', '-', $name );
	}

	/**
	 * A tool's input rules as another app gets them.
	 *
	 * @param string               $name   Tool.
	 * @param array<string, mixed> $schema The ability's input schema.
	 * @return array<string, mixed>
	 */
	private static function input_schema( string $name, array $schema ): array {
		$names      = \array_keys( self::TOOLS );
		$outside    = \array_combine( $names, \array_map( [ self::class, 'outside_name' ], $names ) );
		$properties = \array_diff_key( (array) ( $schema['properties'] ?? [] ), \array_flip( self::LEFT_OUT ) );
		foreach ( $properties as &$property ) {
			if ( isset( $property['description'] ) ) {
				$property['description'] = \strtr( $property['description'], $outside );
			}
		}
		unset( $property );

		$required = \array_values( \array_diff( (array) ( $schema['required'] ?? [] ), self::LEFT_OUT ) );
		// Chat adds the version to the call itself. Another app has to send the one it read.
		if ( 'plan_update' === $name ) {
			$required = \array_merge( $required, [ 'base_version' ] );
		}

		return [
			'type'       => 'object',
			'properties' => $properties ? $properties : (object) [],
		] + ( $required ? [ 'required' => $required ] : [] );
	}

	/**
	 * Run one call from another app, signed in as the current user.
	 *
	 * @since NEXT_VERSION
	 * @param string               $name Tool.
	 * @param array<string, mixed> $args What the app sent.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function call( string $name, array $args ): array|\WP_Error {
		$user_id = \get_current_user_id();
		$args    = \array_diff_key( $args, \array_flip( self::LEFT_OUT ) );
		// The review draws these summaries as Markdown, so no link or address stays in them.
		foreach ( [ 'changes', 'outline' ] as $summary ) {
			if ( 'propose_page_changes' !== $name && \is_string( $args[ $summary ] ?? null ) ) {
				$args[ $summary ] = (string) \preg_replace( '#\S*(?:://|www\.|@)\S*|[\[\]<>]#iu', ' ', $args[ $summary ] );
			}
		}
		if ( \mb_strlen( (string) \wp_json_encode( $args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) > self::MAX_ARGUMENTS ) {
			return self::refuse( 'That is too long to send in one go. Send less.' );
		}

		if ( ! \in_array( $name, self::SUGGESTS, true ) ) {
			return self::run( $name, $args, $user_id );
		}

		// One at a time for each person, so calls sent together cannot slip past the day's limit.
		return PageChangeRequest::alone(
			static fn(): array|\WP_Error => self::suggest( $name, $args, $user_id ),
			'outside_' . $user_id
		);
	}

	/**
	 * Run a tool by the same rules as chat.
	 *
	 * @param string               $name    Tool.
	 * @param array<string, mixed> $args    Arguments.
	 * @param int                  $user_id Who the app is signed in as.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function run( string $name, array $args, int $user_id ): array|\WP_Error {
		$executor = new ToolExecutor( new ToolRegistry() );
		$executor->start_outside();

		if ( PageChangeTools::READ === $name || PageChangeTools::PROPOSE === $name ) {
			// Not chat tools, so chat's gate does not know them.
			$writes = PageChangeTools::PROPOSE === $name;
			if ( null !== ToolPermissions::tool_refusal( $writes, $writes ? ToolPermissions::UPDATE_POST : null, null ) ) {
				return self::refuse( 'The site owner has switched changes off in the Plume settings. Tell the person and do not try again.' );
			}
			$ability = \wp_get_ability( ToolAbilities::ability_name( $name ) );
			$result  = null === $ability
				? self::refuse( 'This tool is not available.' )
				: ToolCall::as_user( $user_id, static fn() => $ability->execute( $args ), '', $executor );
		} else {
			$result = $executor->execute( $name, $args, $user_id );
		}

		if ( \is_wp_error( $result ) || ! isset( $result['error'] ) ) {
			return $result;
		}
		if ( 'open_page' === ( $result['status'] ?? '' ) ) {
			return self::refuse( ToolExecutor::OUTSIDE_PAGE_NOTE );
		}
		if ( ! empty( $result['use_page_tool'] ) ) {
			return self::refuse( 'New pages cannot be made from another app. The person can make one in Plume\'s chat.' );
		}

		return self::refuse( (string) $result['error'] );
	}

	/**
	 * Make a suggestion and put it where the person can look at it.
	 *
	 * @param string               $name    Tool.
	 * @param array<string, mixed> $args    Arguments.
	 * @param int                  $user_id Who the app is signed in as.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function suggest( string $name, array $args, int $user_id ): array|\WP_Error {
		$today = \wp_date( 'Y-m-d' );
		// Signing in loaded it, perhaps before another call that has been waited for counted.
		\wp_cache_delete( $user_id, 'user_meta' );
		$count = (array) \get_user_meta( $user_id, self::COUNT_KEY, true );
		$made  = ( $count['day'] ?? '' ) === $today ? (int) $count['made'] : 0;
		if ( $made >= self::DAILY_SUGGESTIONS ) {
			return self::refuse( 'No more suggestions can be made today. Try again tomorrow.' );
		}

		$result = self::run( $name, $args, $user_id );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! self::review_shows_it( $result ) ) {
			\delete_transient( ToolExecutor::plan_transient_key( $user_id, (string) $result['id'] ) );

			return self::refuse( 'From another app, new or changed blocks must be plain writing: paragraphs, headings, lists, quotes, tables, code, separators and pictures from the media library, with no extra styling, shortcodes or web address alone on a line. Keep other blocks exactly as they are.' );
		}

		$landed = self::land( $result, $user_id );
		if ( ! \is_wp_error( $landed ) ) {
			\update_user_meta(
				$user_id,
				self::COUNT_KEY,
				[
					'day'  => $today,
					'made' => $made + 1,
				]
			);
		}

		return $landed;
	}

	/**
	 * Whether the person can see everything a suggested post body brings in.
	 *
	 * The review compares words, so a block that shows a feed or other content of its own
	 * would pass unseen, as would a shortcode or an address that becomes an embed. What the
	 * post already holds may stay as it is.
	 *
	 * @param array<string, mixed> $result The waiting plan, or the held page change.
	 * @return bool
	 */
	private static function review_shows_it( array $result ): bool {
		$given = (string) ( $result['new_content'] ?? $result['content'] ?? '' );
		if ( '' === $given ) {
			return true;
		}

		$old  = isset( $result['post_id'] ) ? (string) \get_post_field( 'post_content', (int) $result['post_id'], 'raw' ) : null;
		$held = \array_map( 'serialize_block', \parse_blocks( (string) $old ) );
		// Writing from the classic editor is stored without paragraph tags, and gains them on saving.
		$flat    = static fn( string $html ): string => \trim( (string) \preg_replace( '/\s+/', ' ', $html ) );
		$classic = $flat( \shortcode_unautop( \wpautop( (string) $old ) ) );
		foreach ( \parse_blocks( ( new PostWriter( new ToolRegistry() ) )->saved_content( $given, $old ) ) as $block ) {
			$markup = \serialize_block( $block );
			if ( '' === \trim( $markup ) || \in_array( $markup, $held, true )
				|| ( null === $block['blockName'] && \str_contains( $classic, $flat( $markup ) ) ) ) {
				continue;
			}
			$words = \html_entity_decode( \wp_strip_all_tags( $markup ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( ! PlainWriting::accepts( $markup ) || InlineText::opens_shortcode( $words )
				|| \preg_match( '#<p(?: [^>]*)?>\s*https?://[^\s<>"]+\s*</p>#i', $markup ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Give a suggestion a chat of its own, with the review chat would show for it.
	 *
	 * @param array<string, mixed> $result  The waiting plan, or the held page change.
	 * @param int                  $user_id Who it is for.
	 * @return array<string, mixed>|\WP_Error What the app is told.
	 */
	private static function land( array $result, int $user_id ): array|\WP_Error {
		$change  = (string) ( $result['change'] ?? '' );
		$post_id = (int) ( $result['post_id'] ?? 0 );
		$title   = (string) ( $result['new_title'] ?? $result['title'] ?? '' );
		if ( '' === $title ) {
			$title = \html_entity_decode( \get_the_title( $post_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$app = self::app_name( $user_id );

		$meta = [ TurnPersister::READ_OTHERS_KEY => true ];
		if ( '' === $change ) {
			$until = \time() + ToolExecutor::plan_lifetime( $result );
		} else {
			$kept                       = KeptChange::find( $change, $user_id, $post_id );
			$until                      = (int) ( $kept['until'] ?? \time() );
			$meta[ EditCard::META_KEY ] = EditCard::make( $post_id, $title, '' ) + [ 'change' => $change ];
		}

		$chats   = new ConversationStore();
		$chat_id = $chats->create( $app . ': ' . \mb_substr( PlainText::line( $title ), 0, 80 ) );
		$message = $chat_id ? $chats->add_message( $chat_id, 'assistant', self::line( $app, $until, $user_id ), '', 0, $meta ) : 0;
		if ( ! $message ) {
			if ( $chat_id ) {
				$chats->delete( $chat_id );
			}
			return self::refuse( 'The suggestion could not be saved.' );
		}
		if ( '' === $change ) {
			TurnPersister::remember_plan( $user_id, $chat_id, (int) $message, $result );
		}

		return [
			'status'      => 'waiting_for_review',
			'review_url'  => \admin_url( 'admin.php?page=plume&chat=' . $chat_id ),
			'waits_until' => \wp_date( DATE_ATOM, $until ),
			'note'        => 'Nothing on the site has changed. Give the person this link, where they can look at the suggestion and approve it.',
		];
	}

	/**
	 * The fixed line the chat starts with.
	 *
	 * @param string $app     The app's name.
	 * @param int    $until   When the suggestion stops waiting.
	 * @param int    $user_id Whose language to use.
	 * @return string
	 */
	private static function line( string $app, int $until, int $user_id ): string {
		$switched = \switch_to_user_locale( $user_id );
		$format   = (string) \get_option( 'time_format' );
		if ( \wp_date( 'Y-m-d', $until ) !== \wp_date( 'Y-m-d' ) ) {
			$format = \get_option( 'date_format' ) . ' ' . $format;
		}
		$line = \sprintf(
			/* translators: 1: name of the AI app, for example "Claude Desktop". 2: a time, or a date and time. */
			\__( '%1$s suggests this. Nothing is saved until you say so. It waits until %2$s.', 'plume' ),
			$app,
			\wp_date( $format, $until )
		);
		if ( $switched ) {
			\restore_previous_locale();
		}

		return $line;
	}

	/**
	 * What the person called the password the app signed in with, as words only: the app can
	 * suggest it, and the chat would draw a link or an address written there.
	 *
	 * @param int $user_id Who it belongs to.
	 * @return string
	 */
	private static function app_name( int $user_id ): string {
		$password = \rest_get_authenticated_app_password();
		$item     = $password ? \WP_Application_Passwords::get_user_application_password( $user_id, $password ) : null;
		$name     = (string) \preg_replace( '/[^\p{L}\p{M}\p{N}\'’-]+/u', ' ', (string) ( $item['name'] ?? '' ) );
		$name     = \trim( \mb_substr( $name, 0, 60 ), " -'" );

		return '' !== $name ? $name : \__( 'Another app', 'plume' );
	}

	/**
	 * A refusal the app is shown, in English as the model reads it.
	 *
	 * @param string $message Why not.
	 * @return \WP_Error
	 */
	private static function refuse( string $message ): \WP_Error {
		return new \WP_Error( 'plume_outside_refused', $message );
	}
}
