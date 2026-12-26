<?php
/**
 * Applies a proposal a background run made, as the person who approved it.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

use Plume\Extension\ScheduledPosts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one place a proposal becomes a change to the site.
 *
 * Applying runs every check again, as the approver, whatever was true when the run proposed it.
 * A run that was cancelled or failed keeps what it proposed before it ended. The post is created by Plume AI
 * (ScheduledPosts), which checks the person's rights, the site's publishing switch and the date, and then
 * writes it on the same path as the chat's approval card.
 *
 * Only `plan_post` with a date can be applied: a new post, scheduled for the date in the proposal's context
 * (`scheduled_for`, which the skill's step collected). Nothing in the model's arguments can choose a date or
 * a status. Any other stored proposal can be read and rejected but not applied.
 *
 * A post created from a proposal belongs to the person who approved it.
 *
 * @since 2.5.0
 */
final class ProposalApplier {

	/**
	 * No such proposal.
	 *
	 * @since 2.5.0
	 */
	public const CODE_NOT_FOUND = 'proposal_not_found';

	/**
	 * Already decided.
	 *
	 * @since 2.5.0
	 */
	public const CODE_NOT_WAITING = 'proposal_not_waiting';

	/**
	 * The run that made it was cancelled or failed.
	 *
	 * @since 2.5.0
	 */
	public const CODE_RUN_ENDED = 'proposal_run_ended';

	/**
	 * This kind of proposal cannot be applied from the inbox.
	 *
	 * @since 2.5.0
	 */
	public const CODE_NOT_APPLICABLE = 'proposal_not_applicable';

	/**
	 * The post changed after the run read it.
	 *
	 * @since 2.5.0
	 */
	public const CODE_STALE = 'proposal_stale';

	/**
	 * Publishing is switched off for this person.
	 *
	 * @since 2.5.0
	 */
	public const CODE_PUBLISHING_OFF = 'proposal_publishing_off';

	/**
	 * The tool layer refused the change.
	 *
	 * @since 2.5.0
	 */
	public const CODE_REFUSED = 'proposal_refused';

	/**
	 * Someone else decided it first.
	 *
	 * @since 2.5.0
	 */
	public const CODE_ALREADY_TAKEN = 'proposal_already_taken';

	/**
	 * The date a post was proposed for has passed, or is too close to schedule.
	 *
	 * @since 2.5.0
	 */
	public const CODE_DATE_PASSED = 'proposal_date_passed';

	/**
	 * A date cannot be used: it does not exist on this site's clock, or it is too close or too far ahead to move a post to.
	 *
	 * @since 2.5.0
	 */
	public const CODE_DATE_INVALID = 'proposal_date_invalid';

	/**
	 * The person may not publish or schedule this kind of post.
	 *
	 * @since 2.5.0
	 */
	public const CODE_FORBIDDEN = 'proposal_forbidden';

	/**
	 * There is nothing applied to undo.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_NOT_APPLIED = 'proposal_not_applied';

	/**
	 * The approval can no longer be undone.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE_CANNOT_UNDO = 'proposal_cannot_undo';

	/**
	 * Tools that can be applied.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	public const APPLICABLE_TOOLS = [ 'plan_post' ];

	/**
	 * Build the applier.
	 *
	 * @since 2.5.0
	 * @param RunStore $store Where proposals are kept.
	 */
	public function __construct( private RunStore $store = new RunStore() ) {}

