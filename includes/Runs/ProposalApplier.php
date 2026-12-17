<?php
/**
 * Applies a proposal a background run made, as the person who approved it.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Runs;

use Plume\Tools\PlanApplier;
use Plume\Tools\PostTypeCaps;
use Plume\Tools\PostWriter;
use Plume\Tools\ScheduleDate;
use Plume\Tools\ToolArguments;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolGate;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one place a proposal becomes a change to the site.
 *
 * Applying runs every check again, as the approver, whatever was true when the run proposed it:
 * the run must not have been cancelled or failed, the tool gate must let the approver make the
 * call, the site's publishing switch is honoured, and an edit is refused when the post changed
 * since the run read it. The change itself goes through PlanApplier and PostWriter, the same code
 * the chat's approval card uses, so the post type's own capabilities are checked there.
 *
 * Only two tools can be applied, because only these carry everything a change needs:
 *  - `plan_post` creates a post. Title, content, status (draft, pending or publish), post type and
 *    meta fields come from the stored arguments. Nothing in them can choose a date. A date comes only
 *    from the proposal's context (`scheduled_for`, a local date and time the skill's step collected),
 *    and makes the post a scheduled one: status `future` at that time, whatever status the arguments named.
 *  - `submit_post_content` replaces the body of a post. The post's version when the run read it
 *    (`base_hash`) comes from the server, never from the stored arguments, and an edit with no
 *    version is not applied. Title, status and meta changes of an edit are not supported: a skill
 *    proposes the rewritten body alone. A `plan_update` proposal is not applicable here either: it
 *    carries a summary and optional title and status changes that this applier does not apply.
 * Any other proposal can be read and rejected but not applied here yet.
 *
 * A post created from a proposal belongs to the person who approved it, as PostWriter sets it.
 *
 * @since NEXT_VERSION
 */
final class ProposalApplier {

	/**
	 * No such proposal.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_NOT_FOUND = 'proposal_not_found';

	/**
	 * Already decided.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_NOT_WAITING = 'proposal_not_waiting';

	/**
	 * The run that made it was cancelled or failed.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_RUN_ENDED = 'proposal_run_ended';

	/**
	 * This kind of proposal cannot be applied from the inbox.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_NOT_APPLICABLE = 'proposal_not_applicable';

	/**
	 * The post changed after the run read it.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_STALE = 'proposal_stale';

	/**
	 * Publishing is switched off for this person.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_PUBLISHING_OFF = 'proposal_publishing_off';

	/**
	 * The tool layer refused the change.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_REFUSED = 'proposal_refused';

	/**
	 * Someone else decided it first.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_ALREADY_TAKEN = 'proposal_already_taken';

	/**
	 * The date a post was proposed for has passed, or is too close to schedule.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_DATE_PASSED = 'proposal_date_passed';

	/**
	 * A date cannot be used: it does not exist on this site's clock, or it is too close or too far ahead to move a post to.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_DATE_INVALID = 'proposal_date_invalid';

	/**
	 * The person may not publish or schedule this kind of post.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_FORBIDDEN = 'proposal_forbidden';

	/**
	 * Statuses a created post may be given.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	private const CREATE_STATUSES = [ 'draft', 'pending', 'publish' ];

	/**
	 * Tools that can be applied.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	public const APPLICABLE_TOOLS = [ 'plan_post', 'submit_post_content' ];

	/**
	 * Build the applier.
	 *
	 * @since NEXT_VERSION
	 * @param RunStore          $store    Where proposals are kept.
	 * @param ToolRegistry|null $registry Tools. Built when omitted.
	 * @param PlanApplier|null  $applier  Writes the change. Built when omitted.
	 */
	public function __construct( private RunStore $store = new RunStore(), private ?ToolRegistry $registry = null, private ?PlanApplier $applier = null ) {}

