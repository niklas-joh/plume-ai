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
}
