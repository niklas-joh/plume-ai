<?php
/**
 * What a month's run found that was not there before.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Extension\Api;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunPresenter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Only news is told. A new dead link is asked once more a day later, so a site that was down for an
 * evening is never reported; then the chat home gets a card and one email is sent.
 *
 * @since NEXT_VERSION
 */
final class CheckNews {

	public const HOOK = 'plume_pro_site_check_confirm';

	private const SECONDS = 12;

	/**
	 * How many goes in a row may get nowhere before what is left is told as it is.
	 */
	private const TRIES = 20;

	/**
	 * Longer than one go can take, so a go that dies is picked up and two never overlap.
	 */
	private const SAFETY = 600;

	/**
	 * Days the card stays.
	 */
	private const CARD_DAYS = 30;

	/**
	 * Keep what the run that just finished found and the check before it did not.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<string,mixed>|null $before The result of the check before.
	 */
	public static function collect( ?array $before ): void {
		$saved = CheckStore::update(
			static function ( array $check ) use ( $before ): array {
				$known = array_fill_keys( array_column( $before['rows'] ?? [], 'key' ), true );
				$rows  = [];
				$ask   = [];
				foreach ( $check['result']['rows'] ?? [] as $row ) {
					if ( isset( $known[ $row['key'] ] ) || isset( $check['left'][ $row['key'] ] ) ) {
						continue;
					}
					$rows[] = $row['key'];
					// The site's own missing pages were not asked twice in the run either.
					if ( 'local' !== $row['why'] ) {
						$ask[ $row['url'] ] = true;
					}
				}
				$pages = [];
				foreach ( array_keys( $check['result']['pages'] ?? [] ) as $post_id ) {
					if ( ! isset( $before['pages'][ $post_id ] ) && ! isset( $check['left'][ 'd_' . $post_id ] ) ) {
						$pages[] = (int) $post_id;
					}
				}
				$check['news'] = [] === $rows && [] === $pages ? null : [
					'rows'      => $rows,
					'pages'     => $pages,
					'ask'       => array_map( 'strval', array_keys( $ask ) ),
					'confirmed' => false,
					'at'        => time(),
					'tries'     => 0,
				];

				return $check;
			}
		);
		if ( ! \is_wp_error( $saved ) && null !== $saved['news'] ) {
			self::queue( DAY_IN_SECONDS );
		}
	}

	/**
	 * Put the second look in the queue, instead of any already waiting.
	 *
	 * @param int $delay Seconds from now.
	 */
	private static function queue( int $delay ): void {
		if ( RunPresenter::queue_available() ) {
			\as_unschedule_all_actions( self::HOOK );
			\as_schedule_single_action( time() + $delay, self::HOOK, [], RunEngine::GROUP );
		}
	}

	/**
	 * Remove any waiting second look.
	 *
	 * @since NEXT_VERSION
	 */
	public static function cancel(): void {
		if ( RunPresenter::queue_available() && \as_has_scheduled_action( self::HOOK ) ) {
			\as_unschedule_all_actions( self::HOOK );
		}
	}

	/**
	 * Put back a second look that went missing, for news less than a week old.
	 *
	 * @since NEXT_VERSION
	 */
	public static function heal(): void {
		if ( \as_has_scheduled_action( self::HOOK ) ) {
			return;
		}
		$news = CheckStore::get()['news'];
		if ( null !== $news && ! $news['confirmed'] && $news['at'] > time() - WEEK_IN_SECONDS ) {
			self::queue( HOUR_IN_SECONDS );
		}
	}

	/**
	 * Forget news not yet told, so nothing tells it later.
	 *
	 * @since NEXT_VERSION
	 */
	public static function drop_unconfirmed(): void {
		self::cancel();
		CheckStore::update(
			static function ( array $check ): array {
				if ( null !== $check['news'] && ! $check['news']['confirmed'] ) {
					$check['news'] = null;
				}

				return $check;
			}
		);
	}

	/**
	 * The second look: ask the new dead addresses again, then tell what is still so.
	 *
	 * @since NEXT_VERSION
	 */
	public static function confirm(): void {
		$check = CheckStore::get();
		$news  = $check['news'];
		if ( null === $news || $news['confirmed'] ) {
			return;
		}
		// Background work switched off for now, or a check under way: come back, for up to a week.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A filter Plume has had since 2.5.0.
		if ( true !== \apply_filters( 'plume_background_runs_enabled', true ) || CheckView::running( $check ) ) {
			if ( $news['at'] < time() - WEEK_IN_SECONDS ) {
				self::drop_unconfirmed();
			} else {
				self::queue( HOUR_IN_SECONDS );
			}
			return;
		}
		$switches = CheckSchedule::switches();
		if ( ! SiteCheck::enabled() || ! SiteCheck::licensed() || ! $switches['monthly'] || ! CheckSchedule::may_run( $switches['user'] ) ) {
			self::drop_unconfirmed();
			return;
		}

		// Beside an older Plume AI nothing outside can be asked again, and asking would take findings off the list.
		if ( ! Api::supports( 'web.request' ) ) {
			self::drop_unconfirmed();
			return;
		}

		// Counted before the work, so a go that dies every time still ends.
		if ( $news['tries'] >= self::TRIES ) {
			self::tell( $switches['user'] );
			return;
		}
		self::count( $news['tries'] + 1 );
		self::queue( self::SAFETY );

		$until = microtime( true ) + self::SECONDS;
		$left  = $news['ask'];
		while ( $left && microtime( true ) < $until ) {
			$url     = (string) array_shift( $left );
			$verdict = LinkChecker::check( $url )['verdict'];
			self::settle( $url, LinkChecker::DEAD === $verdict );
		}

		if ( $left ) {
			self::queue( MINUTE_IN_SECONDS );
			return;
		}
		self::tell( $switches['user'] );
	}