	/**
	 * Why a proposal cannot be applied by this person now, or null when it can.
	 *
	 * Runs every check apply() runs before it takes the proposal, so the screen can show the
	 * reason beside a disabled button.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $proposal    A proposal as RunStore::proposal() returns it.
	 * @param int                 $approver_id The person who would apply it.
	 * @return array{code: string, message: string}|null
	 */
	public function blocker( array $proposal, int $approver_id ): ?array {
		if ( RunStore::PROPOSAL_WAITING !== $proposal['status'] ) {
			return $this->refusal( self::CODE_NOT_WAITING, \__( 'This change has already been decided.', 'plume-pro' ) );
		}
		if ( self::run_blocks( $proposal ) ) {
			return $this->refusal( self::CODE_RUN_ENDED, \__( 'The task that proposed this change was cancelled or did not finish, so the change cannot be applied.', 'plume-pro' ) );
		}
		$date = self::scheduled_for( $proposal );
		if ( ! \in_array( $proposal['tool'], self::APPLICABLE_TOOLS, true ) || '' === $date ) {
			return $this->refusal( self::CODE_NOT_APPLICABLE, \__( 'This kind of change cannot be applied from here yet. You can reject it.', 'plume-pro' ) );
		}
		if ( null === $this->plan( $proposal ) ) {
			return $this->refusal( self::CODE_NOT_APPLICABLE, \__( 'This change is missing something it needs, so it cannot be applied. You can reject it.', 'plume-pro' ) );
		}

		$checked = ScheduledPosts::check( (array) $proposal['args'], $date, $approver_id );

		return isset( $checked['code'] ) ? $this->post_refusal( $proposal, (string) $checked['code'], (string) $checked['message'] ) : null;
	}

	/**
	 * Whether the run that made a proposal stops it being applied or moved.
	 *
	 * A proposal whose run is gone cannot be. One of a cancelled or failed run can, when it was saved before the
	 * run ended: the person stopped further work, not the work already shown to them.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $proposal A proposal as RunStore::proposal() returns it.
	 * @return bool
	 */
	private static function run_blocks( array $proposal ): bool {
		if ( '' === $proposal['run_status'] ) {
			return true;
		}
		if ( ! \in_array( $proposal['run_status'], [ RunStore::CANCELLED, RunStore::FAILED ], true ) ) {
			return false;
		}
		$finished = (string) ( $proposal['run_finished_at'] ?? '' );

		// Both are UTC in the same format, so they compare as text. Saved in the same second counts as after.
		return '' === $finished || (string) $proposal['created_at'] >= $finished;
	}

	/**
	 * Whether a person may publish, and so schedule, the kind of post some arguments describe.
	 *
	 * One rule for the reschedule check and the calendar, so they cannot drift apart.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $args    Tool arguments. Only `post_type` is read, and it defaults to `post`.
	 * @param int                 $user_id The person.
	 * @return bool False for an unknown post type.
	 */
	public static function may_publish( array $args, int $user_id ): bool {
		$type = \get_post_type_object( \sanitize_key( (string) ( $args['post_type'] ?? 'post' ) ) );
		return null !== $type && \user_can( $user_id, $type->cap->publish_posts );
	}

	/**
	 * The local date and time a proposal is for, or '' when it has none.
	 *
	 * @since 2.5.0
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
	 * @since 2.5.0
	 * @param array<string,mixed> $proposal A proposal as RunStore::proposal() returns it.
	 * @param int|null            $now      Unix time to measure from; defaults to now.
	 * @return string
	 */
	public static function date_state( array $proposal, ?int $now = null ): string {
		$date = self::scheduled_for( $proposal );
		if ( '' === $date ) {
			return '';
		}
		$read = ScheduledPosts::date( $date );
		if ( ! isset( $read['timestamp'] ) ) {
			return 'invalid';
		}
		return $read['timestamp'] < ( $now ?? time() ) + ScheduledPosts::LEAD_SECONDS ? 'passed' : '';
	}

