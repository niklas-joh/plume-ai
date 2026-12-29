<?php
/**
 * The one email a month.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sent through the site's own `wp_mail()`, to the administrator the month runs as and nobody else.
 *
 * The findings quote text from the site, so nothing in them may become a link in a mail program: tags
 * are stripped, anything shaped like an address is replaced, and the dead address itself is left out.
 *
 * @since NEXT_VERSION
 */
final class CheckMail {

	private const FINDINGS = 5;

	/**
	 * Send the news to the person the month runs as, when they asked to be emailed.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param int $user_id That person.
	 */
	public static function send( int $user_id ): void {
		$switches = CheckSchedule::switches();
		$user     = \get_userdata( $user_id );
		if ( ! $switches['email'] || $switches['user'] !== $user_id || ! $user || ! \is_email( $user->user_email ) ) {
			return;
		}
		if ( $switches['mailed'] > time() - CheckSchedule::APART * DAY_IN_SECONDS ) {
			return;
		}

		$previous = \get_current_user_id();
		\wp_set_current_user( $user_id );
		$switched = \switch_to_user_locale( $user_id );
		try {
			$found = CheckNews::mine();
			if ( [] === $found['rows'] && [] === $found['pages'] ) {
				return;
			}
			// Kept before sending, so it can never go twice. A send that fails is not repeated.
			CheckSchedule::change( static fn( array $now ): array => [ 'mailed' => time() ] + $now );
			$subject = self::subject( count( $found['rows'] ), count( $found['pages'] ) );
			\wp_mail( $user->user_email, $subject, self::body( $subject, $found ), [ 'Content-Type: text/html; charset=UTF-8' ] );
		} finally {
			if ( $switched ) {
				\restore_previous_locale();
			}
			\wp_set_current_user( $previous );
		}
	}