	/**
	 * What the server knows about a change when a run proposes it, saved beside the model's arguments.
	 *
	 * @since NEXT_VERSION
	 * @param string              $tool  Tool name.
	 * @param array<string,mixed> $args  Arguments the gate has cleaned.
	 * @param array<string,mixed> $given Facts the skill's step collected itself: `base_hash`, the version of the post when it read it,
	 *                                   and for a new post `scheduled_for`, the local date and time it is proposed for.
	 * @return array<string,mixed> `post_id`, `base_hash` and `unverified_base` for an edit; `scheduled_for` for a new post that has a valid date; empty otherwise.
	 */
	public static function context_for( string $tool, array $args, array $given = [] ): array {
		if ( 'plan_post' === $tool ) {
			$read = ScheduleDate::read( $given['scheduled_for'] ?? null );
			// Seconds are dropped: the screens and the picker work in whole minutes.
			return isset( $read['post_date'] ) ? [ 'scheduled_for' => str_replace( ' ', 'T', substr( $read['post_date'], 0, 16 ) ) ] : [];
		}
		if ( 'submit_post_content' !== $tool ) {
			return [];
		}
		$post_id = \absint( $args['post_id'] ?? 0 );
		$post    = 0 !== $post_id ? \get_post( $post_id ) : null;
		if ( null === $post ) {
			return [ 'post_id' => $post_id ];
		}

		$hash = isset( $given['base_hash'] ) && is_string( $given['base_hash'] ) && '' !== $given['base_hash'] ? $given['base_hash'] : '';
		return [
			'post_id'         => $post_id,
			// The version the skill saw. Without one, the version now is the best that can be said, and the screen says so.
			'base_hash'       => '' !== $hash ? $hash : ToolExecutor::post_version( $post ),
			'unverified_base' => '' === $hash,
		];
	}

	/**
	 * Why a proposal cannot be applied by this person now, or null when it can.
	 *
	 * Runs every check apply() runs before it takes the proposal, so the screen can show the
	 * reason beside a disabled button.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $proposal    A proposal as RunStore::proposal() returns it.
	 * @param int                 $approver_id The person who would apply it.
	 * @return array{code: string, message: string}|null
	 */
	public function blocker( array $proposal, int $approver_id ): ?array {
		if ( RunStore::PROPOSAL_WAITING !== $proposal['status'] ) {
			return $this->refusal( self::CODE_NOT_WAITING, \__( 'This change has already been decided.', 'plume' ) );
		}
		if ( '' === $proposal['run_status'] || \in_array( $proposal['run_status'], [ RunStore::CANCELLED, RunStore::FAILED ], true ) ) {
			return $this->refusal( self::CODE_RUN_ENDED, \__( 'The task that proposed this change was cancelled or did not finish, so the change cannot be applied.', 'plume' ) );
		}
		if ( ! \in_array( $proposal['tool'], self::APPLICABLE_TOOLS, true ) ) {
			return $this->refusal( self::CODE_NOT_APPLICABLE, \__( 'This kind of change cannot be applied from here yet. You can reject it.', 'plume' ) );
		}

		$plan = $this->plan( $proposal );
		if ( null === $plan ) {
			return $this->refusal( self::CODE_NOT_APPLICABLE, \__( 'This change is missing something it needs, so it cannot be applied. You can reject it.', 'plume' ) );
		}

		$checked = ( new ToolGate( $this->registry() ) )->check( $proposal['tool'], $proposal['args'], $approver_id );
		if ( isset( $checked['error'] ) ) {
			return $this->refusal( self::CODE_REFUSED, $checked['error'] );
		}

		if ( 'update' === $plan['plan_type'] ) {
			$post = \get_post( (int) $plan['post_id'] );
			if ( null === $post || 'trash' === $post->post_status ) {
				return $this->refusal( PlanApplier::CODE_POST_GONE, \__( 'The post this change is for has been deleted.', 'plume' ) );
			}
			if ( ToolExecutor::post_version( $post ) !== $plan['base_hash'] ) {
				return $this->refusal( self::CODE_STALE, \__( 'This post was changed after Plume read it, so the change is out of date. Reject it and ask for a new one.', 'plume' ) );
			}
			// Changing a live post is publishing, as it is for the chat's approval card.
			if ( \in_array( $post->post_status, ToolPermissions::PUBLIC_STATUSES, true ) && ToolPermissions::publishing_is_off( 'publish' ) ) {
				return $this->refusal( self::CODE_PUBLISHING_OFF, \__( 'Changing live posts is switched off in the Plume settings.', 'plume' ) );
			}
		} elseif ( ToolPermissions::publishing_is_off( (string) $plan['post_status'] ) ) {
			return $this->refusal( self::CODE_PUBLISHING_OFF, \__( 'Publishing is switched off in the Plume settings.', 'plume' ) );
		} elseif ( 'future' === $plan['post_status'] ) {
			$caps = PostTypeCaps::resolve( (string) $plan['post_type'] );
			if ( null === $caps || ! \user_can( $approver_id, $caps['publish'] ) ) {
				return $this->refusal( self::CODE_FORBIDDEN, \__( 'You are not allowed to schedule this kind of post.', 'plume' ) );
			}
			$date = ScheduleDate::parse( $plan['post_date'] );
			if ( isset( $date['error'] ) ) {
				return 'passed' === self::date_state( $proposal )
					? $this->refusal( self::CODE_DATE_PASSED, \__( 'The date for this post has passed or is too close. Choose a new date, then approve it.', 'plume' ) )
					: $this->refusal( self::CODE_DATE_INVALID, $date['error'] );
			}
		}

		return null;
	}

