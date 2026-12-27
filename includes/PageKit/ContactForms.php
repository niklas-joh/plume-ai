<?php
/**
 * The contact forms a page may show.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the published forms of Contact Form 7 and WPForms, and writes their shortcodes.
 *
 * A form is only ever named by its number, and a number is only accepted when it belongs to a
 * published form of a plugin that is active now.
 *
 * @since NEXT_VERSION
 */
final class ContactForms {

	/**
	 * Most forms named to the model.
	 *
	 * @since NEXT_VERSION
	 */
	private const LISTED = 5;

	/**
	 * Longest form name passed on, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	private const NAME_MAX = 40;

	/**
	 * Post type of each plugin's forms, keyed by the plugin's name in this class.
	 *
	 * @since NEXT_VERSION
	 */
	private const TYPES = [
		'cf7'     => 'wpcf7_contact_form',
		'wpforms' => 'wpforms',
	];

	/**
	 * The plugins that are active now.
	 *
	 * @since NEXT_VERSION
	 * @return string[] `cf7` and `wpforms`.
	 */
	private static function active(): array {
		$active = [];
		if ( \defined( 'WPCF7_VERSION' ) ) {
			$active[] = 'cf7';
		}
		if ( \function_exists( 'wpforms' ) ) {
			$active[] = 'wpforms';
		}

		return $active;
	}

	/**
	 * Which active plugin a published form belongs to.
	 *
	 * @since NEXT_VERSION
	 * @param int $id Form number.
	 * @return string|null `cf7` or `wpforms`, or null when the number is no usable form.
	 */
	public static function plugin_of( int $id ): ?string {
		if ( $id <= 0 || 'publish' !== \get_post_status( $id ) ) {
			return null;
		}
		$plugin = array_search( \get_post_type( $id ), self::TYPES, true );

		return false !== $plugin && \in_array( $plugin, self::active(), true ) ? $plugin : null;
	}

	/**
	 * The newest published forms, a few of each active plugin's.
	 *
	 * Names are other people's words: they are cut to one short line of plain text.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, string> Form number => name.
	 */
	public static function listed(): array {
		$types = array_values( array_intersect_key( self::TYPES, array_flip( self::active() ) ) );
		if ( ! $types ) {
			return [];
		}
		$forms = \get_posts(
			[
				'post_type'        => $types,
				'post_status'      => 'publish',
				'numberposts'      => self::LISTED,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'suppress_filters' => false,
			]
		);

		$listed = [];
		foreach ( $forms as $form ) {
			$name = html_entity_decode( \wp_strip_all_tags( (string) $form->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$name = trim( (string) preg_replace( '/[\p{C}\s]+/u', ' ', $name ) );

			$listed[ (int) $form->ID ] = mb_substr( $name, 0, self::NAME_MAX );
		}

		return $listed;
	}

	/**
	 * The listed forms in the shape a model is given them.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array{id: int, name: string}>
	 */
	public static function for_model(): array {
		$forms = [];
		foreach ( self::listed() as $id => $name ) {
			$forms[] = [
				'id'   => $id,
				'name' => $name,
			];
		}

		return $forms;
	}

	/**
	 * The shortcode that shows a form.
	 *
	 * @since NEXT_VERSION
	 * @param string $plugin `cf7` or `wpforms`.
	 * @param int    $id     Form number.
	 * @return string
	 */
	public static function shortcode( string $plugin, int $id ): string {
		return 'cf7' === $plugin ? "[contact-form-7 id=\"{$id}\"]" : "[wpforms id=\"{$id}\"]";
	}
}
