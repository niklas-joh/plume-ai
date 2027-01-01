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
	 * Changes to waiting suggestions one person's apps can make in a day.
	 */
	private const DAILY_ADJUSTMENTS = 100;

	/**
	 * Characters one call may send.
	 */
	private const MAX_ARGUMENTS = 100000;

	/**
	 * The oldest WordPress MCP plugin this works with.
	 */
	private const PLUGIN_VERSION = '0.7.0';

	/**
	 * User meta holding the day, and the suggestions made and adjusted on it.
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
	 * The kind of suggestion each of those makes.
	 */
	private const KINDS = [
		'plan_post'              => 'create',
		'plan_update'            => 'update',
		PageChangeTools::PROPOSE => 'page',
	];

	/**
	 * The tools chat is not offered, which run through their ability.
	 */
	private const ABILITY_ONLY = [ PageChangeTools::READ, PageChangeTools::PROPOSE, OutsideSuggestion::CHECK ];

	/**
	 * What each tool is, in the words the other app gets.
	 */
	private const TOOLS = [
		'get_recent_posts'       => 'List recent posts, with their links.',
		'get_post_content'       => 'Read one post or page. Set for_edit to true before changing a post: it then comes as numbered blocks with a base_version for plume-plan-update.',
		'search_posts'           => 'Search posts or pages by keyword.',
		'get_pages'              => 'List the pages of the site.',
		'get_site_info'          => 'Get the site name, address, WordPress version and theme.',
		'plan_post'              => 'Suggest a new post. Only the person approves it, so follow the note this returns. To adjust one that still waits, send all of it again with replaces set to its suggestion number.',
		'plan_update'            => 'Suggest a change to a post. Read it first with plume-get-post-content and for_edit true. Pages are changed with plume-propose-page-changes. Only the person approves it, so follow the note this returns. To adjust one that still waits, set replaces to its suggestion number and send every change again, made to the saved post.',
		PageChangeTools::READ    => 'Read a page or post as numbered parts, before suggesting changes to a page.',
		PageChangeTools::PROPOSE => 'Suggest changes to the numbered parts of a page made with the WordPress editor or Elementor. Read the page first and follow its changes_format. remove, move and add are for Elementor pages only. The person approves it on the site, so give them the link this returns. To adjust one that still waits, set replaces to its suggestion number and send every change again, made to the saved page.',
		OutsideSuggestion::CHECK => 'Ask what became of a suggestion: still waiting, replaced, approved or no longer waiting. Ask when the person wants to know, not again and again.',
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
		OutsideApps::register_hooks();
		OutsideSignIn::register_hooks();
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
	 * @return array{ready: bool, address: string, password_url: string, install_url: string, sign_in: bool}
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
			// Whether Claude on the web and phone can sign in through the site.
			'sign_in'      => OutsideSignIn::supported() && \wp_is_application_passwords_available_for_user( \get_current_user_id() ),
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
			\array_merge( self::tools(), OutsideCard::tools() ),
			OutsideCard::resources(),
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
		return self::allows_user( \get_current_user_id() );
	}

	/**
	 * Whether a person may use the server at all.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person.
	 * @return bool
	 */
	public static function allows_user( int $user_id ): bool {
		return Access::allows( $user_id ) && \user_can( $user_id, 'edit_posts' );
	}

	/**
	 * Whether WordPress's MCP plugin is here to serve the address.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function is_ready(): bool {
		return self::$ready;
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
					'handler'     => static function ( $args = [], $context = null ) use ( $name ) {
						OutsideCard::seen( $context );

						return self::call( $name, (array) $args );
					},
				] + ( OutsideCard::built() && \in_array( self::KINDS[ $name ] ?? '', [ 'create', 'update' ], true )
					? [ 'meta' => [ 'ui' => [ 'resourceUri' => OutsideCard::URI ] ] ]
					: [] )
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

		// Only another app adjusts by number: chat already knows what waits in it.
		if ( \in_array( $name, self::SUGGESTS, true ) ) {
			$properties['replaces'] = [
				'type'        => 'integer',
				'description' => 'Only to adjust a suggestion that still waits: its suggestion number.',
			];
		}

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

		// One at a time for each person, so calls sent together cannot slip past the day's limits,
		// and an adjustment cannot cross an approval.
		return PageChangeRequest::reviewing( static fn(): array|\WP_Error => self::suggest( $name, $args, $user_id ) );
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

		if ( \in_array( $name, self::ABILITY_ONLY, true ) ) {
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
	 * Make a suggestion, or a newer version of one, and put it where the person can look at it.
	 *
	 * A version that is refused leaves the one before it waiting.
	 *
	 * @param string               $name    Tool.
	 * @param array<string, mixed> $args    Arguments.
	 * @param int                  $user_id Who the app is signed in as.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function suggest( string $name, array $args, int $user_id ): array|\WP_Error {
		$number = (int) ( $args['replaces'] ?? 0 );
		unset( $args['replaces'] );

		$today = \wp_date( 'Y-m-d' );
		// Signing in loaded it, perhaps before another call that has been waited for counted.
		\wp_cache_delete( $user_id, 'user_meta' );
		$count = (array) \get_user_meta( $user_id, self::COUNT_KEY, true );
		$count = ( $count['day'] ?? '' ) === $today ? $count : [ 'day' => $today ];
		$tally = $number ? 'adjusted' : 'made';
		$made  = (int) ( $count[ $tally ] ?? 0 );
		if ( $made >= ( $number ? self::DAILY_ADJUSTMENTS : self::DAILY_SUGGESTIONS ) ) {
			return self::refuse( $number ? 'No more suggestions can be adjusted today. Try again tomorrow.' : 'No more suggestions can be made today. Try again tomorrow.' );
		}

		$old = $number ? self::adjustable( $number, $name, $args, $user_id ) : null;
		if ( \is_wp_error( $old ) ) {
			return $old;
		}

		$result = self::run( $name, $args, $user_id );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! self::review_shows_it( $result ) ) {
			\delete_transient( ToolExecutor::plan_transient_key( $user_id, (string) $result['id'] ) );

			return self::refuse( 'From another app, new or changed blocks must be plain writing: paragraphs, headings, lists, quotes, tables, code, separators and pictures from the media library, with no extra styling, shortcodes or web address alone on a line. Keep other blocks exactly as they are.' );
		}

		$landed = self::land( $result, self::KINDS[ $name ], $user_id, $old );
		if ( ! \is_wp_error( $landed ) ) {
			\update_user_meta( $user_id, self::COUNT_KEY, [ $tally => $made + 1 ] + $count );
		}

		return $landed;
	}

	/**
	 * The suggestion a call may replace: the person's own, made by this app, still waiting, and
	 * of the same kind for the same post.
	 *
	 * @param int                  $number  The number the app gave.
	 * @param string               $name    Tool.
	 * @param array<string, mixed> $args    Arguments.
	 * @param int                  $user_id Who the app is signed in as.
	 * @return array<string, mixed>|\WP_Error As OutsideSuggestion::find() gives it, or why not.
	 */
	private static function adjustable( int $number, string $name, array $args, int $user_id ): array|\WP_Error {
		$old = OutsideSuggestion::find( $number, $user_id );
		if ( null === $old || self::app_id() !== $old['app'] ) {
			return self::refuse( 'There is no suggestion from this app with that number to adjust. Leave out replaces to make a new one.' );
		}

		$status = OutsideSuggestion::state( $old, $user_id )['status'];
		if ( 'approved' === $status ) {
			return self::refuse( 'That suggestion has been approved already. Read what is saved now and suggest a new change.' );
		}
		if ( 'changed' === $status ) {
			return self::refuse( 'The person has changed that suggestion in Plume since. They finish it there.' );
		}
		if ( 'waiting' !== $status ) {
			return self::refuse( 'That suggestion no longer waits. Leave out replaces to make a new one.' );
		}
		if ( self::KINDS[ $name ] !== $old['kind'] || (int) ( $args['post_id'] ?? 0 ) !== $old['post'] ) {
			return self::refuse( 'replaces only adjusts a suggestion for the same post or page, made with the same tool.' );
		}

		return $old;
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
	 * Give a suggestion a chat of its own, with the review chat would show for it. A newer
	 * version goes into the same chat, and the one before it is forgotten.
	 *
	 * @param array<string, mixed>      $result  The waiting plan, or the held page change.
	 * @param string                    $kind    One of KINDS.
	 * @param int                       $user_id Who it is for.
	 * @param array<string, mixed>|null $old     The version this replaces, if any.
	 * @return array<string, mixed>|\WP_Error What the app is told.
	 */
	private static function land( array $result, string $kind, int $user_id, ?array $old ): array|\WP_Error {
		$change  = (string) ( $result['change'] ?? '' );
		$post_id = (int) ( $result['post_id'] ?? 0 );
		$title   = (string) ( $result['new_title'] ?? $result['title'] ?? '' );
		if ( '' === $title ) {
			$title = \html_entity_decode( \get_the_title( $post_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$app = self::app_name( $user_id );

		$meta = [ TurnPersister::READ_OTHERS_KEY => true ];
		$kept = null;
		if ( '' === $change ) {
			$until = \time() + ToolExecutor::plan_lifetime( $result );
		} else {
			$kept                       = KeptChange::find( $change, $user_id, $post_id );
			$until                      = (int) ( $kept['until'] ?? \time() );
			$meta[ EditCard::META_KEY ] = EditCard::make( $post_id, $title, '' ) + [ 'change' => $change ];
		}
		$version = '' === $change ? (string) $result['id'] : $change;

		$meta[ OutsideSuggestion::META_KEY ] = [
			'version' => $version,
			'kind'    => $kind,
			'post'    => $post_id,
			'until'   => $until,
			'app'     => self::app_id(),
		];

		$chats   = new ConversationStore();
		$chat_id = null === $old ? $chats->create( $app . ': ' . \mb_substr( PlainText::line( $title ), 0, 80 ) ) : $old['number'];
		$message = $chat_id ? $chats->add_message( $chat_id, 'assistant', self::line( $app, $until, $user_id, null !== $old ), '', 0, $meta ) : 0;
		if ( ! $message ) {
			if ( $chat_id && null === $old ) {
				$chats->delete( $chat_id );
			}
			return self::refuse( 'The suggestion could not be saved.' );
		}
		// Where its reply is, so that saving it can be told to the app.
		$at = [
			'chat'    => $chat_id,
			'message' => (int) $message,
		];
		if ( '' === $change ) {
			TurnPersister::remember_plan( $user_id, $chat_id, (int) $message, $result );
			$key  = ToolExecutor::plan_transient_key( $user_id, $version );
			$plan = \get_transient( $key );
			if ( \is_array( $plan ) ) {
				\set_transient( $key, [ 'outside' => $at ] + $plan, ToolExecutor::plan_lifetime( $plan ) );
			}
		} elseif ( null !== $kept ) {
			KeptChange::update( $change, [ 'outside' => $at ] + $kept );
		}
		if ( null !== $old ) {
			OutsideSuggestion::forget( $old, $user_id );
			$chats->note_activity( $chat_id, $user_id );
		}

		$told = [
			'status'      => 'waiting_for_review',
			'suggestion'  => $chat_id,
			'version'     => $version,
			'review_url'  => OutsideSuggestion::review_url( $chat_id ),
			'waits_until' => \wp_date( DATE_ATOM, $until ),
			'note'        => 'Give the person this link to review and approve the suggestion.',
		];
		if ( '' !== $change ) {
			return $told;
		}

		// The words that really wait, so that the app shows those and not what it meant to send.
		return [
			'note'    => OutsideCard::offered()
				? 'Plume shows the person a card here with this change, where they can approve or discard it. Do not repeat the text. If they see no card, give them the link.'
				: 'Show the person this title and text as they are, with the link to review and approve them.',
			'title'   => $title,
			'content' => (string) ( $result['new_content'] ?? $result['content'] ?? '' ),
		] + $told;
	}

	/**
	 * The fixed line each version of a suggestion has in its chat.
	 *
	 * @param string $app      The app's name.
	 * @param int    $until    When the suggestion stops waiting.
	 * @param int    $user_id  Whose language to use.
	 * @param bool   $adjusted Whether this version replaces one above it.
	 * @return string
	 */
	private static function line( string $app, int $until, int $user_id, bool $adjusted ): string {
		$switched = \switch_to_user_locale( $user_id );
		$format   = (string) \get_option( 'time_format' );
		if ( \wp_date( 'Y-m-d', $until ) !== \wp_date( 'Y-m-d' ) ) {
			$format = \get_option( 'date_format' ) . ' ' . $format;
		}
		$line = \sprintf(
			$adjusted
				/* translators: 1: name of the AI app, for example "Claude Desktop". 2: a time, or a date and time. */
				? \__( '%1$s has adjusted this. Approve it by %2$s.', 'plume' )
				/* translators: 1: name of the AI app, for example "Claude Desktop". 2: a time, or a date and time. */
				: \__( '%1$s suggests this. Approve it by %2$s.', 'plume' ),
			$app,
			\wp_date( $format, $until )
		);
		if ( $switched ) {
			\restore_previous_locale();
		}

		return $line;
	}

	/**
	 * Which application password the app signed in with.
	 *
	 * @since NEXT_VERSION
	 * @return string '' when it used none.
	 */
	public static function app_id(): string {
		return (string) \rest_get_authenticated_app_password();
	}

	/**
	 * What the person called the password the app signed in with, as words only: the app can
	 * suggest it, and the chat would draw a link or an address written there.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id Who it belongs to.
	 * @return string
	 */
	public static function app_name( int $user_id ): string {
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