	/**
	 * Whether a person may publish, and so schedule, the kind of post some arguments describe.
	 *
	 * One rule for the proposer's gate, the reschedule check and the calendar, so they cannot drift apart.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $args    Tool arguments. Only `post_type` is read, and it defaults to `post`.
	 * @param int                 $user_id The person.
	 * @return bool False for an unknown post type.
	 */
	public static function may_publish( array $args, int $user_id ): bool {
		$caps = PostTypeCaps::resolve( \sanitize_key( (string) ( $args['post_type'] ?? 'post' ) ) );
		return null !== $caps && \user_can( $user_id, $caps['publish'] );
	}

	/**
	 * The local date and time a proposal is for, or '' when it has none.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $proposal A proposal as RunStore::proposal() returns it.
	 * @return string `YYYY-MM-DDTHH:mm`.
	 */
	public static function scheduled_for( array $proposal ): string {
		return 'plan_post' === $proposal['tool'] ? (string) ( $proposal['context']['scheduled_for'] ?? '' ) : '';
	}

	/**
	 * How a proposal's date stands now: '' when it has none or is fine, `passed` when it is in the past or
	 * closer than a post may be scheduled, `invalid` when the time does not exist on the site's clock.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $proposal A proposal as RunStore::proposal() returns it.
	 * @param int|null            $now      Unix time to measure from; defaults to now.
	 * @return string
	 */
	public static function date_state( array $proposal, ?int $now = null ): string {
		$date = self::scheduled_for( $proposal );
		if ( '' === $date ) {
			return '';
		}
		$read = ScheduleDate::read( $date );
		if ( isset( $read['error'] ) ) {
			return 'invalid';
		}
		return $read['timestamp'] < ( $now ?? time() ) + ScheduleDate::MIN_LEAD_SECONDS ? 'passed' : '';
	}

	/**
	 * Move the date of a waiting scheduled post.
	 *
	 * Only a new post that already carries a date can be moved here, and only to a time far enough ahead.
	 * It changes nothing but the stored date, so approving still goes through apply().
	 *
	 * @since NEXT_VERSION
	 * @param int   $proposal_id Proposal id.
	 * @param int   $user_id     The person moving it.
	 * @param mixed $raw         Local date and time such as `2026-12-24T09:30`.
	 * @return array{scheduled_for: string}|array{error: string, code: string}
	 */
	public function reschedule( int $proposal_id, int $user_id, mixed $raw ): array {
		$proposal = $this->store->proposal( $proposal_id );
		if ( null === $proposal ) {
			return $this->error( $this->refusal( self::CODE_NOT_FOUND, \__( 'That change does not exist.', 'plume' ) ) );
		}
		if ( RunStore::PROPOSAL_WAITING !== $proposal['status'] ) {
			return $this->error( $this->refusal( self::CODE_NOT_WAITING, \__( 'This change has already been decided.', 'plume' ) ) );
		}
		if ( '' === $proposal['run_status'] || \in_array( $proposal['run_status'], [ RunStore::CANCELLED, RunStore::FAILED ], true ) ) {
			return $this->error( $this->refusal( self::CODE_RUN_ENDED, \__( 'The task that proposed this change was cancelled or did not finish, so its date cannot be changed.', 'plume' ) ) );
		}
		if ( '' === self::scheduled_for( $proposal ) ) {
			return $this->error( $this->refusal( self::CODE_NOT_APPLICABLE, \__( 'This change has no date to move.', 'plume' ) ) );
		}

		if ( ! self::may_publish( $proposal['args'], $user_id ) ) {
			return $this->error( $this->refusal( self::CODE_FORBIDDEN, \__( 'You are not allowed to schedule this kind of post.', 'plume' ) ) );
		}

		$date = ScheduleDate::parse( $raw );
		if ( isset( $date['error'] ) ) {
			return $this->error( $this->refusal( self::CODE_DATE_INVALID, $date['error'] ) );
		}

		// A proposal expires a set time after it was made, so a date beyond that would vanish before its day.
		$expires = (int) strtotime( $proposal['created_at'] . ' UTC' ) + RunRetention::proposal_expiry_seconds();
		if ( $date['timestamp'] > $expires ) {
			return $this->error( $this->refusal( self::CODE_DATE_INVALID, \__( 'That date is further ahead than a proposal is kept for waiting. Choose an earlier date.', 'plume' ) ) );
		}

		$context                  = (array) $proposal['context'];
		$context['scheduled_for'] = str_replace( ' ', 'T', substr( $date['post_date'], 0, 16 ) );
		if ( ! $this->store->set_proposal_context( $proposal_id, $context ) ) {
			return $this->error( $this->refusal( self::CODE_NOT_WAITING, \__( 'This change has already been decided.', 'plume' ) ) );
		}

		return [ 'scheduled_for' => $context['scheduled_for'] ];
	}

