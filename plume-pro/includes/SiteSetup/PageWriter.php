<?php
/**
 * Having the pages of the new site written, once each.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

use Plume\Extension\Pages;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunPresenter;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes one page a request, and carries on with the pages the person asked for if they leave.
 *
 * A page is paid for once. Before the AI is asked, a claim is saved under the lock, and while it
 * is live nothing else asks for that page. The answer is kept only if the claim is still there,
 * and storing it waits for the lock, so a page that was paid for is not dropped.
 *
 * Once writing stops, or the screen is told it has, what was asked for is forgotten. So is each page
 * that could not be written, whether it was refused, met a fault or its request was killed. Nothing
 * is then written without another press.
 *
 * @since NEXT_VERSION
 */
final class PageWriter {

	/**
	 * The action that carries on writing. Its one argument is the set-up's ID.
	 *
	 * @since NEXT_VERSION
	 */
	public const HOOK = 'plume_pro_site_setup_write';

	/**
	 * Credits a page usually takes: the low and the high end of the estimate.
	 *
	 * @since NEXT_VERSION
	 */
	public const CREDITS_LOW = 4;

	/**
	 * The high end of a page's estimate. Higher when the AI needs a second try.
	 *
	 * @since NEXT_VERSION
	 */
	public const CREDITS_HIGH = 8;

	/**
	 * Credits planning the site usually takes.
	 *
	 * @since NEXT_VERSION
	 */
	public const CREDITS_PLAN = 2;

	/**
	 * Seconds before writing carries on without the screen.
	 *
	 * @since NEXT_VERSION
	 */
	public const DELAY = 180;

	/**
	 * Most characters of written pages given to the writer of the next.
	 */
	private const MAX_WORDS = 6000;

