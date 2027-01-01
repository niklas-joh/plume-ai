<?php
/**
 * The card an AI app draws under a suggested post, where the person can approve it.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

use Plume\Admin\ScreenAssets;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\ChatPostActions;
use Plume\Modules\Chat\PlansRestController;
use Plume\Modules\Chat\TurnPersister;
use Plume\PageEdit\PageChangeRequest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The card is one page the MCP plugin hands the app, and two tools only the card is meant to
 * call: one gives what waits and a code for it, the other approves or discards with that code.
 * Approving goes through the same controller, permission checks and save as Plume's own review.
 *
 * Any app that draws cards is shown what waits, which it sent and could read anyway. Only an app
 * the person has allowed in Settings also gets a code. Neither "the app draws cards" nor
 * "only the card may call this" can be proved, so the code ties a press to what was shown, and
 * the person's choice of app is what trusts it.
 *
 * @since NEXT_VERSION
 */
final class OutsideCard {

	/**
	 * The card's address. Apps keep the page, so a change the old one cannot follow takes a new
	 * number here.
	 *
	 * @since NEXT_VERSION
	 */
	public const URI = 'ui://plume/review-2';

	/**
	 * Meta key of the chat line that says a suggestion was approved or discarded on the card.
	 *
	 * @since NEXT_VERSION
	 */
	public const META_KEY = 'outside_card';

	private const SCRIPT = 'assets/card/index.js';

	private const CODE_SECONDS = 600;

	/**
	 * Whether the app making this call draws cards, and there is one to draw.
	 *
	 * @var bool
	 */
	private static bool $drawn = false;

	/**
	 * Whether the app making this call draws cards and may approve.
	 *
	 * @var bool
	 */
	private static bool $offered = false;

	/**
	 * Whether the card has been built.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function built(): bool {
		return \is_readable( PLUME_DIR . self::SCRIPT );
	}

	/**
	 * Note what the app making a call can do.
	 *
	 * @since NEXT_VERSION
	 * @param object|null $context The MCP plugin's context of the call.
	 * @return void
	 */
	public static function seen( ?object $context ): void {
		$user_id = \get_current_user_id();
		$app     = OutsideServer::app_id();
		$draws   = null !== $context && \method_exists( $context, 'client_capabilities' )
			&& isset( $context->client_capabilities()->extensions->{'io.modelcontextprotocol/ui'} );
		if ( $draws ) {
			OutsideApps::draws_cards( $user_id, $app );
		}
		self::$drawn   = $draws && self::built();
		self::$offered = self::$drawn && OutsideApps::is_allowed( $user_id, $app );
	}

	/**
	 * Whether the app making this call will show the person a card with the suggestion.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function drawn(): bool {
		return self::$drawn;
	}

	/**
	 * Whether the app making this call will show a card the person can approve on.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function offered(): bool {
		return self::$offered;
	}

	/**
	 * The card's page, for the MCP plugin.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, object>
	 */
	public static function resources(): array {
		if ( ! self::built() ) {
			return [];
		}
		$resource = \WP\MCP\Domain\Resources\McpResource::fromArray(
			[
				'uri'        => self::URI,
				'name'       => 'Review',
				'mimeType'   => 'text/html;profile=mcp-app',
				'permission' => [ OutsideServer::class, 'allowed' ],
				'handler'    => static fn(): array => [
					[
						'uri'      => self::URI,
						'mimeType' => 'text/html;profile=mcp-app',
						'text'     => self::html(),
					],
				],
			]
		);

		return \is_wp_error( $resource ) ? [] : [ $resource ];
	}

	/**
	 * The two tools the card calls.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, object>
	 */
	public static function tools(): array {
		if ( ! self::built() ) {
			return [];
		}
		$which = [
			'suggestion' => [ 'type' => 'integer' ],
			'version'    => [ 'type' => 'string' ],
		];
		$press = [
			'code'     => [ 'type' => 'string' ],
			'decision' => [
				'type' => 'string',
				'enum' => [ 'approve', 'discard' ],
			],
		];

		$tools = [];
		foreach ( [
			'show'   => [ 'What the card under a suggestion shows.', $which ],
			'decide' => [ 'What the person pressed on the card. Only the card calls this.', $which + $press ],
		] as $name => [ $description, $properties ] ) {
			$tool = \WP\MCP\Domain\Tools\McpTool::fromArray(
				[
					'name'        => 'plume-card-' . $name,
					'description' => $description,
					'inputSchema' => [
						'type'       => 'object',
						'properties' => $properties,
						'required'   => \array_keys( $properties ),
					],
					'annotations' => [
						'readOnlyHint'    => 'show' === $name,
						'destructiveHint' => 'decide' === $name,
					],
					'meta'        => [ 'ui' => [ 'visibility' => [ 'app' ] ] ],
					'permission'  => [ OutsideServer::class, 'allowed' ],
					'handler'     => static function ( $args = [], $context = null ) use ( $name ) {
						self::seen( $context );

						return 'show' === $name ? self::show( (array) $args ) : self::decide( (array) $args );
					},
				]
			);
			if ( ! \is_wp_error( $tool ) ) {
				$tools[] = $tool;
			}
		}

		return $tools;
	}