	/**
	 * Text from the site, made safe to show in an email: no tags, and nothing a mail program would
	 * turn into a link or a number to call. Escaping is left to the caller.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $text   The text.
	 * @param int    $length Most characters kept.
	 */
	public static function safe( string $text, int $length = 60 ): string {
		$text = \wp_strip_all_tags( $text );
		// Until nothing changes, so an address written as entities twice over is still seen as one.
		do {
			$before = $text;
			$text   = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		} while ( $text !== $before );
		// Invisible characters can hide an address from the pattern below.
		$text = (string) preg_replace( '/[\p{Cf}\x{034F}\x{180B}-\x{180F}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]+/u', '', $text );
		$text = strtr(
			$text,
			[
				'．' => '.',
				'。' => '.',
				'｡' => '.',
				'․' => '.',
				'＠' => '@',
				'：' => ':',
				'／' => '/',
				'∕' => '/',
				'⁄' => '/',
			]
		);
		$text = self::unlink( $text );
		// Nine digits or more, as a phone number is written.
		$text = (string) preg_replace( '~\+?(?:\p{Nd}[\s()./\p{Pd}]{0,3}){8,}\p{Nd}~u', \__( 'a number', 'plume-pro' ), $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( mb_strlen( $text ) > $length ) {
			$text = rtrim( mb_substr( $text, 0, $length - 1 ) ) . '…';
		}

		// Again, as replacing a number or cutting the text short can leave what reads as an address.
		return self::unlink( $text );
	}

	/**
	 * Put words in place of anything a mail program would turn into a link.
	 *
	 * @param string $text Text without tags or entities.
	 */
	private static function unlink( string $text ): string {
		return (string) preg_replace(
			'~(?:[a-z][a-z0-9+.\-]*:/|mailto:|tel:|www\.)\S*'
			. '|\S+@\S+'
			. '|(?:[\p{L}\p{M}\p{N}_\-]+\.)+(?:xn--[a-z0-9\-]+|\p{L}[\p{L}\p{M}]+)(?![\p{L}\p{N}])(?:[:/?\#]\S*)?'
			. '|(?<![\p{N}.])\p{N}{1,3}(?:\.\p{N}{1,3}){3}(?:[:/]\S*)?~iu',
			\__( 'a link', 'plume-pro' ),
			$text
		);
	}

	/**
	 * Counts only, never text from the site.
	 *
	 * @param int $links Dead links.
	 * @param int $pages Pages to describe.
	 */
	private static function subject( int $links, int $pages ): string {
		/* translators: %s: number of dead links. */
		$dead = sprintf( \_n( '%s dead link', '%s dead links', $links, 'plume-pro' ), \number_format_i18n( $links ) );
		/* translators: %s: number of pages. */
		$describe = sprintf( \_n( '%s page to describe', '%s pages to describe', $pages, 'plume-pro' ), \number_format_i18n( $pages ) );
		if ( ! $pages ) {
			return $dead;
		}

		/* translators: 1: the phrase for the dead links, 2: the phrase for the pages to describe. */
		return $links ? sprintf( \__( '%1$s and %2$s', 'plume-pro' ), $dead, $describe ) : $describe;
	}

	/**
	 * Escape text from the site. Unlike esc_html(), an entity in it is shown as written and never
	 * read, so it cannot put a dot or a colon back into an address.
	 *
	 * @param string $text The text.
	 */
	private static function escape( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Up to five findings, from text that somebody with editing rights wrote.
	 *
	 * @param array{rows: array<int,array<string,mixed>>, pages: array<int,array<string,mixed>>} $found The news.
	 * @return array<int,array{0: string, 1: string}> Escaped title and line.
	 */
	private static function findings( array $found ): array {
		$list = [];
		foreach ( $found['rows'] as $row ) {
			$title = self::title( $row['item'] );
			if ( null === $title ) {
				continue;
			}
			$words = self::safe( (string) $row['words'] );
			// The words just before and after the link. Cleaned whole and only then shortened, so that no
			// address is cut into something the cleaning misses.
			$before = self::safe( (string) $row['before'], 1000 );
			if ( mb_strlen( $before ) > 40 ) {
				$before = '…' . preg_replace( '/^\S*\s/u', '', mb_substr( $before, -40 ) );
			}
			$after  = self::safe( (string) $row['after'], 40 );
			$list[] = [
				self::escape( $title ),
				self::escape( '' === $before ? '' : $before . ' ' )
				. '<span style="text-decoration:underline;text-decoration-color:#cf4327;text-decoration-thickness:2px">'
				. self::escape( '' === $words ? \__( 'a link', 'plume-pro' ) : $words ) . '</span>'
				. self::escape( preg_match( '/^\p{P}+(?=\s|$)/u', $after ) || '' === $after ? $after : ' ' . $after ),
			];
		}
		foreach ( $found['pages'] as $page ) {
			$title = self::title(
				[
					'kind' => 'post',
					'id'   => $page['id'],
				]
			);
			if ( null !== $title ) {
				$list[] = [ self::escape( $title ), \esc_html__( 'No search description', 'plume-pro' ) ];
			}
		}

		return array_slice( $list, 0, self::FINDINGS );
	}

	/**
	 * What to call an item in the email, or null when its text is not to be quoted: a page as a visitor
	 * gets it can hold anybody's words, and so can a post by somebody who may not edit.
	 *
	 * @param array<string,mixed> $item The item.
	 */
	private static function title( array $item ): ?string {
		// Named here, in the reader's language, and not as the background run stored it.
		if ( 'menu' === $item['kind'] ) {
			return \__( 'Menu', 'plume-pro' );
		}
		if ( 'widget' === $item['kind'] || 'classic' === $item['kind'] ) {
			return \__( 'Widget', 'plume-pro' );
		}
		$post = 'post' === $item['kind'] ? \get_post( (int) $item['id'] ) : null;
		if ( ! $post instanceof \WP_Post || ! \user_can( (int) $post->post_author, 'edit_posts' ) ) {
			return null;
		}
		if ( 'wp_navigation' === $post->post_type ) {
			return \__( 'Menu', 'plume-pro' );
		}
		if ( 'wp_template_part' === $post->post_type && 'footer' === $post->post_name ) {
			return \__( 'Footer', 'plume-pro' );
		}
		$title = self::safe( $post->post_title );

		return '' === $title ? \__( '(no title)', 'plume-pro' ) : $title;
	}

	/**
	 * The message.
	 *
	 * @param string                                                                             $subject Its subject.
	 * @param array{rows: array<int,array<string,mixed>>, pages: array<int,array<string,mixed>>} $found   The news.
	 */
	private static function body( string $subject, array $found ): string {
		$screen = SiteCheck::url();
		$html   = '<div' . ( \is_rtl() ? ' dir="rtl"' : '' ) . ' style="max-width:560px;margin:0 auto;padding:24px;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#0b2340;font-size:16px;line-height:1.5">'
			. '<h1 style="font-size:20px;margin:0 0 4px">' . \esc_html( $subject ) . '</h1>'
			. '<p style="margin:0 0 24px;color:#646970;font-size:14px">'
			. \esc_html( \wp_specialchars_decode( (string) \get_bloginfo( 'name' ), ENT_QUOTES ) )
			/* translators: the date an email about a site check was sent, as a PHP date format. */
			. ' · ' . \esc_html( (string) \wp_date( \__( 'j F', 'plume-pro' ) ) )
			. '</p>';
		foreach ( self::findings( $found ) as [ $title, $line ] ) {
			$html .= '<p style="margin:0 0 16px"><strong>' . $title . '</strong><br>' . $line . '</p>';
		}

		return $html
			. '<p style="margin:24px 0"><a href="' . \esc_url( $screen ) . '" style="display:inline-block;background:#0b2340;color:#ffffff;text-decoration:none;font-weight:600;padding:12px 20px;border-radius:10px">'
			. \esc_html__( 'Open the site check', 'plume-pro' ) . '</a></p>'
			// Opening it changes nothing: the switch is at the top of that screen.
			. '<p style="margin:0;font-size:13px"><a href="' . \esc_url( $screen ) . '" style="color:#646970">' . \esc_html__( 'Stop these emails', 'plume-pro' ) . '</a></p>'
			. '</div>';
	}
}