	/**
	 * Move the date of a waiting scheduled post.
	 *
	 * Only a new post that already carries a date can be moved here, and only to a time far enough ahead.
	 * It changes nothing but the stored date, so approving still goes through apply().
	 *
	 * @since 2.5.0
	 * @param int   $proposal_id Proposal id.
	 * @param int   $user_id     The person moving it.
	 * @param mixed $raw         Local date and time such as `2026-12-24T09:30`.
	 * @return array{scheduled_for: string}|array{error: string, code: string}
	 */
	public function reschedule( int $proposal_id, int $user_id, mixed $raw ): array {
		$proposal = $this->store->proposal( $proposal_id );
		if ( null === $proposal ) {
			return $this->error( $this->refusal( self::CODE_NOT_FOUND, \__( 'That change does not exist.', 'plume-pro' ) ) );
		}
		if ( RunStore::PROPOSAL_WAITING !== $proposal['status'] ) {
			return $this->error( $this->refusal( self::CODE_NOT_WAITING, \__( 'This change has already been decided.', 'plume-pro' ) ) );
		}
		if ( self::run_blocks( $proposal ) ) {
			return $this->error( $this->refusal( self::CODE_RUN_ENDED, \__( 'The task that proposed this change was cancelled or did not finish, so its date cannot be changed.', 'plume-pro' ) ) );
		}
		if ( '' === self::scheduled_for( $proposal ) ) {
			return $this->error( $this->refusal( self::CODE_NOT_APPLICABLE, \__( 'This change has no date to move.', 'plume-pro' ) ) );
		}

		if ( ! self::may_publish( $proposal['args'], $user_id ) ) {
			return $this->error( $this->refusal( self::CODE_FORBIDDEN, \__( 'You do not have permission to schedule this kind of post.', 'plume-pro' ) ) );
		}

		$date = ScheduledPosts::date( $raw );
		if ( isset( $date['error'] ) ) {
			return $this->error( $this->refusal( self::CODE_DATE_INVALID, $date['error'] ) );
		}

		// A proposal expires a set time after it was made, so a date beyond that would vanish before its day.
		$expires = (int) strtotime( $proposal['created_at'] . ' UTC' ) + RunRetention::proposal_expiry_seconds();
		if ( $date['timestamp'] > $expires ) {
			return $this->error( $this->refusal( self::CODE_DATE_INVALID, \__( 'That date is further ahead than a proposal is kept for waiting. Choose an earlier date.', 'plume-pro' ) ) );
		}

		$context                  = (array) $proposal['context'];
		$context['scheduled_for'] = str_replace( ' ', 'T', substr( $date['post_date'], 0, 16 ) );
		if ( ! $this->store->set_proposal_context( $proposal_id, $context ) ) {
			return $this->error( $this->refusal( self::CODE_NOT_WAITING, \__( 'This change has already been decided.', 'plume-pro' ) ) );
		}

		return [ 'scheduled_for' => $context['scheduled_for'] ];
	}

	/**
	 * Apply a proposal as a person.
	 *
	 * @since 2.5.0
	 * @param int         $proposal_id   Proposal id.
	 * @param int         $approver_id   The person applying it. The change is made as them.
	 * @param string|null $expected_date The date the person was shown, for a scheduled post. When it is given and the stored date has changed since, nothing is applied, so nobody approves a date they did not see.
	 * @return array{post_id: int, edit_url: string}|array{error: string, code: string} The post, or why not.
	 */
	public function apply( int $proposal_id, int $approver_id, ?string $expected_date = null ): array {
		$proposal = $this->store->proposal( $proposal_id );
		if ( null === $proposal ) {
			return $this->error( $this->refusal( self::CODE_NOT_FOUND, \__( 'That change does not exist.', 'plume-pro' ) ) );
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
			return $this->error( $this->refusal( self::CODE_ALREADY_TAKEN, \__( 'Someone else has just decided this change, or the task that proposed it was cancelled.', 'plume-pro' ) ) );
		}

		// Read again: a date moved after the first read must not be lost, and the plan is built from what is stored now.
		$proposal = $this->store->proposal( $proposal_id ) ?? $proposal;
		if ( $this->date_changed( $proposal, $expected_date ) ) {
			// The claim is released back to waiting because only the date changed, no post was created yet.
			$this->store->release_proposal( $proposal_id, self::CODE_STALE, [ 'message' => $this->date_changed_refusal()['message'] ] );
			return $this->error( $this->date_changed_refusal() );
		}
		try {
			$result = ScheduledPosts::create( (array) $proposal['args'], self::scheduled_for( $proposal ), $approver_id );
		} catch ( \Throwable ) {
			// Nobody knows whether the change was made, so it is not offered again.
			$this->store->finish_proposal( $proposal_id, RunStore::PROPOSAL_FAILED, 'apply_exception', [ 'message' => \__( 'Something went wrong while applying this change.', 'plume-pro' ) ] );
			return $this->error( $this->refusal( self::CODE_REFUSED, \__( 'Something went wrong while applying this change. Check the post before trying again.', 'plume-pro' ) ) );
		}

		if ( isset( $result['code'] ) ) {
			// Refused before anything was written, so it goes back for someone else to decide.
			$refusal = $this->post_refusal( $proposal, (string) $result['code'], (string) $result['message'] );
			$code    = function_exists( 'mb_substr' ) ? mb_substr( $refusal['code'], 0, 40 ) : substr( $refusal['code'], 0, 40 );
			$this->store->release_proposal( $proposal_id, $code, [ 'message' => $refusal['message'] ] );
			return $this->error( $refusal );
		}

		$post_id  = (int) ( $result['post_id'] ?? 0 );
		$edit_url = (string) ( $result['edit_url'] ?? '' );
		$post     = \get_post( $post_id );
		$this->store->finish_proposal(
			$proposal_id,
			RunStore::PROPOSAL_APPLIED,
			'',
			[
				'post_id'  => $post_id,
				'edit_url' => $edit_url,
				// What the post looked like when Plume made it, so undo never bins someone's later edits.
				'modified' => null === $post ? '' : (string) $post->post_modified_gmt,
			]
		);

		return [
			'post_id'  => $post_id,
			'edit_url' => $edit_url,
		];
	}

