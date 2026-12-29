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
	 * fills it from a custom field, or holds an address the HTML does not, as a background can.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @return bool
	 */
	private static function is_shown( array $block ): bool {
		if ( ! \in_array( $block['blockName'], self::SHOWN, true ) || isset( $block['attrs']['metadata']['bindings'] ) ) {
			return false;
		}

		$html  = \html_entity_decode( $block['innerHTML'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$shown = true;
		$attrs = (array) $block['attrs'];
		\array_walk_recursive(
			$attrs,
			static function ( $value ) use ( $html, &$shown ): void {
				if ( \is_string( $value ) && \preg_match( '#(?:^|url\()\s*[\'"]?(?:https?:)?//#i', $value ) && ! \str_contains( $html, $value ) ) {
					$shown = false;
				}
			}
		);

		return $shown;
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
		$settings = [];
		foreach ( (array) $block['attrs'] as $name => $value ) {
			// A synced pattern is known to people by its title, not its number.
			$settings[] = 'ref' === $name && 'core/block' === $block['blockName']
				? \get_the_title( (int) $value ) . ' (' . (int) $value . ')'
				: $name . ': ' . ( \is_string( $value ) ? $value : \wp_json_encode( $value, JSON_UNESCAPED_SLASHES ) );
		}

		$text = $settings
			/* translators: 1: name of a block, such as "RSS", 2: its settings. */
			? \sprintf( \__( '[%1$s block: %2$s]', 'plume' ), $title, \implode( ', ', $settings ) )
			/* translators: %s: name of a block, such as "Latest Posts". */
			: \sprintf( \__( '[%s block]', 'plume' ), $title );
		// Direction marks can make an address read as something else.
		$text = (string) \preg_replace( '/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text );

		// Not esc_html(), which leaves an entity to be read as the character it names.
		return '<p class="plume-unseen">' . \htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ) . '</p>';
	}
}
