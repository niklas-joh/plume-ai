<?php
/**
 * What WordPress's own save filters would do to a post's fields.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress filters the body and title for people who may not post any HTML, and other plugins
 * filter them too. The filters are run here without saving, and are never removed.
 *
 * @since NEXT_VERSION
 */
final class SaveCheck {

	/**
	 * A field as it would be stored if the current person saved it.
	 *
	 * @since NEXT_VERSION
	 * @param string $field   Post field, such as post_content.
	 * @param string $value   Value about to be saved, without slashes.
	 * @param int    $post_id Post, or 0 for a new one.
	 * @return string
	 */
	public static function filtered( string $field, string $value, int $post_id ): string {
		return (string) \wp_unslash( \sanitize_post_field( $field, \wp_slash( $value ), $post_id, 'db' ) );
	}

	/**
	 * Whether saving these fields would change any of them.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, string> $fields  Field => value.
	 * @param int                   $post_id Post, or 0 for a new one.
	 * @return bool
	 */
	public static function would_alter( array $fields, int $post_id ): bool {
		foreach ( $fields as $field => $value ) {
			if ( self::filtered( $field, $value, $post_id ) !== $value ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether saving these fields would keep what each of them says.
	 *
	 * For markup from the block editor, which writes a tag such as an image its own way:
	 * WordPress's filters write it differently without changing what it says.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, string> $fields  Field => value.
	 * @param int                   $post_id Post, or 0 for a new one.
	 * @return bool
	 */
	public static function keeps_meaning( array $fields, int $post_id ): bool {
		foreach ( $fields as $field => $value ) {
			$filtered = self::filtered( $field, $value, $post_id );
			if ( $filtered !== $value && self::meaning( $filtered ) !== self::meaning( $value ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A block's opening or closing comment with its settings read, or the comment as it is.
	 *
	 * For people who may not post any HTML, WordPress writes every block's settings out again,
	 * which turns an empty `{}` into `[]` and changes how some characters are escaped.
	 *
	 * @since NEXT_VERSION
	 * @param string $comment Comment text.
	 * @return mixed
	 */
	private static function block_meaning( string $comment ): mixed {
		if ( ! preg_match( '#^\s*(/?wp:[a-z][a-z0-9_/-]*)\s+(\{.*\})\s*(/?)\s*$#s', $comment, $found ) ) {
			return $comment;
		}
		$settings = json_decode( $found[2], true );

		return null === $settings ? $comment : [ $found[1], $settings, $found[3] ];
	}

	/**
	 * What a piece of HTML says, whatever order its attributes are in and however its
	 * characters are written.
	 *
	 * @since NEXT_VERSION
	 * @param string $html HTML.
	 * @return array<int, array<int, mixed>>
	 */
	public static function meaning( string $html ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$tokens    = [];
		while ( $processor->next_token() ) {
			$attributes = [];
			foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
				$attributes[ $name ] = $processor->get_attribute( $name );
			}
			ksort( $attributes );
			$text     = $processor->get_modifiable_text();
			$tokens[] = [ $processor->get_token_name(), $processor->is_tag_closer(), $attributes, '#comment' === $processor->get_token_type() ? self::block_meaning( $text ) : $text ];
		}
		// Reading stops at a tag left unfinished, so losing one has to count as a difference.
		$tokens[] = [ $processor->paused_at_incomplete_token() ];

		return $tokens;
	}
}