	/**
	 * Write one page, or write it again.
	 *
	 * The caller has checked that the set-up is the signed-in person's.
	 *
	 * @since NEXT_VERSION
	 * @param string $setup_id  Set-up.
	 * @param string $name      Page name.
	 * @param bool   $again     Write a page that is written already.
	 * @param bool   $scheduled Writing without the screen: only a page still asked for that has had no
	 *                          request, and only while nothing else is being written.
	 * @return array{refusal: array{code: string, message: string, url: string}|null}|WP_Error `refusal` says
	 *         why it was not written. A WP_Error (`plume_setup_none`, `plume_setup_unwanted`,
	 *         `plume_setup_writing`, `plume_setup_edited`, `plume_setup_busy`) means the AI was not asked.
	 */
	public static function write( string $setup_id, string $name, bool $again = false, bool $scheduled = false ): array|WP_Error {
		$blocked = SiteSetup::blocked();
		if ( null !== $blocked ) {
			if ( ! $scheduled ) {
				self::stop( $setup_id );
			}

			return [ 'refusal' => $blocked ];
		}

		$claim = \wp_generate_uuid4();
		$brief = SetupStore::locked(
			static function () use ( $setup_id, $name, $again, $scheduled, $claim ): array|WP_Error|null {
				$setup = SetupStore::read();
				if ( null === $setup || $setup['id'] !== $setup_id || ! isset( $setup['pages'][ $name ] ) ) {
					return new WP_Error( 'plume_setup_none', \__( 'That page is not part of your set-up.', 'plume-pro' ), [ 'status' => 404 ] );
				}
				if ( SetupStore::publishing( $setup ) ) {
					return $scheduled ? null : SetupStore::published();
				}
				$page = $setup['pages'][ $name ];
				// What was found on the site is not the person's word until they have confirmed it.
				if ( $setup['read'] && ! $setup['understood'] ) {
					return new WP_Error( 'plume_setup_unconfirmed', \__( 'Check what Plume understood about you first.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				if ( Drafts::replaces( $page ) ) {
					return new WP_Error( 'plume_setup_unavailable', \__( 'Plume cannot write new versions of your pages yet.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				// A claim means the page has had its request, also one that was killed since.
				if ( $scheduled && ( '' !== $page['claim'] || self::writing( $setup ) || ! \in_array( $name, self::left( $setup ), true ) ) ) {
					return null;
				}
				if ( ! $page['wanted'] ) {
					return new WP_Error( 'plume_setup_unwanted', \__( 'This page is not ticked.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				if ( SetupStore::is_live( $page['claim'], (int) $page['claimed_at'] ) ) {
					return new WP_Error( 'plume_setup_writing', \__( 'This page is still being written.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				if ( self::written( $page ) && ! $again ) {
					return null;
				}
				if ( self::hand_edited( $page ) ) {
					return new WP_Error( 'plume_setup_edited', \__( 'You have changed this page in the editor, so it was left as it is.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				// A claim left behind may have been charged.
				$setup['cut']            = $setup['cut'] || '' !== $page['claim'];
				$setup['pages'][ $name ] = array_replace(
					$page,
					[
						'state'      => 'writing',
						'claim'      => $claim,
						'claimed_at' => \time(),
					]
				);
				SetupStore::save( $setup );

				return self::brief( $setup, $name );
			}
		);
		if ( \is_wp_error( $brief ) ) {
			return $brief;
		}
		if ( null === $brief ) {
			return [ 'refusal' => null ];
		}

		try {
			$got = Pages::write( $brief );
		} catch ( \Throwable ) {
			$got = SiteSetup::unreachable();
		}

		return SetupStore::locked(
			static function () use ( $setup_id, $name, $claim, $got, $scheduled ): array {
				$kept = self::keep( $setup_id, $name, $claim, $got );
				// The screen stops at a refusal, so nothing may carry on behind it.
				if ( ! $scheduled && null !== $kept['refusal'] ) {
					self::forget_asked( $setup_id );
				}

				return $kept;
			},
			true
		);
	}

	/**
	 * Stop writing: forget which pages were asked for and remove the waiting action. A page being
	 * written now is still kept.
	 *
	 * @since NEXT_VERSION
	 * @param string $setup_id Set-up. Not to be called inside the lock, which it waits for.
	 * @return void
	 */
	public static function stop( string $setup_id ): void {
		SetupStore::locked( static fn() => self::forget_asked( $setup_id ), true );
	}

	/**
	 * Carry on writing without the screen: one page, then the next action.
	 *
	 * Stops for good when the set-up is another, nothing is asked for, the feature is off, the person
	 * has lost a right, the licence has ended, no page can be written or the credits are used up.
	 * What was asked for is then forgotten.
	 *
	 * @since NEXT_VERSION
	 * @param string $setup_id Set-up the action was booked for.
	 * @return void
	 */
	public static function carry_on( string $setup_id ): void {
		$setup = SetupStore::read();
		if ( null === $setup || $setup['id'] !== $setup_id || ! $setup['asked'] ) {
			return;
		}

		$previous = \get_current_user_id();
		// The person who asked for the pages, as kept with the set-up.
		\wp_set_current_user( (int) $setup['user'] );
		try {
			if ( ! SiteSetup::may_use() || null !== SiteSetup::blocked() || 0 === Pages::credits_left() ) {
				self::stop( $setup_id );
				return;
			}
			if ( self::cut_off( $setup ) ) {
				$setup = self::give_up_cut_off( $setup_id );
			}
			if ( null === $setup || ! self::left( $setup ) ) {
				self::cancel();
				return;
			}
			// Booked first, so that writing goes on even if this request is killed.
			self::book( $setup_id );
			if ( self::writing( $setup ) ) {
				return;
			}
			SiteSetup::allow_time();
			$written = self::write( $setup_id, self::left( $setup )[0], false, true );
			// Busy or changed just now: the action booked above tries again.
			if ( \is_wp_error( $written ) ) {
				return;
			}
			$setup = SetupStore::read();
			if ( \in_array( $written['refusal']['code'] ?? '', [ 'licence', 'switched_off', 'out_of_credits', 'no_connection', 'no_tools', 'writes_off', 'not_allowed' ], true ) ) {
				self::stop( $setup_id );
			} elseif ( null === $setup || ! self::left( $setup ) ) {
				self::cancel();
			}
		} finally {
			\wp_set_current_user( $previous );
		}
	}

	/**
	 * Have writing carry on in a few minutes, in place of any action already waiting.
	 *
	 * @since NEXT_VERSION
	 * @param string $setup_id Set-up.
	 * @return void
	 */
	public static function book( string $setup_id ): void {
		if ( ! RunPresenter::queue_available() ) {
			return;
		}
		self::cancel();
		// Not unique: Action Scheduler would refuse it while the present one runs.
		\as_schedule_single_action( \time() + self::DELAY, self::HOOK, [ $setup_id ], RunEngine::GROUP );
	}

	/**
	 * Remove the waiting action.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function cancel(): void {
		if ( RunPresenter::queue_available() ) {
			\as_unschedule_all_actions( self::HOOK );
		}
	}

	/**
	 * The pages writing has still to do by itself, in the order of the site.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return string[] Names asked for, still ticked, not written and not changed by hand.
	 */
	public static function left( array $setup ): array {
		$left = array_filter(
			SitePlan::ordered( $setup['pages'] ),
			// New versions are left to the screen until they can be written.
			static fn( array $page, string $name ): bool => $page['wanted'] && ! Drafts::replaces( $page ) && ! self::written( $page )
				&& \in_array( $name, $setup['asked'], true ) && ! self::hand_edited( $page ),
			ARRAY_FILTER_USE_BOTH
		);

		return array_keys( $left );
	}

	/**
	 * Whether a page has its words and is not to be paid for again.
	 *
	 * That includes a page whose second writing was cut off: it still holds the first.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $page Page of the set-up.
	 * @return bool
	 */
	public static function written( array $page ): bool {
		return 'written' === $page['state']
			|| ( '' !== $page['claim'] && $page['sections'] && ! SetupStore::is_live( $page['claim'], (int) $page['claimed_at'] ) );
	}

	/**
	 * The pages being written now.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return string[] Names with a live claim.
	 */
	public static function writing( array $setup ): array {
		return array_keys( array_filter( $setup['pages'], static fn( array $page ): bool => SetupStore::is_live( $page['claim'], (int) $page['claimed_at'] ) ) );
	}

	/**
	 * Whether the person has made the page's draft their own, so that it is not written over.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $page Page of the set-up.
	 * @return bool
	 */
	public static function hand_edited( array $page ): bool {
		$post = $page['post_id'] ? \get_post( $page['post_id'] ) : null;
		// A binned page is thrown away, not changed.
		if ( null === $post || 'trash' === $post->post_status ) {
			return false;
		}
		if ( 'draft' !== $post->post_status ) {
			return true;
		}
		// `hash` is '' for a draft that has been reserved and never filled.
		if ( '' === $page['hash'] ? '' !== $post->post_content : md5( $post->post_content ) !== $page['hash'] ) {
			return true;
		}
		$autosave = \wp_get_post_autosave( $post->ID );

		return $autosave && $autosave->post_modified_gmt > $post->post_modified_gmt;
	}

	/**
	 * What Pages::write() is asked for one page.
	 *
	 * `known` holds only what the person typed, because only that may be written as a contact detail
	 * or an address.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @param string               $name  Page name.
	 * @return array<string, mixed>
	 */
	public static function brief( array $setup, string $name ): array {
		$links   = [];
		$written = [];
		$added   = [];
		foreach ( SitePlan::ordered( $setup['pages'] ) as $other => $page ) {
			if ( $page['added'] ) {
				$added[] = $page['title'];
			}
			if ( $other !== $name && $page['wanted'] ) {
				$links[ $other ] = $page['title'];
				$written         = array_merge( $written, self::words( $page['sections'] ) );
			}
		}
		$left_out = SetupQuestions::left_out( $setup['answers'] );

		return [
			'title'   => $setup['pages'][ $name ]['title'],
			'purpose' => $setup['pages'][ $name ]['purpose'],
			'data'    => [
				'business'        => $setup['business'],
				'summary'         => $setup['summary'],
				'answers'         => SetupQuestions::said( $setup['answers'] ),
				'already_written' => \mb_substr( implode( "\n", $written ), 0, self::MAX_WORDS ),
			] + ( $left_out ? [ 'left_out' => $left_out ] : [] ),
			'links'   => $links,
			'known'   => implode( "\n", array_merge( [ $setup['sentence'] ], SetupQuestions::typed( $setup['answers'] ), $added ) ),
		];
	}

	/**
	 * The pages asked for whose request was killed: claimed, and the claim no longer live.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @return string[] Names.
	 */
	private static function cut_off( array $setup ): array {
		return array_values(
			array_filter(
				$setup['asked'],
				static function ( string $name ) use ( $setup ): bool {
					$page = $setup['pages'][ $name ];

					return '' !== $page['claim'] && ! SetupStore::is_live( $page['claim'], (int) $page['claimed_at'] );
				}
			)
		);
	}

	/**
	 * Give up the pages whose request was killed. They may have been paid for, so only the person
	 * asks for them again.
	 *
	 * @param string $setup_id Set-up.
	 * @return array<string, mixed>|null The set-up as it is now.
	 */
	private static function give_up_cut_off( string $setup_id ): ?array {
		return SetupStore::locked(
			static function () use ( $setup_id ): ?array {
				$setup = SetupStore::read();
				if ( null === $setup || $setup['id'] !== $setup_id ) {
					return null;
				}
				$setup['cut']   = true;
				$setup['asked'] = array_values( array_diff( $setup['asked'], self::cut_off( $setup ) ) );
				SetupStore::save( $setup );

				return $setup;
			},
			true
		);
	}

	/**
	 * Forget which pages were asked for, and the waiting action. Call only inside the lock.
	 *
	 * @param string $setup_id Set-up.
	 * @return void
	 */
	private static function forget_asked( string $setup_id ): void {
		$setup = SetupStore::read();
		if ( null === $setup || $setup['id'] !== $setup_id ) {
			return;
		}
		if ( $setup['asked'] ) {
			$setup['asked'] = [];
			SetupStore::save( $setup );
		}
		self::cancel();
	}

	/**
	 * Keep what came back. Call only inside the lock.
	 *
	 * The cost counts even when the answer is not kept: a late answer whose claim is gone.
	 *
	 * @param string               $setup_id Set-up.
	 * @param string               $name     Page name.
	 * @param string               $claim    The claim made before asking.
	 * @param array<string, mixed> $got      What Pages::write() returned.
	 * @return array{refusal: array{code: string, message: string, url: string}|null}
	 */
	private static function keep( string $setup_id, string $name, string $claim, array $got ): array {
		$setup = SetupStore::read();
		if ( null === $setup || $setup['id'] !== $setup_id ) {
			return [ 'refusal' => null ];
		}
		$credits                             = (int) ( $got['credits'] ?? 0 );
		$setup['spent']                     += $credits;
		$setup['cut']                        = $setup['cut'] || SiteSetup::may_have_charged( $got );
		$setup['pages'][ $name ]['credits'] += $credits;
		$refusal                             = null;

		if ( $setup['pages'][ $name ]['claim'] === $claim && ! SetupStore::publishing( $setup ) ) {
			$page          = &$setup['pages'][ $name ];
			$page['claim'] = '';
			if ( isset( $got['code'] ) ) {
				// A rewrite that failed leaves the page as it was.
				$page['state'] = $page['sections'] ? 'written' : 'failed';
				$refusal       = SiteSetup::with_url( $got );
				// Nothing to act on: the page's row says so and the rest goes on. A page kept as it was needs words.
				if ( 'service_fault' === $got['code'] ) {
					/* translators: %s: page title. */
					$refusal = $page['sections'] ? SiteSetup::with_url( [ 'message' => \sprintf( \__( '%s could not be written. Try again.', 'plume-pro' ), $page['title'] ) ] + $got ) : null;
				}
				$setup['asked'] = array_values( array_diff( $setup['asked'], [ $name ] ) );
				if ( ! self::left( $setup ) ) {
					self::cancel();
				}
			} else {
				$page['state']    = 'written';
				$page['sections'] = $got['sections'];
				$page['to_check'] = $got['to_check'];
			}
			unset( $page );
		}
		SetupStore::save( $setup );

		return [ 'refusal' => $refusal ];
	}

	/**
	 * The words of a section list.
	 *
	 * @param array<int|string, mixed> $node Sections, or anything inside them.
	 * @return string[]
	 */
	private static function words( array $node ): array {
		$words = [];
		foreach ( $node as $key => $value ) {
			if ( \in_array( $key, [ 'type', 'tone', 'layout', 'link', 'picture', 'form' ], true ) ) {
				continue;
			}
			if ( \is_array( $value ) ) {
				$words = array_merge( $words, self::words( $value ) );
			} elseif ( \is_string( $value ) && '' !== $value ) {
				$words[] = $value;
			}
		}

		return $words;
	}
}
