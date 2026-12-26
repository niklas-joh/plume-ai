<?php
/**
 * Default no-op stand-ins for WordPress functions that many unrelated tests reach
 * indirectly, so each test class does not have to stub them.
 *
 * Kept out of bootstrap.php on purpose: bootstrap.php loads Patchwork and then
 * requires this file, so Patchwork instruments it and Brain Monkey can still
 * redefine these functions in a test that asserts on them (Functions\expect()).
 * No return types: a Brain Monkey stub without andReturn() returns null.
 *
 * @package Plume\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( 'wp_cache_delete' ) ) {
	/**
	 * No-op object-cache delete.
	 *
	 * @param int|string $key   Cache key.
	 * @param string     $group Cache group.
	 * @return bool Always true.
	 */
	function wp_cache_delete( $key, $group = '' ) {
		return true;
	}
}

if ( ! function_exists( 'get_locale' ) ) {
	/**
	 * Site locale. ContentLanguage::resolve() reads it on every path that builds a
	 * provider request, including tests that only assert on something else.
	 *
	 * @return string Locale code.
	 */
	function get_locale() {
		return 'en_US';
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Trim-only stand-in. It must return the string, not null: VoiceInjector drops a
	 * voice line whose sanitised value is empty, so a null here would hide the
	 * language line from every test that does not stub this itself.
	 *
	 * @param mixed $str Value to sanitise.
	 * @return string
	 */
	function sanitize_text_field( $str ) {
		return trim( (string) $str );
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	/**
	 * Trim-only stand-in, for the voice `extra` key on the same paths.
	 *
	 * @param mixed $str Value to sanitise.
	 * @return string
	 */
	function sanitize_textarea_field( $str ) {
		return trim( (string) $str );
	}
}

if ( ! function_exists( 'wp_slash' ) ) {
	/**
	 * Core's wp_slash(): adds slashes to strings, walks arrays, leaves other types alone.
	 *
	 * @param mixed $value Value to slash.
	 * @return mixed
	 */
	function wp_slash( $value ) {
		if ( is_array( $value ) ) {
			return array_map( 'wp_slash', $value );
		}
		return is_string( $value ) ? addslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'has_blocks' ) ) {
	/**
	 * Core's test for a string. An update plan asks it whether an answer holds block markup.
	 *
	 * @param mixed $post Content.
	 * @return bool
	 */
	function has_blocks( $post = null ) {
		return str_contains( (string) $post, '<!-- wp:' );
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	/**
	 * A post with no meta. LayoutGuard asks for page builder markers on every body write.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param bool   $single  Whether one value is wanted.
	 * @return string
	 */
	function get_post_meta( $post_id, $key = '', $single = false ) {
		return '';
	}
}

if ( ! function_exists( 'parse_blocks' ) ) {
	/**
	 * No blocks, so LayoutGuard reads the body as ordinary.
	 *
	 * @param string $content Post content.
	 * @return array
	 */
	function parse_blocks( $content ) {
		return array();
	}
}

if ( ! function_exists( 'wp_save_post_revision' ) ) {
	/**
	 * No-op revision save.
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	function wp_save_post_revision( $post_id ) {
		return 0;
	}
}

if ( ! function_exists( 'is_wp_version_compatible' ) ) {
	/**
	 * A current WordPress. OwnKeyEnding asks on every screen that names a way out of low credits.
	 *
	 * @param string $required Version asked for.
	 * @return bool Always true.
	 */
	function is_wp_version_compatible( $required ) {
		return true;
	}
}
