<?php
/**
 * The site check: dead links and missing search descriptions.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Extension\Content;
use Plume\Pro\Admin\SiteCheckPage;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Skills\PlanMyWeek;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Who may run the check, whether it is on, and the ways into it.
 *
 * @since NEXT_VERSION
 */
final class SiteCheck {

	/**
	 * Seconds between two checks somebody asks for.
	 */
	private const APART = 600;

	/**
	 * Asked instead of the licence, for tests.
	 *
	 * @var callable|null
	 */
	private static $licence_check = null;

	/**
	 * Hook the screen, its routes and the background steps.
	 *
	 * @since NEXT_VERSION
	 */
	public static function register(): void {
		RunEngine::add_handler( CheckRun::SKILL, new CheckRun() );
		\add_action( 'rest_api_init', [ CheckRestController::class, 'register_routes' ] );
		SiteCheckPage::register();
		CheckSchedule::register();
	}

	/**
	 * Start a check, one at a time.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param int  $user_id Who it runs as.
	 * @param bool $monthly Whether it is the month's own run, which tells what is new.
	 * @return array<string,mixed>|\WP_Error The check as saved.
	 */
	public static function begin( int $user_id, bool $monthly ) {
		return CheckStore::update(
			static function ( array $check ) use ( $user_id, $monthly ) {
				if ( CheckView::running( $check ) ) {
					return new \WP_Error( 'running', \__( 'A check is already running.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				$ready = null !== $check['result'] && (int) $check['result']['checked'] >= $check['started'];
				if ( ! $monthly && $ready && $check['started'] > time() - self::APART ) {
					return new \WP_Error( 'too_soon', \__( 'This site was checked a few minutes ago. Try again shortly.', 'plume-pro' ), [ 'status' => 429 ] );
				}
				CheckStore::save_work( null );
				$last             = $check;
				$check['token']   = \wp_generate_uuid4();
				$check['monthly'] = $monthly;
				if ( $monthly ) {
					$check['news'] = null;
				}
				// Kept before the run exists, since its first step may start at once.
				CheckStore::write( $check );
				$run = ( new RunEngine() )->start( CheckRun::SKILL, $user_id, 0, $monthly ? 'schedule' : 'now', $check['token'] );
				if ( \is_wp_error( $run ) ) {
					// What was changed from the last check is still known as its own.
					CheckStore::write( $last );
					return $run;
				}
				$check['run']      = $run;
				$check['started']  = time();
				$check['user']     = $user_id;
				$check['progress'] = [];

				return $check;
			}
		);
	}

	/**
	 * Ask something else whether there is a licence, for tests.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param callable|null $check The check, or null for the real one.
	 */
	public static function check_licence_with( ?callable $check ): void {
		self::$licence_check = $check;
	}

	/**
	 * Whether the check is on. It is unless a site switches it off.
	 *
	 * @since NEXT_VERSION
	 */
	public static function enabled(): bool {
		/**
		 * Switches the site check off. Changes already made can still be put back.
		 *
		 * @since NEXT_VERSION
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) \apply_filters( 'plume_pro_site_check_enabled', true );
	}

	/**
	 * Whether the site has a licence.
	 *
	 * @since NEXT_VERSION
	 */
	public static function licensed(): bool {
		return null !== self::$licence_check ? (bool) ( self::$licence_check )() : PlanMyWeek::has_licence();
	}

	/**
	 * Whether this person may use the check: somebody who edits and publishes other people's posts and
	 * pages, and who the site lets use Plume. Each item is checked again on its own.
	 *
	 * @since NEXT_VERSION
	 */
	public static function may_use(): bool {
		if ( ! \current_user_can( 'edit_others_posts' ) || ! \current_user_can( 'publish_posts' )
			|| ! \current_user_can( 'edit_others_pages' ) || ! \current_user_can( 'publish_pages' ) ) {
			return false;
		}
		$refusal = Content::refusal();

		return null === $refusal || 'not_allowed' !== $refusal['code'];
	}

	/**
	 * Why nothing new can be done now, or null. Putting back and leaving stay open.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array{code: string, message: string, url: string}|null
	 */
	public static function blocked(): ?array {
		if ( ! self::enabled() ) {
			return [
				'code'    => 'switched_off',
				'message' => \__( 'The site check is switched off.', 'plume-pro' ),
				'url'     => '',
			];
		}
		if ( ! self::licensed() ) {
			return [
				'code'    => 'licence',
				'message' => \__( 'Your Plume Pro licence has ended. You can still put changes back.', 'plume-pro' ),
				'url'     => Freemius::licence_page_url(),
			];
		}

		return null;
	}

	/**
	 * Why nothing can be changed here although a check can still be run, or null.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array{code: string, message: string, url: string}|null
	 */
	public static function read_only(): ?array {
		$refusal = Content::refusal();
		if ( null === $refusal ) {
			return null;
		}

		return [
			'code'    => $refusal['code'],
			'message' => $refusal['message'],
			'url'     => 'writes_off' === $refusal['code'] && \current_user_can( 'manage_options' ) ? \admin_url( 'admin.php?page=plume-settings' ) : '',
		];
	}

	/**
	 * Whether a saved search description would be printed, and what writing one costs.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array{printed: bool, off: string, credits: int}
	 */
	public static function description_status(): array {
		return Content::description_status();
	}

	/**
	 * The screen's address.
	 *
	 * @since NEXT_VERSION
	 */
	public static function url(): string {
		return \admin_url( 'admin.php?page=' . SiteCheckPage::SLUG );
	}

	/**
	 * The row on the chat home.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array<int,array{list: string, label: string, url: string}>
	 */
	public static function starters(): array {
		if ( ! self::enabled() || ! self::licensed() || ! self::may_use() ) {
			return [];
		}

		return [
			[
				'list'  => 'check',
				'label' => \__( 'Find dead links and missing search descriptions', 'plume-pro' ),
				'url'   => self::url(),
			],
		];
	}
}
