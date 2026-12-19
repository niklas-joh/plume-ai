<?php
/**
 * The "your plan is ready" notice of Plan my week.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

use Plume\Pro\Licensing\Freemius;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps one short note about the last finished Plan my week run and shows it on Plume's screens and the Dashboard.
 *
 * A run that waits for batch results can end hours after it began, long after the person has left the page, so
 * this is how they find out. The note is plain text, written by the run when it ends and overwritten by the next
 * one. It holds a sentence Plume Pro or Plume AI wrote (never model output), cut to a fixed length, and it is
 * printed escaped and only to people who can manage the site. It carries no link to buy or upgrade anything.
 *
 * @since NEXT_VERSION
 */
final class PlanMyWeekNotice {

	/**
	 * Option holding `[ 'text' => string, 'time' => int ]`. Not autoloaded.
	 *
	 * @since NEXT_VERSION
	 */
	public const OPTION = 'plume_pro_plan_week_notice';

	/**
	 * The `admin-post.php` action behind the dismiss link.
	 *
	 * @since NEXT_VERSION
	 */
	public const ACTION_DISMISS = 'plume_pro_plan_week_dismiss';

	/**
	 * Most characters kept of a note.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_LENGTH = 300;

	/**
	 * Seconds a note is shown for, three days.
	 *
	 * @since NEXT_VERSION
	 */
	public const LIFETIME = 259200;

	/**
	 * Hook the notice and the dismiss handler.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_notices', [ self::class, 'render' ] );
		add_action( 'admin_post_' . self::ACTION_DISMISS, [ self::class, 'handle_dismiss' ] );
	}

	/**
	 * Keep a note about a run that has just ended, replacing the last one.
	 *
	 * @since NEXT_VERSION
	 * @param string $text One plain sentence.
	 * @return void
	 */
	public static function record( string $text ): void {
		$clean = trim( sanitize_text_field( $text ) );
		if ( '' === $clean ) {
			return;
		}

		update_option(
			self::OPTION,
			[
				'text' => mb_substr( $clean, 0, self::MAX_LENGTH ),
				'time' => time(),
			],
			false
		);
	}

	/**
	 * The note to show, or null when there is none, it is malformed or it is older than LIFETIME.
	 *
	 * @since NEXT_VERSION
	 * @return array{text: string, time: int}|null
	 */
	public static function current(): ?array {
		$note = get_option( self::OPTION, null );
		if ( ! is_array( $note ) || ! isset( $note['text'], $note['time'] ) || ! is_string( $note['text'] ) || ! is_int( $note['time'] ) ) {
			return null;
		}
		if ( '' === $note['text'] || $note['time'] < time() - self::LIFETIME ) {
			return null;
		}

		return [
			'text' => $note['text'],
			'time' => $note['time'],
		];
	}

	/**
	 * Print the note, on the Dashboard and on Plume's own screens, to people who can manage the site.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = null !== $screen ? (string) $screen->id : '';
		if ( 'dashboard' !== $id && ! str_contains( $id, Freemius::PARENT_MENU ) ) {
			return;
		}
		$note = self::current();
		if ( null === $note ) {
			return;
		}

		$dismiss = wp_nonce_url(
			add_query_arg(
				[
					'action' => self::ACTION_DISMISS,
					't'      => $note['time'],
				],
				admin_url( 'admin-post.php' )
			),
			self::ACTION_DISMISS
		);
		printf(
			'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a> <a href="%5$s">%6$s</a></p></div>',
			esc_html__( 'Plan my week:', 'plume-pro' ),
			esc_html( $note['text'] ),
			esc_url( admin_url( 'admin.php?page=plume-activity' ) ),
			esc_html__( 'See Activity', 'plume-pro' ),
			esc_url( $dismiss ),
			esc_html__( 'Hide this note', 'plume-pro' )
		);
	}

	/**
	 * Remove the note when its owner follows the dismiss link. Only the note the link was made for goes, so a
	 * page left open cannot dismiss a newer one.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function handle_dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to use Plan my week.', 'plume-pro' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::ACTION_DISMISS );

		$time = isset( $_GET['t'] ) ? absint( wp_unslash( $_GET['t'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked above; cleaned by absint().
		$note = self::current();
		if ( null !== $note && $note['time'] === $time ) {
			delete_option( self::OPTION );
		}

		$back = wp_get_referer();
		wp_safe_redirect( is_string( $back ) && '' !== $back ? $back : admin_url() );
		exit;
	}
}
