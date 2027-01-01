<?php
/**
 * REST controller for executing or dismissing pending AI-proposed plans.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\RestApi;
use Plume\DB\ConversationStore;
use Plume\PageEdit\PageChangeRequest;
use Plume\Telemetry\Telemetry;
use Plume\Tools\OutsideSuggestion;
use Plume\Tools\PlanApplier;
use Plume\Tools\PlanChanges;
use Plume\Tools\PostSaver;
use Plume\Tools\PostWriter;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolExecutor;
use Plume\Tools\UnseenBlocks;

/**
 * REST controller for pending plan execution.
 *
 * Route:
 *   POST   /plume/v1/plans/{id}/execute — execute an AI-proposed plan (create or update post).
 *   GET    /plume/v1/plans/{id}/preview (say what executing it would change; the site is not changed).
 *   DELETE /plume/v1/plans/{id}         — discard a pending plan without executing it.
 *
 * Plans are stored as WordPress transients keyed by user ID + plan ID, ensuring
 * only the owning user can execute them. Transients expire after one hour.
 */
class PlansRestController {

	/**
	 * Applies a plan to the site, shared with the assistant's approve-all path.
	 *
	 * @since 2.5.0
	 * @var PlanApplier
	 */
	private PlanApplier $applier;

	/**
	 * Where the person approves, for the count of approved suggestions.
	 *
	 * @var string
	 */
	private string $approved_on;

	/**
	 * Inject dependencies for plan execution.
	 *
	 * @since 1.8.0
	 * @since 1.9.0 Replaced the ToolExecutor dependency with PostWriter.
	 * @since NEXT_VERSION Takes where the person approves.
	 * @param PostWriter $post_writer PostWriter service for create/update operations.
	 * @param string     $approved_on `plume` for its own review, or `card` for the card in an AI app.
	 */
	public function __construct(
		PostWriter $post_writer,
		string $approved_on = 'plume',
	) {
		$this->applier     = new PlanApplier( $post_writer );
		$this->approved_on = $approved_on;
	}

