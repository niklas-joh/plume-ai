<?php
/**
 * Turns a stored proposal into what the review screen shows.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the JSON the review screen reads.
 *
 * Everything is plain text, never HTML. The screen renders text that came from a run, which may
 * have read text written by other people, only through a sanitiser. The text of the current post
 * is included only for a person who may edit that post now, whoever the run was for.
 *
 * @since 2.5.0
 */
final class ProposalPresenter {

	/**
	 * Build the presenter.
	 *
	 * @since 2.5.0
	 * @param ProposalApplier $applier Says whether a proposal can be applied.
	 */
	public function __construct( private ProposalApplier $applier = new ProposalApplier() ) {}

	/**
	 * One proposal as the screen reads it.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $proposal A proposal as RunStore::proposal() returns it.
	 * @param int                 $viewer   The person looking at it.
	 * @param bool                $detail   Include the preview, which carries the full text.
	 * @return array<string,mixed>
	 */
	public function present( array $proposal, int $viewer, bool $detail ): array {
		$plan          = $this->applier->plan( $proposal );
		$blocked       = $this->applier->blocker( $proposal, $viewer );
		$waiting       = RunStore::PROPOSAL_WAITING === $proposal['status'];
		$scheduled_for = ProposalApplier::scheduled_for( $proposal );

		$item = [
			'id'                => $proposal['id'],
			'tool'              => $proposal['tool'],
			'kind'              => $this->kind( $proposal ),
			'summary'           => $proposal['summary'],
			// Plain text, for the calendar. Only a new post has one.
			'title'             => null !== $plan ? (string) $plan['title'] : '',
			// The local date and time a new post is proposed for, `YYYY-MM-DDTHH:mm`, or ''. Never converted: it is the site's own clock.
			'scheduledFor'      => $scheduled_for,
			// Whether the viewer may schedule this kind of post. The calendar leaves out what they could not approve.
			'canSchedule'       => '' === $scheduled_for || $this->may_schedule( $proposal, $viewer ),
			// True when that time has passed or is too close to schedule, so the calendar asks for a new one.
			'datePassed'        => $waiting && 'passed' === ProposalApplier::date_state( $proposal ),
			'status'            => $proposal['status'],
			'createdAt'         => $this->iso( $proposal['created_at'] ),
			'decidedAt'         => '' === $proposal['decided_at'] ? '' : $this->iso( $proposal['decided_at'] ),
			'reason'            => $proposal['run_summary'],
			'run'               => [
				'id'      => $proposal['run_id'],
				'skill'   => self::skill_label( $proposal['run_skill'] ),
				'status'  => $proposal['run_status'],
				'spent'   => $proposal['run_spent'],
				'tainted' => $proposal['run_tainted'],
			],
			'unverifiedBase'    => true === ( $proposal['context']['unverified_base'] ?? false ),
			// Only the person who sees the single review panel may approve these: see InboxRestController.
			'needsSingleReview' => $this->needs_single_review( $proposal, $plan ),
			'canApply'          => $waiting && null === $blocked,
			'blockedReason'     => $waiting && null !== $blocked ? $blocked['message'] : '',
			'lastError'         => $waiting && '' !== $proposal['error_code'] ? (string) ( $proposal['result']['message'] ?? '' ) : '',
			'result'            => $this->result( $proposal ),
		];

		if ( $detail ) {
			$item['preview'] = $this->preview( $proposal, $plan );
		}

		return $item;
	}

	/**
	 * Whether a proposal is one that must be read in the review panel before it is approved.
	 *
	 * True for a run that read text written by others and for anything that makes a post public, which a
	 * scheduled post does. Bulk approval skips these.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed>      $proposal A proposal as RunStore::proposal() returns it.
	 * @param array<string,mixed>|null $plan     Its plan, or null when it has none.
	 * @return bool
	 */
	public function needs_single_review( array $proposal, ?array $plan ): bool {
		return true === $proposal['run_tainted'] || null === $plan || \in_array( $plan['post_status'], [ 'publish', 'future' ], true );
	}

	/**
	 * The full text of what would change.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed>      $proposal A proposal as RunStore::proposal() returns it.
	 * @param array<string,mixed>|null $plan     Its plan.
	 * @return array<string,mixed>
	 */
	private function preview( array $proposal, ?array $plan ): array {
		if ( null === $plan ) {
			return [ 'type' => 'other' ];
		}

		return [
			'type'         => 'new_post',
			'title'        => $plan['title'],
			'content'      => $plan['content'],
			'status'       => $plan['post_status'],
			'scheduledFor' => ProposalApplier::scheduled_for( $proposal ),
			'postType'     => $plan['post_type'],
			'meta'         => $this->meta( $plan ),
		];
	}

	/**
	 * The meta fields a new post would get, as key and value pairs of text.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $plan A create plan.
	 * @return array<string,string>
	 */
	private function meta( array $plan ): array {
		$meta = [];
		foreach ( (array) ( $plan['meta_fields'] ?? [] ) as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$meta[ (string) $key ] = (string) $value;
			}
		}
		return $meta;
	}

	/**
	 * Whether a person holds the publish capability of the post type a dated proposal is for.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $proposal A proposal as RunStore::proposal() returns it.
	 * @param int                 $viewer   The person.
	 * @return bool
	 */
	private function may_schedule( array $proposal, int $viewer ): bool {
		return ProposalApplier::may_publish( $proposal['args'], $viewer );
	}

	/**
	 * What came of a decided proposal.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $proposal A proposal as RunStore::proposal() returns it.
	 * @return array{postId: int, editUrl: string, message: string}
	 */
	private function result( array $proposal ): array {
		$result = (array) $proposal['result'];
		return [
			'postId'  => (int) ( $result['post_id'] ?? 0 ),
			'editUrl' => \esc_url_raw( (string) ( $result['edit_url'] ?? '' ) ),
			'message' => (string) ( $result['message'] ?? '' ),
		];
	}

	/**
	 * A word for the kind of change.
	 *
	 * @since 2.5.0
	 * @param array<string,mixed> $proposal A proposal as RunStore::proposal() returns it.
	 * @return string new_post or other.
	 */
	private function kind( array $proposal ): string {
		return 'plan_post' === $proposal['tool'] ? 'new_post' : 'other';
	}

	/**
	 * A skill's slug as a name a person can read.
	 *
	 * @since 2.5.0
	 * @param string $slug Skill slug.
	 * @return string
	 */
	public static function skill_label( string $slug ): string {
		return ucwords( str_replace( [ '-', '_' ], ' ', $slug ) );
	}

	/**
	 * A stored UTC time as an ISO 8601 string the browser can read.
	 *
	 * @since 2.5.0
	 * @param string $utc Time as the tables store it.
	 * @return string
	 */
	private function iso( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );
		return false === $time ? '' : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}
}