	/**
	 * Why this person cannot undo an approval now, or null when they can.
	 *
	 * Only a post Plume made that has not been published or edited since, and only while the proposal is
	 * young enough to wait for review again. The post goes to the Trash, so a site without one has no undo.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $proposal A proposal with `status`, `created_at` and `result`.
	 * @param int                 $user_id  The person.
	 * @return array{code: string, message: string}|null
	 */
	public function undo_blocker( array $proposal, int $user_id ): ?array {
		if ( RunStore::PROPOSAL_APPLIED !== ( $proposal['status'] ?? '' ) ) {
			return $this->refusal( self::CODE_NOT_APPLIED, \__( 'There is nothing to undo for this change.', 'plume-pro' ) );
		}
		$post_id  = (int) ( $proposal['result']['post_id'] ?? 0 );
		$modified = (string) ( $proposal['result']['modified'] ?? '' );
		if ( $post_id <= 0 || '' === $modified || ( defined( 'EMPTY_TRASH_DAYS' ) && ! EMPTY_TRASH_DAYS ) ) {
			return $this->refusal( self::CODE_CANNOT_UNDO, \__( 'This change can no longer be undone.', 'plume-pro' ) );
		}
		if ( (int) strtotime( ( $proposal['created_at'] ?? '' ) . ' UTC' ) + RunRetention::proposal_expiry_seconds() <= time() ) {
			return $this->refusal( self::CODE_CANNOT_UNDO, \__( 'This change can no longer be undone.', 'plume-pro' ) );
		}
		$post = \get_post( $post_id );
		if ( null === $post || 'trash' === $post->post_status ) {
			return $this->refusal( self::CODE_CANNOT_UNDO, \__( 'The post is no longer there.', 'plume-pro' ) );
		}
		if ( ! \in_array( $post->post_status, [ 'future', 'draft', 'pending' ], true ) ) {
			return $this->refusal( self::CODE_CANNOT_UNDO, \__( 'The post has been published, so this cannot be undone here.', 'plume-pro' ) );
		}
		if ( (string) $post->post_modified_gmt !== $modified ) {
			return $this->refusal( self::CODE_CANNOT_UNDO, \__( 'The post has been edited since, so this cannot be undone here.', 'plume-pro' ) );
		}
		if ( ! \user_can( $user_id, 'delete_post', $post_id ) ) {
			return $this->refusal( self::CODE_FORBIDDEN, \__( 'You do not have permission to delete this post.', 'plume-pro' ) );
		}

		return null;
	}

