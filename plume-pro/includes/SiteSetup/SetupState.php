<?php
/**
 * What every answer of the set-up routes holds.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

use Plume\Extension\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The whole state of the set-up as the signed-in person may see it. The screen is built from this
 * and nothing else. It never holds the sections of a page.
 *
 * @since NEXT_VERSION
 */
final class SetupState {

	/**
	 * Build the state.
	 *
	 * To a person whose set-up it is not, it says only who has it: `mine`, `owner_name`, `version`
	 * and `can.restart`.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed>|null                              $setup   As stored. Null when there is none.
	 * @param array{code: string, message: string, url: string}|null $refusal Why the request just made did not go through.
	 *                                                                             Otherwise the standing reason, if any.
	 * @return array<string, mixed>
	 */
	public static function build( ?array $setup, ?array $refusal = null ): array {
		$user = \get_current_user_id();
		if ( null !== $setup && (int) $setup['user'] !== $user ) {
			$owner = \get_userdata( (int) $setup['user'] );

			return [
				'mine'       => false,
				'owner_name' => $owner ? $owner->display_name : \__( 'Someone else', 'plume-pro' ),
				'version'    => (int) $setup['version'],
				'can'        => [ 'restart' => \current_user_can( 'manage_options' ) ],
			];
		}

		$refusal ??= null === $setup ? SiteSetup::start_refusal() : SiteSetup::blocked();
		$exists    = null !== $setup;
		$setup   ??= SetupStore::blank( $user );
		$metered   = Pages::uses_credits();
		$designs   = Pages::designs();
		$planning  = SetupStore::is_live( $setup['plan_claim'], (int) $setup['plan_claimed_at'] );
		$cut       = ! $planning && '' !== $setup['plan_claim'];
		$pages     = [];
		foreach ( SitePlan::ordered( $setup['pages'] ) as $name => $page ) {
			// A page an answer added and then took back, which nobody has touched.
			if ( $page['ruled'] && ! $page['wanted'] && null === $page['ticked'] && 'planned' === $page['state'] && ! $page['post_id'] ) {
				continue;
			}
			$interrupted = '' !== $page['claim'] && ! SetupStore::is_live( $page['claim'], (int) $page['claimed_at'] );
			$cut         = $cut || $interrupted;
			$pages[]     = [
				'name'     => $name,
				'title'    => $page['title'],
				'purpose'  => $page['purpose'],
				'added'    => $page['added'],
				'wanted'   => $page['wanted'],
				'state'    => $interrupted ? 'failed' : $page['state'],
				'note'     => $interrupted ? self::interrupted() : '',
				'credits'  => $page['credits'],
				'path'     => $page['path'],
				'edited'   => PageWriter::hand_edited( $page ),
				'to_check' => $page['to_check'],
			];
		}
		$sample = SiteSetup::sample_page_id() > 0;

		return [
			'step'           => $setup['step'],
			'version'        => (int) $setup['version'],
			'mine'           => true,
			'owner_name'     => '',
			'sentence'       => $setup['sentence'],
			'business'       => $setup['business'],
			'summary'        => $setup['summary'],
			'planning'       => $planning,
			'note'           => ! $planning && '' !== $setup['plan_claim'] ? self::interrupted() : '',
			'questions'      => $setup['pages'] ? SetupQuestions::for_screen( $setup['questions'] ) : [],
			'answers'        => (object) array_map(
				static fn( array $answer ): mixed => \is_array( $answer['value'] ) ? (object) $answer['value'] : $answer['value'],
				$setup['answers']
			),
			'design'         => $setup['design'] ? $setup['design'] : (string) ( $designs['current'] ?? '' ),
			'designs'        => array_map(
				static fn( array $design ): array => [
					'id'     => $design['id'],
					'name'   => $design['name'],
					'swatch' => $design['swatch'],
				],
				$designs['designs'] ?? []
			),
			'pages'          => $pages,
			'writing'        => PageWriter::writing( $setup ),
			'asked'          => $setup['asked'],
			'uses_credits'   => $metered,
			'credits_left'   => Pages::credits_left(),
			'spent'          => (int) $setup['spent'],
			'spent_at_least' => $setup['cut'] || $cut,
			'estimate'       => $metered ? self::estimate( $setup ) : null,
			'page_estimate'  => $metered ? self::pages_estimate( 1 ) : null,
			'sample_page'    => [
				'offer'  => $sample,
				'ticked' => $sample && ( $setup['sample_page'] ?? true ),
			],
			'can'            => [
				'write'   => null === SiteSetup::blocked(),
				'publish' => SiteSetup::may_use(),
				'front'   => \current_user_can( 'manage_options' ),
				'menu'    => \current_user_can( 'edit_theme_options' ),
				'undo'    => false,
				'restart' => $exists,
			],
			'refusal'        => $refusal,
		];
	}

	/**
	 * What the button of the present step usually costs.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @return array{low: int, high: int}
	 */
	private static function estimate( array $setup ): array {
		if ( ! $setup['pages'] ) {
			return [
				'low'  => PageWriter::CREDITS_PLAN,
				'high' => PageWriter::CREDITS_PLAN,
			];
		}
		// The last question writes the homepage.
		if ( 'business' === $setup['step'] ) {
			return self::pages_estimate( 1 );
		}
		$unwritten = array_filter( $setup['pages'], static fn( array $page ): bool => $page['wanted'] && 'written' !== $page['state'] );

		return self::pages_estimate( \count( $unwritten ) );
	}

	/**
	 * What a number of pages usually costs.
	 *
	 * @param int $pages Pages.
	 * @return array{low: int, high: int}
	 */
	private static function pages_estimate( int $pages ): array {
		return [
			'low'  => $pages * PageWriter::CREDITS_LOW,
			'high' => $pages * PageWriter::CREDITS_HIGH,
		];
	}

	/**
	 * What is said of a request that was left behind.
	 *
	 * @return string
	 */
	private static function interrupted(): string {
		return \__( 'This was interrupted and may still have used credits.', 'plume-pro' );
	}
}
