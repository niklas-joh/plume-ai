<?php
/**
 * Publishing and putting back one page that exists.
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
 * The checks, replacing and putting back of one published page that gets a new version. Plume AI
 * does the changing and keeps nothing but what it needs to tell that the page is as it left it.
 * Publisher keeps the put back record and decides the order.
 *
 * @since NEXT_VERSION
 */
final class PagePublisher {

	/**
	 * The new version as Plume AI takes it. The same thing is framed, checked and published, so what
	 * the person sees is what goes live.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @param string               $name  A written page that is written again.
	 * @return array<string, mixed>|null Null when there is nothing to publish.
	 */
	public static function version( array $setup, string $name ): ?array {
		$page    = $setup['pages'][ $name ];
		$version = FrameView::page( $setup, $name );

		return null === $version || ! isset( $version['sections'] ) ? null : $version + [
			'title'    => Drafts::title( $page ),
			'to_check' => $page['to_check'],
			'seen'     => $page['seen'],
		];
	}

	/**
	 * Whether the new version may be written over the page now. Saves nothing.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @param string               $name  Page.
	 * @return array{hash: string, before: array<string, mixed>}|array{code: string, message: string} As Pages::may_replace().
	 */
	public static function check( array $setup, string $name ): array {
		$version = self::version( $setup, $name );

		return null === $version
			? self::not_there()
			: Pages::may_replace( (int) $setup['pages'][ $name ]['from'], $version );
	}

	/**
	 * Write the new version over the page. Call again after a request that was cut off.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup  Set-up.
	 * @param string               $name   Page.
	 * @param array<string, mixed> $before From check(), already stored.
	 * @return array{url: string, hash: string}|array{code: string, message: string}
	 */
	public static function replace( array $setup, string $name, array $before ): array {
		$version = self::version( $setup, $name );

		return null === $version
			? self::not_there()
			: Pages::replace( (int) $setup['pages'][ $name ]['from'], $version, $before );
	}

	/**
	 * Whether a page is exactly as it was before it was written over, so that there is nothing to
	 * put back.
	 *
	 * @since NEXT_VERSION
	 * @param int                  $post_id Page.
	 * @param array<string, mixed> $before  From check().
	 * @return bool
	 */
	public static function untouched( int $post_id, array $before ): bool {
		\clean_post_cache( $post_id );
		if ( (string) \get_post_field( 'post_content', $post_id, 'raw' ) !== $before['content'] ) {
			return false;
		}
		foreach ( $before['settings'] as $key => $value ) {
			if ( \get_metadata_raw( 'post', $post_id, $key, true ) !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Why a page that publishing has still to change is no longer there to change.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Page.
	 * @param string $title   Its title.
	 * @return array{code: string, message: string}|null Null when it is there.
	 */
	public static function gone( int $post_id, string $title ): ?array {
		$status = \get_post_status( $post_id );
		if ( false !== $status && 'trash' !== $status ) {
			return null;
		}

		return [
			'code'    => 'in_bin',
			'message' => \sprintf(
				false === $status
					/* translators: %s: page title. */
					? \__( '%s has been deleted. Put everything back.', 'plume-pro' )
					/* translators: %s: page title. */
					: \__( '%s is in the bin. Restore it, or put everything back.', 'plume-pro' ),
				$title
			),
		];
	}

	/**
	 * Give a page back what it was.
	 *
	 * @since NEXT_VERSION
	 * @param int                  $post_id Page.
	 * @param array<string, mixed> $before  From check().
	 * @return array{reason: string, stays: bool}|null Null when it is back. `stays` says that trying
	 *         again cannot help: the page is gone, or is somebody's own work now.
	 */
	public static function put_back( int $post_id, array $before ): ?array {
		if ( null === \get_post( $post_id ) ) {
			return [
				'reason' => \__( 'It has been deleted.', 'plume-pro' ),
				'stays'  => true,
			];
		}
		$got = Pages::put_back( $post_id, $before );
		if ( ! isset( $got['code'] ) ) {
			return null;
		}

		return [
			'reason' => match ( $got['code'] ) {
				'edited' => empty( $got['kept'] )
					? \__( 'You have changed it since, so it was left.', 'plume-pro' )
					: \__( 'You have changed it since, so it was left. Its earlier version is in the editor.', 'plume-pro' ),
				'locked' => self::locked( $post_id, $got['message'] ),
				default  => $got['message'],
			},
			'stays'  => \in_array( $got['code'], [ 'edited', 'changed', 'page_builder' ], true ),
		];
	}

	/**
	 * Who has the page open, and what to do about it.
	 *
	 * @param int    $post_id Page.
	 * @param string $other   What to say when that cannot be told.
	 * @return string
	 */
	private static function locked( int $post_id, string $other ): string {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$holder = \wp_check_post_lock( $post_id );
		$user   = $holder ? \get_userdata( $holder ) : false;

		return $user
			/* translators: %s: a person's name. */
			? \sprintf( \__( '%s has it open. Put it back when it is closed.', 'plume-pro' ), $user->display_name )
			: $other;
	}

	/**
	 * The refusal for a page with no new version to publish.
	 *
	 * @return array{code: string, message: string}
	 */
	private static function not_there(): array {
		return [
			'code'    => 'changed',
			'message' => \__( 'The new version of this page is no longer there.', 'plume-pro' ),
		];
	}
}