	/**
	 * Undo an approval: the post goes to the Trash and the proposal waits for review again.
	 *
	 * @since NEXT_VERSION
	 * @param int $proposal_id Proposal id.
	 * @param int $user_id     The person undoing it.
	 * @return array{post_id: int}|array{error: string, code: string}
	 */
	public function undo( int $proposal_id, int $user_id ): array {
		$proposal = $this->store->proposal( $proposal_id );
		if ( null === $proposal ) {
			return $this->error( $this->refusal( self::CODE_NOT_FOUND, \__( 'That change does not exist.', 'plume-pro' ) ) );
		}
		$blocked = $this->undo_blocker( $proposal, $user_id );
		if ( null !== $blocked ) {
			return $this->error( $blocked );
		}
		if ( ! $this->store->take_back_proposal( $proposal_id, $user_id ) ) {
			return $this->error( $this->refusal( self::CODE_ALREADY_TAKEN, \__( 'Someone else has just changed this.', 'plume-pro' ) ) );
		}

		$post_id = (int) $proposal['result']['post_id'];
		try {
			\wp_trash_post( $post_id );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The status check below says where the post ended up.
		}
		// Another plugin can answer for the call without moving the post, so only its status counts.
		if ( 'trash' !== \get_post_status( $post_id ) ) {
			$this->store->finish_proposal( $proposal_id, RunStore::PROPOSAL_APPLIED, '', (array) $proposal['result'] );
			return $this->error( $this->refusal( self::CODE_CANNOT_UNDO, \__( 'The post could not be moved to the Trash.', 'plume-pro' ) ) );
		}
		$this->store->release_proposal( $proposal_id, '', [] );

		return [ 'post_id' => $post_id ];
	}

	/**
	 * The new post a proposal describes, built from a whitelist of its stored arguments, for the screens.
	 *
	 * Anything else a model put in the arguments is ignored. The status follows the date in the proposal's
	 * context: scheduled when it has one.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $proposal A proposal as RunStore::proposal() returns it.
	 * @return array<string,mixed>|null Null when the proposal is not a new post or lacks a title or content.
	 */
	public function plan( array $proposal ): ?array {
		if ( 'plan_post' !== $proposal['tool'] ) {
			return null;
		}
		$args    = (array) $proposal['args'];
		$title   = \sanitize_text_field( (string) ( $args['title'] ?? '' ) );
		$content = (string) ( $args['content'] ?? '' );
		if ( '' === $title || '' === trim( $content ) ) {
			return null;
		}

		$scheduled = self::scheduled_for( $proposal );
		$status    = (string) ( $args['status'] ?? 'draft' );
		$plan      = [
			'title'       => $title,
			'content'     => $content,
			'post_status' => '' !== $scheduled ? 'future' : ( \in_array( $status, [ 'draft', 'pending', 'publish' ], true ) ? $status : 'draft' ),
			'post_type'   => \sanitize_key( (string) ( $args['post_type'] ?? 'post' ) ),
		];
		if ( is_array( $args['meta_fields'] ?? null ) ) {
			$plan['meta_fields'] = array_filter( $args['meta_fields'], 'is_scalar' );
		}

		return $plan;
	}

	/**
	 * Words why Plume AI refused to schedule the post, in the codes the screens know.
	 *
	 * @since 2.6.0
	 * @param array<string,mixed> $proposal The proposal.
	 * @param string              $code     Code from ScheduledPosts.
	 * @param string              $message  Its sentence.
	 * @return array{code: string, message: string}
	 */
	private function post_refusal( array $proposal, string $code, string $message ): array {
		if ( 'publishing_off' === $code ) {
			return $this->refusal( self::CODE_PUBLISHING_OFF, $message );
		}
		if ( in_array( $code, [ 'forbidden', 'forbidden_publish' ], true ) ) {
			return $this->refusal( self::CODE_FORBIDDEN, $message );
		}
		if ( in_array( $code, [ 'date_passed', 'invalid_date' ], true ) ) {
			return 'passed' === self::date_state( $proposal )
				? $this->refusal( self::CODE_DATE_PASSED, \__( 'The date for this post has passed or is too close. Choose a new date, then approve it.', 'plume-pro' ) )
				: $this->refusal( self::CODE_DATE_INVALID, $message );
		}

		return $this->refusal( self::CODE_REFUSED, $message );
	}

	/**
	 * Whether the date stored now differs from the one the person was shown.
	 *
	 * @since 2.5.0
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
	 * @since 2.5.0
	 * @return array{code: string, message: string}
	 */
	private function date_changed_refusal(): array {
		return $this->refusal( self::CODE_STALE, \__( 'The date for this post was changed after you opened it. Open the change again to check it.', 'plume-pro' ) );
	}

	/**
	 * A refusal.
	 *
	 * @since 2.5.0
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
	 * @since 2.5.0
	 * @param array{code: string, message: string} $refusal The refusal.
	 * @return array{error: string, code: string}
	 */
	private function error( array $refusal ): array {
		return [
			'error' => $refusal['message'],
			'code'  => $refusal['code'],
		];
	}
}