	/**
	 * Apply a proposal as a person.
	 *
	 * @since NEXT_VERSION
	 * @param int         $proposal_id   Proposal id.
	 * @param int         $approver_id   The person applying it. The change is made as them.
	 * @param string|null $expected_date The date the person was shown, for a scheduled post. When it is given and the stored date has changed since, nothing is applied, so nobody approves a date they did not see.
	 * @return array{post_id: int, edit_url: string}|array{error: string, code: string} The post, or why not.
	 */
	public function apply( int $proposal_id, int $approver_id, ?string $expected_date = null ): array {
		$proposal = $this->store->proposal( $proposal_id );
		if ( null === $proposal ) {
			return $this->error( $this->refusal( self::CODE_NOT_FOUND, \__( 'That change does not exist.', 'plume' ) ) );
		}

		$blocked = $this->blocker( $proposal, $approver_id );
		if ( null !== $blocked ) {
			return $this->error( $blocked );
		}
		if ( $this->date_changed( $proposal, $expected_date ) ) {
			return $this->error( $this->date_changed_refusal() );
		}

		// One statement takes the proposal and checks its run again, so two clicks or a cancel in between lose.
		if ( ! $this->store->claim_proposal( $proposal_id, $approver_id ) ) {
			return $this->error( $this->refusal( self::CODE_ALREADY_TAKEN, \__( 'Someone else has just decided this change, or the task that proposed it was cancelled.', 'plume' ) ) );
		}

		// Read again: a date moved after the first read must not be lost, and the plan is built from what is stored now.
		$proposal = $this->store->proposal( $proposal_id ) ?? $proposal;
		if ( $this->date_changed( $proposal, $expected_date ) ) {
			// The claim is released back to waiting because only the date changed, no post was created yet.
			$this->store->release_proposal( $proposal_id, self::CODE_STALE, [ 'message' => $this->date_changed_refusal()['message'] ] );
			return $this->error( $this->date_changed_refusal() );
		}
		$plan = $this->plan( $proposal );
		try {
			$result = $this->applier()->apply( (array) $plan, $approver_id );
		} catch ( \Throwable ) {
			// Nobody knows whether the change was made, so it is not offered again.
			$this->store->finish_proposal( $proposal_id, RunStore::PROPOSAL_FAILED, 'apply_exception', [ 'message' => \__( 'Something went wrong while applying this change.', 'plume' ) ] );
			return $this->error( $this->refusal( self::CODE_REFUSED, \__( 'Something went wrong while applying this change. Check the post before trying again.', 'plume' ) ) );
		}

		if ( isset( $result['error'] ) ) {
			// Refused before anything was written, so it goes back for someone else to decide.
			$code = isset( $result['code'] ) ? (string) $result['code'] : self::CODE_REFUSED;
			$this->store->release_proposal( $proposal_id, substr( $code, 0, 40 ), [ 'message' => (string) $result['error'] ] );
			return [
				'error' => (string) $result['error'],
				'code'  => $code,
			];
		}

		$post_id  = (int) ( $result['post_id'] ?? 0 );
		$edit_url = (string) ( $result['edit_url'] ?? ( 0 !== $post_id ? \get_edit_post_link( $post_id, 'raw' ) : '' ) );
		$this->store->finish_proposal(
			$proposal_id,
			RunStore::PROPOSAL_APPLIED,
			'',
			[
				'post_id'  => $post_id,
				'edit_url' => $edit_url,
			]
		);

		return [
			'post_id'  => $post_id,
			'edit_url' => $edit_url,
		];
	}