	/**
	 * The findings among the news that the current person still has to decide about.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array{rows: array<int,array<string,mixed>>, pages: array<int,array<string,mixed>>}
	 */
	public static function mine(): array {
		$check = CheckStore::get();
		$news  = $check['news'];
		if ( null === $news || ! $news['confirmed'] ) {
			return [
				'rows'  => [],
				'pages' => [],
			];
		}
		$open = CheckView::open( $check );

		return [
			'rows'  => array_values( array_filter( $open['rows'], static fn( array $row ): bool => in_array( $row['key'], $news['rows'], true ) ) ),
			'pages' => array_values( array_intersect_key( $open['pages'], array_flip( $news['pages'] ) ) ),
		];
	}

	/**
	 * The card for the chat home, while some of the news is still open.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array{title: string, text: string, url: string}|null
	 */
	public static function card(): ?array {
		if ( ! SiteCheck::enabled() || ! SiteCheck::licensed() || ! SiteCheck::may_use() || ! Api::supports( 'content.descriptions' ) ) {
			return null;
		}
		$check = CheckStore::get();
		$news  = $check['news'];
		if ( null === $news || ! $news['confirmed'] || $news['at'] < time() - self::CARD_DAYS * DAY_IN_SECONDS ) {
			return null;
		}
		// The screen would not show the findings while a check runs or after one failed.
		if ( CheckView::running( $check ) || (int) ( $check['result']['checked'] ?? 0 ) < $check['started'] ) {
			return null;
		}
		$mine  = self::mine();
		$parts = [];
		if ( $mine['rows'] ) {
			/* translators: %s: number of dead links. */
			$parts[] = sprintf( \_n( '%s dead link', '%s dead links', count( $mine['rows'] ), 'plume-pro' ), \number_format_i18n( count( $mine['rows'] ) ) );
		}
		if ( $mine['pages'] ) {
			/* translators: %s: number of pages. */
			$parts[] = sprintf( \_n( '%s page without a description', '%s pages without a description', count( $mine['pages'] ), 'plume-pro' ), \number_format_i18n( count( $mine['pages'] ) ) );
		}

		return $parts ? [
			'title' => \__( 'Site check', 'plume-pro' ),
			'text'  => implode( ', ', $parts ),
			'url'   => SiteCheck::url(),
		] : null;
	}

	/**
	 * Keep how many goes have got nowhere.
	 *
	 * @param int $tries How many.
	 */
	private static function count( int $tries ): void {
		CheckStore::update(
			static function ( array $check ) use ( $tries ): array {
				if ( null !== $check['news'] ) {
					$check['news']['tries'] = $tries;
				}

				return $check;
			}
		);
	}

	/**
	 * Take one address off the list to ask. One that answers, or cannot be told, is not a dead link.
	 *
	 * @param string $url  The address.
	 * @param bool   $dead Whether it is still plainly dead.
	 */
	private static function settle( string $url, bool $dead ): void {
		CheckStore::update(
			static function ( array $check ) use ( $url, $dead ): array {
				if ( null === $check['news'] ) {
					return $check;
				}
				$check['news']['ask']   = array_values( array_diff( $check['news']['ask'], [ $url ] ) );
				$check['news']['tries'] = 0;
				if ( ! $dead && null !== $check['result'] ) {
					$check['result']['rows'] = array_values( array_filter( $check['result']['rows'], static fn( array $row ): bool => $row['url'] !== $url ) );
				}

				return $check;
			}
		);
	}

	/**
	 * Mark the news as told, once, and send the email.
	 *
	 * @param int $user_id Who the month runs as.
	 */
	private static function tell( int $user_id ): void {
		$mine  = false;
		$saved = CheckStore::update(
			static function ( array $check ) use ( &$mine ): array {
				if ( null !== $check['news'] && ! $check['news']['confirmed'] ) {
					$check['news']['confirmed'] = true;
					$check['news']['at']        = time();
					$mine                       = true;
				}

				return $check;
			}
		);
		self::cancel();
		if ( $mine && ! \is_wp_error( $saved ) ) {
			CheckMail::send( $user_id );
		}
	}
}