	/**
	 * What the card shows now: the suggestion while it waits, and for an allowed app a code for
	 * one press.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $args `suggestion` and `version`.
	 * @return array<string, mixed>|\WP_Error `status` is `waiting`, `review` (it can only be
	 *                                        approved in Plume), `approved`, `discarded`,
	 *                                        `replaced` or `closed`.
	 */
	public static function show( array $args ): array|\WP_Error {
		return self::in_turn(
			static function ( array $found, int $user_id ) use ( $args ): array {
				$card  = [
					'site'       => \html_entity_decode( (string) \get_bloginfo( 'name' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					'review_url' => OutsideSuggestion::review_url( $found['number'] ),
					// What relative addresses in the text are read against.
					'home'       => \home_url( '/' ),
				];
				$state = OutsideSuggestion::state( $found, $user_id );
				if ( ( $args['version'] ?? '' ) !== $found['version'] || 'changed' === $state['status'] ) {
					return $card + [ 'status' => 'replaced' ];
				}
				if ( 'approved' === $state['status'] ) {
					return $card + [ 'status' => 'approved' ] + OutsideSuggestion::saved( $state['post'] );
				}
				if ( 'waiting' !== $state['status'] ) {
					return $card + [ 'status' => 'discarded' === self::pressed( $found ) ? 'discarded' : 'closed' ];
				}
				$key  = ToolExecutor::plan_transient_key( $user_id, $found['version'] );
				$plan = \get_transient( $key );
				$post = $found['post'] ? \get_post( $found['post'] ) : null;
				$now  = $post ? $post->post_status : 'draft';
				$then = (string) ( $plan['post_status'] ?? '' );
				$then = '' === $then ? $now : $then;
				// No new code once the time to approve has passed, however often the card is shown.
				// A button says Publish or Save draft. Anything else is approved in Plume.
				$pressable = (int) $found['until'] >= \time() && \in_array( $then, [ 'publish', 'draft' ], true );
				$may_press = self::$offered && $pressable;

				$request    = self::request( $found['version'] );
				$controller = self::controller();
				$preview    = $controller->check_execute_permission( $request );
				$preview    = \is_wp_error( $preview ) ? $preview : $controller->preview_plan( $request, $may_press );
				if ( \is_wp_error( $preview ) ) {
					return $card + [
						'status'  => 'review',
						'message' => $preview->get_error_message(),
					];
				}

				$preview = $preview->get_data();
				$card   += [
					'title'       => $post ? \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : (string) ( $plan['title'] ?? '' ),
					'post_status' => $now,
					'is_new'      => null === $post,
					'before'      => (string) ( $preview['post']['content'] ?? '' ),
					'after'       => (string) $preview['proposed'],
					'changes'     => $preview['changes'] ?? null,
					'skipped'     => $preview['skipped'] ?? null,
				];
				// Read again: the preview notes on it what the person has been shown.
				$plan = \get_transient( $key );
				if ( ! $may_press || ! \is_array( $plan ) ) {
					// Where all that is missing is the switch in Settings, which only an
					// administrator has, the card says which.
					$switch = $pressable && self::$drawn && ! self::$offered && \current_user_can( 'manage_options' )
						? \WP_Application_Passwords::get_user_application_password( $user_id, OutsideServer::app_id() )
						: null;

					// Its name as Settings has it, so that the person can find the switch.
					return $card + [ 'status' => 'review' ] + ( $switch ? [ 'approve_in' => (string) $switch['name'] ] : [] );
				}

				$code = \wp_generate_password( 32, false );
				unset( $plan['card'] );
				$plan['card'] = [
					'hash'  => self::seal( $code, $plan ),
					'until' => \time() + self::CODE_SECONDS,
				];
				self::keep( $found, $user_id, $plan );

				return $card + [
					'status'   => 'waiting',
					'saves_as' => $then,
					'code'     => $code,
				];
			},
			$args
		);
	}

	/**
	 * Approve or discard what the card showed.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $args `suggestion`, `version`, `code` and `decision`.
	 * @return array<string, mixed>|\WP_Error `status` is `approved`, `discarded`, or `refused`
	 *                                        with nothing changed.
	 */
	public static function decide( array $args ): array|\WP_Error {
		return self::in_turn(
			static function ( array $found, int $user_id ) use ( $args ): array {
				$refused  = [ 'status' => 'refused' ];
				$key      = ToolExecutor::plan_transient_key( $user_id, $found['version'] );
				$plan     = \get_transient( $key );
				$decision = $args['decision'] ?? '';
				// The MCP plugin does not hold the app to the schema, so anything unclear is refused.
				if ( ! self::$offered || ! \in_array( $decision, [ 'approve', 'discard' ], true )
					|| ( $args['version'] ?? '' ) !== $found['version'] || ! isset( $plan['card'] )
					|| 'waiting' !== OutsideSuggestion::state( $found, $user_id )['status'] ) {
					return $refused;
				}

				// A code is good for one try, right or wrong.
				$code = $plan['card'];
				unset( $plan['card'] );
				self::keep( $found, $user_id, $plan );
				if ( $code['until'] < \time() || ! \hash_equals( $code['hash'], self::seal( (string) ( $args['code'] ?? '' ), $plan ) ) ) {
					return $refused;
				}

				$request    = self::request( $found['version'] );
				$controller = self::controller();
				if ( 'discard' === $decision ) {
					$controller->dismiss_plan( $request );
					self::say( $found, $user_id, 'discarded' );

					return [ 'status' => 'discarded' ];
				}

				$done = $controller->check_execute_permission( $request );
				$done = \is_wp_error( $done ) ? $done : $controller->execute_plan( $request );
				if ( \is_wp_error( $done ) ) {
					return $refused + [ 'message' => $done->get_error_message() ];
				}
				self::say( $found, $user_id, 'approved' );

				return [ 'status' => 'approved' ] + OutsideSuggestion::saved( (int) $done->get_data()['post_id'] );
			},
			$args
		);
	}

	/**
	 * What the person pressed on the card for the newest version of a suggestion.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $found As OutsideSuggestion::find() gave it.
	 * @return string `approved`, `discarded` or '' for nothing.
	 */
	public static function pressed( array $found ): string {
		foreach ( $found['replies'] as $reply ) {
			$meta = \json_decode( (string) ( $reply['meta'] ?? '' ), true );
			if ( isset( $meta[ self::META_KEY ] ) ) {
				return (string) $meta[ self::META_KEY ];
			}
		}

		return '';
	}

	/**
	 * Answer about a post this app suggested, in the person's language, while nothing else
	 * changes what waits for them.
	 *
	 * @param callable             $answer Gets the suggestion and the person's ID.
	 * @param array<string, mixed> $args   What the card sent.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function in_turn( callable $answer, array $args ): array|\WP_Error {
		return PageChangeRequest::reviewing(
			static function () use ( $answer, $args ): array|\WP_Error {
				$user_id = \get_current_user_id();
				$found   = OutsideSuggestion::find( (int) ( $args['suggestion'] ?? 0 ), $user_id );
				if ( null === $found || 'page' === $found['kind'] || OutsideServer::app_id() !== $found['app'] ) {
					return new \WP_Error( 'plume_outside_refused', 'There is no suggested post from this app with that number.' );
				}

				$switched = \switch_to_user_locale( $user_id );
				try {
					return $answer( $found, $user_id );
				} finally {
					if ( $switched ) {
						\restore_previous_locale();
					}
				}
			}
		);
	}

	/**
	 * What a code stands for: this person's app, and the plan as it was shown.
	 *
	 * @param string               $code The code.
	 * @param array<string, mixed> $plan The waiting plan, without its code.
	 * @return string
	 */
	private static function seal( string $code, array $plan ): string {
		return \wp_hash( $code . '|' . OutsideServer::app_id() . '|' . \serialize( $plan ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only hashed, never read back.
	}

	/**
	 * Store a waiting plan again, for as long as it was given.
	 *
	 * @param array<string, mixed> $found   The suggestion.
	 * @param int                  $user_id Whose it is.
	 * @param array<string, mixed> $plan    Its plan.
	 * @return void
	 */
	private static function keep( array $found, int $user_id, array $plan ): void {
		$seconds = \max( (int) $found['until'] - \time(), self::CODE_SECONDS );
		\set_transient( ToolExecutor::plan_transient_key( $user_id, $found['version'] ), $plan, $seconds );
		ChatPostActions::extend_plan_message( $user_id, $found['version'], $seconds );
	}

	/**
	 * Say in the suggestion's chat what was pressed, and on which app.
	 *
	 * @param array<string, mixed> $found   The suggestion.
	 * @param int                  $user_id Whose it is.
	 * @param string               $pressed `approved` or `discarded`.
	 * @return void
	 */
	private static function say( array $found, int $user_id, string $pressed ): void {
		$chats = new ConversationStore();
		$chats->add_message(
			$found['number'],
			'assistant',
			\sprintf(
				'approved' === $pressed
					/* translators: %s: name of the AI app, for example "Claude Desktop". */
					? \__( 'Approved from %s.', 'plume' )
					/* translators: %s: name of the AI app, for example "Claude Desktop". */
					: \__( 'Discarded from %s.', 'plume' ),
				OutsideServer::app_name( $user_id )
			),
			'',
			0,
			[
				TurnPersister::READ_OTHERS_KEY => true,
				self::META_KEY                 => $pressed,
			]
		);
		$chats->note_activity( $found['number'], $user_id );
	}

	/**
	 * A request for a waiting plan.
	 *
	 * @param string $plan_id The waiting plan.
	 * @return \WP_REST_Request A request as Plume's own review would send it.
	 */
	private static function request( string $plan_id ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'id', $plan_id );

		return $request;
	}

	/**
	 * The controller behind Plume's own review.
	 *
	 * @return PlansRestController
	 */
	private static function controller(): PlansRestController {
		return new PlansRestController( new PostWriter( new ToolRegistry() ), 'card' );
	}

	/**
	 * The card as one page that loads nothing, with its words in the person's language.
	 *
	 * @return string
	 */
	private static function html(): string {
		$switched = \switch_to_user_locale( \get_current_user_id() );
		// Registered only so that WordPress can find the translations of the built file.
		\wp_register_script( 'plume-card', PLUME_URL . self::SCRIPT, [], PLUME_VERSION, true );
		$words = \load_script_textdomain( 'plume-card', 'plume', PLUME_DIR . 'languages' );
		$open  = '<!DOCTYPE html><html lang="' . \esc_attr( (string) \get_bloginfo( 'language' ) ) . '" dir="' . ( \is_rtl() ? 'rtl' : 'ltr' ) . '">';
		if ( $switched ) {
			\restore_previous_locale();
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Plume's own built files.
		$css    = (string) \file_get_contents( PLUME_DIR . 'assets/card/index.css' );
		$script = (string) \file_get_contents( PLUME_DIR . self::SCRIPT );
		// phpcs:enable
		$script = self::libraries( ScreenAssets::asset( 'card' )['dependencies'] ) . $script;

		return $open . '<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><style>'
			. \str_replace( '</style', '<\/style', $css ) . '</style></head><body><div id="plume-card"></div><script>window.plumeCardWords='
			. \str_replace( '</', '<\/', $words ? $words : 'null' ) . ';</script><script>'
			. \str_replace( '</script', '<\/script', $script ) . '</script></body></html>';
	}

	/**
	 * WordPress's own copies of what the card is built on, React among them, each after what it
	 * needs, so that they can go into the page.
	 *
	 * @param string[] $handles Script handles the built card asks for.
	 * @return string
	 */
	private static function libraries( array $handles ): string {
		$scripts = \wp_scripts();
		$code    = [];
		$add     = static function ( string $handle ) use ( &$add, &$code, $scripts ): void {
			$script = $scripts->registered[ $handle ] ?? null;
			if ( null === $script || isset( $code[ $handle ] ) ) {
				return;
			}
			\array_map( $add, $script->deps );
			$src = (string) $script->src;
			// WordPress's own are registered by path, one replaced by a plugin by address.
			$path = \str_starts_with( $src, '/' )
				? ABSPATH . \ltrim( $src, '/' )
				: \str_replace( \plugins_url(), WP_PLUGIN_DIR, $src );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local script file.
			$code[ $handle ] = \is_readable( $path ) ? (string) \file_get_contents( $path ) : '';
		};
		\array_map( $add, $handles );

		return \implode( ";\n", $code ) . ";\n";
	}
}