	/**
	 * The plan PlanApplier takes, built from a whitelist of stored arguments.
	 *
	 * Anything else a model put in the arguments is ignored, and the server's own values (the
	 * plan type, the post's version) replace rather than merge.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $proposal A proposal as RunStore::proposal() returns it.
	 * @return array<string,mixed>|null Null when the proposal lacks what the change needs.
	 */
	public function plan( array $proposal ): ?array {
		$args = (array) $proposal['args'];

		if ( 'plan_post' === $proposal['tool'] ) {
			$title   = \sanitize_text_field( (string) ( $args['title'] ?? '' ) );
			$content = (string) ( $args['content'] ?? '' );
			if ( '' === $title || '' === trim( $content ) ) {
				return null;
			}
			$status = (string) ( $args['status'] ?? 'draft' );
			$plan   = [
				'plan_type'   => 'create',
				'title'       => $title,
				'content'     => $content,
				'post_status' => \in_array( $status, self::CREATE_STATUSES, true ) ? $status : 'draft',
				'post_type'   => \sanitize_key( (string) ( $args['post_type'] ?? 'post' ) ),
			];
			$meta_fields = ToolArguments::meta_fields( $args['meta_fields'] ?? null );
			if ( ! empty( $meta_fields ) ) {
				$plan['meta_fields'] = $meta_fields;
			}
			// A date from the server's own context makes this a scheduled post. The arguments never supply one.
			$scheduled = self::scheduled_for( $proposal );
			if ( '' !== $scheduled ) {
				$plan['post_status'] = 'future';
				$plan['post_date']   = $scheduled;
			}
			return $plan;
		}

		if ( 'submit_post_content' === $proposal['tool'] ) {
			$post_id   = \absint( $args['post_id'] ?? 0 );
			$content   = (string) ( $args['content'] ?? '' );
			$base_hash = (string) ( $proposal['context']['base_hash'] ?? '' );
			if ( 0 === $post_id || '' === trim( $content ) || '' === $base_hash || (int) ( $proposal['context']['post_id'] ?? 0 ) !== $post_id ) {
				return null;
			}
			return [
				'plan_type'   => 'update',
				'post_id'     => $post_id,
				'new_content' => $content,
				'base_hash'   => $base_hash,
			];
		}

		return null;
	}

	/**
	 * Whether the date stored now differs from the one the person was shown.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $proposal      A proposal as RunStore::proposal() returns it.
	 * @param string|null         $expected_date The date shown, or null when the caller did not say.
	 * @return bool
	 */
	private function date_changed( array $proposal, ?string $expected_date ): bool {
		return null !== $expected_date && self::scheduled_for( $proposal ) !== $expected_date;
	}

	/**
	 * The refusal for a date that moved after the person opened the change.
	 *
	 * @since NEXT_VERSION
	 * @return array{code: string, message: string}
	 */
	private function date_changed_refusal(): array {
		return $this->refusal( self::CODE_STALE, \__( 'The date for this post was changed after you opened it. Open the change again to check it.', 'plume' ) );
	}

	/**
	 * A refusal.
	 *
	 * @since NEXT_VERSION
	 * @param string $code    Stable code.
	 * @param string $message Plain sentence.
	 * @return array{code: string, message: string}
	 */
	private function refusal( string $code, string $message ): array {
		return [
			'code'    => $code,
			'message' => $message,
		];
	}

	/**
	 * A refusal in the shape apply() returns.
	 *
	 * @since NEXT_VERSION
	 * @param array{code: string, message: string} $refusal The refusal.
	 * @return array{error: string, code: string}
	 */
	private function error( array $refusal ): array {
		return [
			'error' => $refusal['message'],
			'code'  => $refusal['code'],
		];
	}

	/**
	 * Tools, built on first use.
	 *
	 * @since NEXT_VERSION
	 * @return ToolRegistry
	 */
	private function registry(): ToolRegistry {
		$this->registry ??= new ToolRegistry();
		return $this->registry;
	}

	/**
	 * The applier, built on first use.
	 *
	 * @since NEXT_VERSION
	 * @return PlanApplier
	 */
	private function applier(): PlanApplier {
		$this->applier ??= new PlanApplier( new PostWriter( $this->registry() ) );
		return $this->applier;
	}
}
