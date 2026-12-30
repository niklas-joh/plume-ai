<?php
/**
 * Names, in what a person reviews, the blocks its words cannot show.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The review compares words. A block such as Latest Posts or RSS holds none, because the site
 * draws it from its settings, so it could be approved without ever having shown. A line with the
 * block's name and settings is put in it, in the review only.
 *
 * Internal to Plume.
 *
 * @since NEXT_VERSION
 */
final class UnseenBlocks {

	/**
	 * Blocks that visitors see as their own HTML, which the review draws. Any other is named.
	 */
	private const SHOWN = [
		'core/audio',
		'core/button',
		'core/buttons',
		'core/code',
		'core/column',
		'core/columns',
		'core/cover',
		'core/details',
		'core/embed',
		'core/file',
		'core/freeform',
		'core/gallery',
		'core/group',
		'core/heading',
		'core/image',
		'core/list',
		'core/list-item',
		'core/media-text',
		// The review already reports these two page breaks.
		'core/more',
		'core/nextpage',
		'core/paragraph',
		'core/preformatted',
		'core/pullquote',
		'core/quote',
		'core/separator',
		// Its code is its text.
		'core/shortcode',
		'core/social-links',
		'core/table',
		'core/verse',
		'core/video',
	];

	/**
	 * Settings that only change how a block looks, which the review shows for no block.
	 */
	private const LOOKS = [ 'align', 'backgroundColor', 'className', 'fontSize', 'gradient', 'layout', 'style', 'textColor' ];

	/**
	 * Minimum plain-text length to omit a setting value already in the block's visible words.
	 * A short value can match a word by chance.
	 */
	private const MIN_ECHOED_LENGTH = 20;

	/**
	 * A version of a body as the review should read it.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Block content.
	 * @return string The same content when there is nothing to name.
	 */
	public static function named( string $content ): string {
		$blocks = \parse_blocks( $content );

		return self::name_in( $blocks ) ? \serialize_blocks( $blocks ) : $content;
	}

	/**
	 * Put a line naming each unseen block at its start.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks, changed in place.
	 * @return bool Whether any was named.
	 */
	private static function name_in( array &$blocks ): bool {
		$named = false;
		foreach ( $blocks as &$block ) {
			$named = self::name_in( $block['innerBlocks'] ) || $named;
			if ( null !== $block['blockName'] && ! self::is_shown( $block ) ) {
				\array_unshift( $block['innerContent'], self::line( $block ) );
				$named = true;
			}
		}

		return $named;
	}

	/**
	 * Whether a block's HTML says all that visitors get from it. It does not when a setting
	 * fills it from a custom field or the featured image, or holds an address the HTML only
	 * styles with, if at all, as a background can.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @return bool
	 */
	private static function is_shown( array $block ): bool {
		$attrs = (array) $block['attrs'];
		if ( ! \in_array( $block['blockName'], self::SHOWN, true ) || isset( $attrs['metadata']['bindings'] ) || ! empty( $attrs['useFeaturedImage'] ) ) {
			return false;
		}

		// The review draws no styles, so an address in one is not on screen.
		$html = (string) \preg_replace( '/\sstyle\s*=\s*("[^"]*"|\'[^\']*\')/i', '', $block['innerHTML'] );
		$html = \html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return ! self::holds_address( $attrs, $html );
	}

	/**
	 * Whether a setting, however deep, is an address on the web that a text does not hold.
	 *
	 * @param mixed  $value Setting.
	 * @param string $text  Text to look in.
	 * @return bool
	 */
	private static function holds_address( mixed $value, string $text = '' ): bool {
		if ( \is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::holds_address( $item, $text ) ) {
					return true;
				}
			}

			return false;
		}

		return \is_string( $value )
			&& \preg_match( '#(?:^|url\()\s*[\'"]?(?:https?:)?//#i', $value )
			&& ( '' === $text || ! \str_contains( $text, $value ) );
	}

	/**
	 * A setting without what the review already shows: long writing that is also in the block.
	 *
	 * @param mixed  $value Setting.
	 * @param string $words The block's words.
	 * @return mixed Null when nothing is left to say.
	 */
	private static function unsaid( mixed $value, string $words ): mixed {
		if ( \is_array( $value ) ) {
			$left = [];
			foreach ( $value as $key => $item ) {
				$item = self::unsaid( $item, $words );
				if ( null !== $item ) {
					$left[ $key ] = $item;
				}
			}

			return [] === $left && [] !== $value ? null : $left;
		}
		if ( ! \is_string( $value ) ) {
			return $value;
		}

		// Markup can hold an address its words do not, so only plain writing is left out.
		return \strlen( $value ) >= self::MIN_ECHOED_LENGTH && \wp_strip_all_tags( $value ) === $value && \str_contains( $words, $value ) ? null : $value;
	}

	/**
	 * A synced pattern is known to people by its title, not its number. Only a pattern the
	 * person may read is named, as the number can be any post's.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	private static function pattern( int $id ): string {
		$post = $id > 0 ? \get_post( $id ) : null;

		return $post && 'wp_block' === $post->post_type && \current_user_can( 'read_post', $id )
			? \html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . ' (' . $id . ')'
			: (string) $id;
	}

	/**
	 * The line that stands for a block, such as "[RSS block: feedURL: https://example.com/feed]".
	 * The class lets the review leave it out of the post's length.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @return string
	 */
	private static function line( array $block ): string {
		$type     = \WP_Block_Type_Registry::get_instance()->get_registered( $block['blockName'] );
		$title    = $type && $type->title ? $type->title : $block['blockName'];
		$words    = \html_entity_decode( \wp_strip_all_tags( $block['innerHTML'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$settings = [];
		foreach ( (array) $block['attrs'] as $name => $value ) {
			if ( 'ref' === $name && 'core/block' === $block['blockName'] ) {
				$settings[] = self::pattern( (int) $value );
				continue;
			}
			$value = \in_array( $name, self::LOOKS, true ) && ! self::holds_address( $value ) ? null : self::unsaid( $value, $words );
			if ( null !== $value ) {
				$settings[] = $name . ': ' . ( \is_string( $value ) ? $value : \wp_json_encode( $value, JSON_UNESCAPED_SLASHES ) );
			}
		}

		$text = $settings
			/* translators: 1: name of a block, such as "RSS", 2: its settings. */
			? \sprintf( \__( '[%1$s block: %2$s]', 'plume' ), $title, \implode( ', ', $settings ) )
			/* translators: %s: name of a block, such as "Latest Posts". */
			: \sprintf( \__( '[%s block]', 'plume' ), $title );
		// Direction marks can make an address read as something else.
		$text = (string) \preg_replace( '/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text );

		// Not esc_html(), which leaves an entity to be read as the character it names.
		// ReviewLength.jsx strips these lines by this class name before counting words.
		return '<p class="plume-unseen">' . \htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ) . '</p>';
	}
}