	/**
	 * Register the /plans REST route.
	 *
	 * @since 1.8.0
	 * @since 2.6.0 Adds the read-only preview route.
	 * @return void
	 */
	public function register_routes(): void {
		RestApi::register(
			'/plans/(?P<id>[a-f0-9]+)/execute',
			[ $this, 'check_execute_permission' ],
			[
				'methods'  => \WP_REST_Server::CREATABLE,
				'callback' => [ $this, 'execute_in_turn' ],
				'args'     => [
					'id'             => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					],
					'title'          => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'outline'        => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					],
					'content'        => [
						'type'              => 'string',
						'sanitize_callback' => [ PostSaver::class, 'validate_draft_text' ],
					],
					'changes'        => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					],
					'new_content'    => [
						'type'              => 'string',
						'sanitize_callback' => [ PostSaver::class, 'validate_draft_text' ],
					],
					'new_title'      => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'status'         => [
						'type' => 'string',
						'enum' => [ 'draft', 'publish', 'pending', 'future' ],
					],
					// Edits to the four SEO fields, read only for a plan of SEO details.
					'meta_title'     => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'og_description' => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'excerpt'        => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					],
					'alt_text'       => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					// Set this kind of change to "approve all" in the site's permission list (administrators only).
					'always_allow'   => [
						'type'    => 'boolean',
						'default' => false,
					],
					// Local date and time in the site's time zone; read only with status 'future'.
					'post_date'      => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		// Whoever may see the preview is exactly who may apply the plan.
		RestApi::register(
			'/plans/(?P<id>[a-f0-9]+)/preview',
			[ $this, 'check_execute_permission' ],
			[
				// POST carries the body of a new post the person has edited, too long for an address.
				'methods'  => \WP_REST_Server::READABLE . ', ' . \WP_REST_Server::CREATABLE,
				'callback' => [ $this, 'preview_plan' ],
				'args'     => [
					'id'      => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					],
					'content' => [
						'type'              => 'string',
						'sanitize_callback' => [ PostSaver::class, 'validate_draft_text' ],
					],
					// Read by the permission check, which refuses a status the user may not set.
					'status'  => [
						'type' => 'string',
						'enum' => [ 'draft', 'publish', 'pending', 'future' ],
					],
					// Sent by the editor, which is about to take the body.
					'keep'    => [
						'type' => 'boolean',
					],
				],
			]
		);

		RestApi::register(
			'/plans/(?P<id>[a-f0-9]+)',
			RestApi::require_cap( 'edit_posts' ),
			[
				'methods'  => \WP_REST_Server::DELETABLE,
				'callback' => [ $this, 'dismiss_in_turn' ],
				'args'     => [
					'id' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					],
				],
			]
		);
	}

	/**
	 * The execute route: execute_plan(), one at a time for this person.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Incoming REST request with plan ID in path.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function execute_in_turn( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->in_turn( fn() => $this->execute_plan( $request ) );
	}

	/**
	 * The discard route: dismiss_plan(), one at a time for this person.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Incoming REST request with plan ID in path.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dismiss_in_turn( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->in_turn( fn() => $this->dismiss_plan( $request ) );
	}

	/**
	 * Answer a request while nothing else changes what waits for this person.
	 *
	 * @param callable $answer Gives the response or why not.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function in_turn( callable $answer ): \WP_REST_Response|\WP_Error {
		$done = PageChangeRequest::reviewing( static fn(): array => [ 'done' => $answer() ] );

		return \is_wp_error( $done ) ? $done : $done['done'];
	}

	/**
	 * Execute a pending plan by creating or updating a post.
	 *
	 * @since 1.8.0
	 * @since 2.3.0 Records the change on the chat message that carried the plan.
	 * @since 2.4.0 The request may choose status 'future' with a `post_date` to schedule the post.
	 * @since 2.6.0 The reply carries `not_saved` when fields were left out.
	 * @since NEXT_VERSION The reply carries `post_action`, as hydrated for a chat message.
	 * @param \WP_REST_Request $request Incoming REST request with plan ID in path.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function execute_plan( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$user_id = \get_current_user_id();
		$plan_id = $request->get_param( 'id' );

		$plan = $this->load_plan( $user_id, (string) $plan_id );
		if ( $plan instanceof \WP_Error ) {
			return $plan;
		}

		$is_seo = 'seo' === ( $plan['plan_type'] ?? '' );

		// Merge request-body overrides so users can edit the plan before confirming.
		// 'outline'/'content' are only meaningful for create plans; they are harmlessly ignored by PlanApplier for update plans.
		// A plan of SEO details takes only its own four fields, never a title, body or status.
		$editable = $is_seo
			? ToolPermissions::SEO_FIELDS
			: [ 'title', 'outline', 'content', 'changes', 'new_content', 'new_title' ];
		foreach ( $editable as $field ) {
			$val = $request->get_param( $field );
			if ( null !== $val ) {
				$plan[ $field ] = $val;
			}
		}

		if ( ! $is_seo ) {
			$status_override = $request->get_param( 'status' );
			if ( null !== $status_override ) {
				$plan['post_status'] = $status_override;
			}

			// A schedule only ever comes from this request, made by the signed-in user.
			// A date on the stored plan is never trusted, so nothing the model proposed
			// can choose when a post goes live.
			unset( $plan['post_date'] );
			$date_override = $request->get_param( 'post_date' );
			if ( null !== $date_override ) {
				$plan['post_date'] = $date_override;
			}
		}

		// Worked out before the change, because applying it can change whether the post is live.
		$always_allow = true === (bool) $request->get_param( 'always_allow' ) ? ToolPermissions::actions_for_plan( $plan ) : [];

		$result = $this->applier->apply( $plan, $user_id );

		if ( isset( $result['error'] ) ) {
			return $this->applier_error( $result );
		}

		\delete_transient( ToolExecutor::plan_transient_key( $user_id, $plan_id ) );
		if ( ! empty( $plan['outside'] ) ) {
			Telemetry::record( 'suggestion_approved', [ 'where' => $this->approved_on ] );
		}

		// So the reply that proposed the plan still offers next steps after a reload.
		$action = match ( $plan['plan_type'] ?? 'create' ) {
			'update' => ChatPostActions::POST_UPDATED,
			'seo'    => ChatPostActions::SEO_APPLIED,
			default  => ChatPostActions::POST_CREATED,
		};
		// SEO details where every field was refused changed nothing, so nothing is recorded.
		if ( ! $is_seo || [] !== $result['updated'] ) {
			ChatPostActions::record_plan_executed( $this->make_store(), $user_id, (string) $plan_id, $action, (int) $result['post_id'], $result['revisions'] ?? null, ! empty( $result['contact_changed'] ) );
		}

		$response = [
			'post_id'  => $result['post_id'],
			'edit_url' => \get_edit_post_link( $result['post_id'], 'raw' ),
			'status'   => $result['status'] ?? $plan['post_status'] ?? 'draft',
		];
		// The next steps are worked out from this, as they are for a reloaded reply.
		$changed = ChatPostActions::hydrate(
			[
				[
					'action'    => $action,
					'post_id'   => (int) $result['post_id'],
					'revisions' => $result['revisions'] ?? null,
				] + ( empty( $result['contact_changed'] ) ? [] : [ 'contact' => true ] ),
			],
			$user_id
		);
		if ( [] !== $changed ) {
			$response['post_action'] = $changed[0];
		}
		if ( $is_seo ) {
			// Lets the card say which fields were saved and which were not, and why.
			$response['updated'] = $result['updated'];
			$response['skipped'] = $result['skipped'];
		}
		$not_saved = PlanChanges::not_saved_message( $result['skipped_fields'] ?? [] );
		if ( '' !== $not_saved ) {
			$response['not_saved'] = $not_saved;
		}

		// Only after the change went through, so a refused plan never changes the list. The
		// permission callback has already checked that this user may change it.
		if ( [] !== $always_allow ) {
			foreach ( $always_allow as $permission ) {
				// Something the site owner has switched off stays off; only the settings list turns it back on.
				if ( ! ToolPermissions::is_off( $permission ) ) {
					ToolPermissions::set( $permission, ToolPermissions::MODE_ALLOW );
				}
			}
			$response['permissions'] = ToolPermissions::all();
		}

		return new \WP_REST_Response( $response, 200 );
	}

	/**
	 * Say what executing a pending plan would change.
	 *
	 * Nothing on the site changes. For an update, what the person is being shown is noted on
	 * their stored plan (which also keeps it for another hour), so a later change can be told apart.
	 *
	 * @since 2.6.0
	 * @since NEXT_VERSION Takes the edited body of a new post as `content`, and says for a new post
	 *                     where to see it in the theme and what it links to (see DraftPage::view()).
	 *                     For a change to a post, `saves` is the body applying would store.
	 * @param \WP_REST_Request $request Incoming REST request with plan ID in path.
	 * @param bool             $note    False for a view nothing can be approved from, which leaves
	 *                                  the stored plan as it is. The route always notes.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview_plan( \WP_REST_Request $request, bool $note = true ): \WP_REST_Response|\WP_Error {
		$user_id = \get_current_user_id();
		$plan    = $this->load_plan( $user_id, (string) $request->get_param( 'id' ) );
		if ( $plan instanceof \WP_Error ) {
			return $plan;
		}

		$content = $request->get_param( 'content' );
		if ( null !== $content ) {
			$plan['content'] = $content;
		}

		$preview = $this->applier->preview( $plan, $user_id );
		if ( isset( $preview['error'] ) ) {
			return $this->applier_error( $preview );
		}

		if ( $note && isset( $preview['seen_state'] ) ) {
			$key = ToolExecutor::plan_transient_key( $user_id, (string) $request->get_param( 'id' ) );
			// The plan may have been discarded or replaced since this request first read it.
			PageChangeRequest::read_afresh();
			$stored = \get_transient( $key );
			// Only the baseline is added: the draft text sent for this preview is not part of
			// the plan. A plan cancelled while the preview was being worked out stays cancelled.
			if ( \is_array( $stored ) ) {
				$stored['seen_state'] = $preview['seen_state'];
				\set_transient( $key, $stored, HOUR_IN_SECONDS );
				// Or a late approval is not recorded on its chat.
				ChatPostActions::extend_plan_message( $user_id, (string) $request->get_param( 'id' ), HOUR_IN_SECONDS );
			}
		}
		unset( $preview['seen_state'] );

		if ( 'create' === ( $plan['plan_type'] ?? 'create' ) && 'post' === ( $plan['post_type'] ?? 'post' ) ) {
			$preview += DraftPage::view( (string) $request->get_param( 'id' ), $plan, (string) $preview['proposed'] );
			// The theme view draws the stored draft, not a text the person has edited since.
			if ( null !== $content ) {
				$preview['draft_url'] = '';
			}
		}

		if ( 'update' === ( $plan['plan_type'] ?? '' ) && 'post' === ( $preview['post']['type'] ?? '' ) && DraftPage::enabled() ) {
			$preview += DraftPage::change_view( (string) $request->get_param( 'id' ), $plan, (string) $preview['proposed'] );
		}

		// The body as saving would store it, for the editor to put in place unsaved. It is taken
		// before the lines below are added, which only the person reads.
		if ( 'update' === ( $plan['plan_type'] ?? '' ) && 'post' === ( $preview['post']['type'] ?? '' ) ) {
			$preview['saves'] = (string) $preview['proposed'];
			// Autosave writes a draft in place, and core keeps no copy of a post never saved twice.
			if ( $request->get_param( 'keep' ) ) {
				\wp_save_post_revision( (int) $plan['post_id'] );
				if ( ! empty( $plan['outside'] ) ) {
					// Only a title the review lists as changed, or the old one would read as saved already.
					$titled = \in_array( 'title', \array_column( $preview['changes'], 'field' ), true );
					OutsideSuggestion::note_opened( $plan, $preview['post']['content'], $preview['saves'], $titled ? ( $preview['saves_title'] ?? null ) : null );
				}
			}
		}

		// Last, because it is what the person reads, not what saving would store.
		$preview['proposed'] = UnseenBlocks::named( (string) $preview['proposed'] );
		if ( isset( $preview['post'] ) ) {
			$preview['post']['content'] = UnseenBlocks::named( (string) $preview['post']['content'] );
		}

		return new \WP_REST_Response( $preview, 200 );
	}

	/**
	 * Discard a pending plan without executing it.
	 *
	 * Called by the review drawer before requesting a revision — otherwise the
	 * superseded plan's transient stays executable for up to an hour — and when
	 * the drawer is dismissed without applying. Deleting an already-expired or
	 * unknown transient is a no-op, so this is safe to call idempotently.
	 *
	 * @since 1.12.0
	 * @param \WP_REST_Request $request Incoming REST request with plan ID in path.
	 * @return \WP_REST_Response
	 */
	public function dismiss_plan( \WP_REST_Request $request ): \WP_REST_Response {
		$user_id = \get_current_user_id();
		$plan_id = $request->get_param( 'id' );

		\delete_transient( ToolExecutor::plan_transient_key( $user_id, $plan_id ) );
		ChatPostActions::forget_plan_message( $user_id, (string) $plan_id );

		return new \WP_REST_Response( null, 204 );
	}

	/**
	 * Authorise execution against the post type and status the plan actually targets.
	 *
	 * `edit_posts` is the 'post' post type's edit capability, so on its own it would
	 * let a Contributor create a page or publish content. The plan's post type and
	 * post ID live in the transient rather than the request, so the plan is loaded
	 * here and the real capabilities checked before the handler runs.
	 *
	 * A missing or expired plan returns true so that execute_plan() can emit its
	 * existing 404 — a plan the caller cannot see must not become a 403.
	 *
	 * @since 1.13.2
	 * @param \WP_REST_Request $request Incoming REST request with plan ID in path.
	 * @return bool|\WP_Error True when permitted; WP_Error with 403 status otherwise.
	 */
	public function check_execute_permission( \WP_REST_Request $request ): bool|\WP_Error {
		// The coarse gate every plan route shares; the rest asks what this plan would do.
		$coarse = ( RestApi::require_cap( 'edit_posts' ) )();
		if ( true !== $coarse ) {
			return $coarse;
		}

		if ( true === (bool) $request->get_param( 'always_allow' ) && ! ToolPermissions::may_change_list() ) {
			return $this->forbidden( 'rest_forbidden', \__( 'Only an administrator can change what the assistant may do without asking.', 'plume' ) );
		}

		$user_id = \get_current_user_id();
		$plan    = \get_transient( ToolExecutor::plan_transient_key( $user_id, (string) $request->get_param( 'id' ) ) );
		if ( ! is_array( $plan ) ) {
			return true;
		}

		if ( 'seo' === ( $plan['plan_type'] ?? '' ) ) {
			return $this->check_seo_permission( $request, $plan );
		}

		$status_override = $request->get_param( 'status' );
		$status          = (string) ( $status_override ?? $plan['post_status'] ?? 'draft' );

		if ( 'update' !== ( $plan['plan_type'] ?? 'create' ) ) {
			return $this->always_allow_refusal( $request, $plan ) ?? self::create_refusal( $plan, $status ) ?? true;
		}

		$post_id = \absint( $plan['post_id'] ?? 0 );
		$post    = 0 !== $post_id ? \get_post( $post_id ) : null;
		if ( null === $post ) {
			return true;
		}

		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return $this->forbidden( 'rest_forbidden', \__( 'Sorry, you are not allowed to edit this content.', 'plume' ) );
		}

		return $this->always_allow_refusal( $request, $plan ) ?? self::change_refusal( $post->post_type, $plan, $status ) ?? true;
	}

	/**
	 * Why the current user may not make the new content a plan describes.
	 *
	 * @since NEXT_VERSION
	 * @param array  $plan   Stored plan of a new post.
	 * @param string $status Status it would be saved with.
	 * @return \WP_Error|null A 403, or null when they may.
	 */
	public static function create_refusal( array $plan, string $status ): ?\WP_Error {
		$post_type = \sanitize_key( $plan['post_type'] ?? 'post' );
		if ( ! ToolPermissions::may_create( $post_type ) ) {
			return self::forbidden( 'rest_forbidden', \__( 'Sorry, you are not allowed to create content of this type.', 'plume' ) );
		}

		return self::change_refusal( $post_type, $plan, $status );
	}

	/**
	 * What the site's settings and the user's role say about any change to content.
	 *
	 * @since NEXT_VERSION Public, so that nothing is drawn for a change that may not be applied.
	 * @param string $post_type Post type.
	 * @param array  $plan      Stored plan.
	 * @param string $status    Status it would be saved with.
	 * @return \WP_Error|null A 403, or null when allowed.
	 */
	public static function change_refusal( string $post_type, array $plan, string $status ): ?\WP_Error {
		// A card made before the site owner switched this kind of change off must not get around it.
		if ( ToolPermissions::is_off( ToolPermissions::action_for_plan( $plan ) ) ) {
			return self::forbidden( 'rest_action_switched_off', \__( 'This kind of change is switched off in the Plume settings.', 'plume' ) );
		}

		// The site owner can switch publishing from chat off altogether; the card honours that too.
		if ( ToolPermissions::publishing_is_off( $status ) ) {
			return self::forbidden( 'rest_publish_switched_off', \__( 'Publishing and scheduling from chat is switched off in the Plume settings.', 'plume' ) );
		}

		// Scheduling makes the post public later, so it needs the publish capability too.
		if ( \in_array( $status, ToolPermissions::PUBLIC_STATUSES, true ) && ! ToolPermissions::may_publish( $post_type ) ) {
			return self::forbidden( 'rest_cannot_publish', \__( 'Sorry, you are not allowed to publish this content.', 'plume' ) );
		}

		return null;
	}

	/**
	 * Authorise a plan of SEO details.
	 *
	 * The user must be able to edit the post, and the site must not have switched SEO changes
	 * off. There is no publish check: the details do not change what the post says or whether it is live.
	 * PlanApplier checks the same things again, for every caller.
	 *
	 * @since 2.5.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @param array            $plan    Stored plan of type 'seo'.
	 * @return bool|\WP_Error True when permitted; WP_Error with 403 status otherwise.
	 */
	private function check_seo_permission( \WP_REST_Request $request, array $plan ): bool|\WP_Error {
		$post_id = \absint( $plan['post_id'] ?? 0 );
		if ( 0 === $post_id || null === \get_post( $post_id ) ) {
			// Let execute_plan() answer with its own "post gone" conflict.
			return true;
		}

		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return $this->forbidden( 'rest_forbidden', \__( 'Sorry, you are not allowed to edit this content.', 'plume' ) );
		}

		if ( ToolPermissions::is_off( ToolPermissions::SEO_META ) ) {
			return $this->forbidden( 'rest_action_switched_off', \__( 'This kind of change is switched off in the Plume settings.', 'plume' ) );
		}

		return $this->always_allow_refusal( $request, $plan ) ?? true;
	}

	/**
	 * Refuse an "Always allow" that would switch on something the site owner has switched off.
	 *
	 * @since 2.5.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @param array            $plan    Stored plan.
	 * @return \WP_Error|null A 403, or null when the request does not ask for it or may.
	 */
	private function always_allow_refusal( \WP_REST_Request $request, array $plan ): ?\WP_Error {
		if ( true !== (bool) $request->get_param( 'always_allow' ) ) {
			return null;
		}

		if ( ! empty( $plan['outside'] ) ) {
			return $this->forbidden( 'rest_forbidden', \__( 'A suggestion from another app cannot switch this on. Change it in the Plume settings.', 'plume' ) );
		}

		foreach ( ToolPermissions::actions_for_plan( $plan ) as $permission ) {
			if ( ToolPermissions::is_off( $permission ) ) {
				return $this->forbidden( 'rest_action_switched_off', \__( 'This is switched off in the Plume settings. Switch it on there first.', 'plume' ) );
			}
		}
		return null;
	}

	/**
	 * Conversation store; overridable in tests.
	 *
	 * @since 2.3.0
	 * @return ConversationStore
	 */
	protected function make_store(): ConversationStore {
		return new ConversationStore();
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * The user's pending plan, or the 404 to answer with.
	 *
	 * @since 2.6.0
	 * @param int    $user_id WordPress user ID who owns the plan.
	 * @param string $plan_id Plan ID.
	 * @return array|\WP_Error
	 */
	private function load_plan( int $user_id, string $plan_id ): array|\WP_Error {
		$plan = \get_transient( ToolExecutor::plan_transient_key( $user_id, $plan_id ) );
		if ( ! is_array( $plan ) ) {
			return new \WP_Error(
				'plan_not_found',
				\__( 'This plan has expired or does not exist. Please ask the assistant again.', 'plume' ),
				[ 'status' => 404 ]
			);
		}
		return $plan;
	}

	/**
	 * Turn a PlanApplier refusal into a REST error.
	 *
	 * @since 2.6.0
	 * @param array $result ['error' => string, 'code' => string] from PlanApplier.
	 * @return \WP_Error
	 */
	private function applier_error( array $result ): \WP_Error {
		return new \WP_Error(
			$result['code'],
			$result['error'],
			// A plan that cannot be applied is 422. One whose post moved on is a conflict, 409.
			[ 'status' => PlanApplier::CODE_FAILED === $result['code'] ? 422 : 409 ]
		);
	}

	/**
	 * Build a 403 WP_Error, mirroring core's REST error codes.
	 *
	 * @since 1.13.2
	 * @param string $code    Error code, e.g. rest_forbidden or rest_cannot_publish.
	 * @param string $message Translated, user-facing message.
	 * @return \WP_Error
	 */
	private static function forbidden( string $code, string $message ): \WP_Error {
		return new \WP_Error( $code, $message, [ 'status' => 403 ] );
	}
}
