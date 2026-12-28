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
	 * Holds a form's place while a page is read. No page holds this control character.
	 */
	private const MARK = "\x1A";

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
			$listed[ (int) $form->ID ] = self::name( (string) $form->post_title );
		}

		return $listed;
	}

	/**
	 * The listed forms in the shape a model is given them.
	 *
	 * @since NEXT_VERSION
	 * @param int[] $first Forms to name before the listed ones, however old they are, such as those on the page
	 *                     being written again. Only usable forms, as numbered() gives them.
	 * @return array<int, array{id: int, name: string}>
	 */
	public static function for_model( array $first = [] ): array {
		$listed = self::listed();
		$forms  = [];
		foreach ( array_unique( array_merge( $first, array_keys( $listed ) ) ) as $id ) {
			$forms[] = [
				'id'   => $id,
				'name' => $listed[ $id ] ?? self::name( (string) \get_post_field( 'post_title', $id, 'raw' ) ),
			];
		}

		return $forms;
	}

	/**
	 * Saved content with every form of an active plugin replaced by a mark, for numbered() to read back
	 * once the rest of the shortcodes are gone. Anything that names no usable form is left as it is.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Saved content, block comments and all.
	 * @return string
	 */
	public static function mark( string $content ): string {
		$content = str_replace( self::MARK, '', $content );

		// Contact Form 7's block holds its shortcode. WPForms' block holds only the number, in its settings.
		$content = (string) preg_replace_callback(
			'#<!--\s+wp:wpforms/form-selector\s+(\{.*?\})\s+/?-->#s',
			static function ( array $found ): string {
				$id = (int) ( json_decode( $found[1], true )['formId'] ?? 0 );

				return 'wpforms' === self::plugin_of( $id ) ? self::marked( $id ) : $found[0];
			},
			$content
		);

		return (string) preg_replace_callback(
			'#(?<!\[)\[(contact-form-7|wpforms)(?=[\s\]/])((?:"[^"]*"|\'[^\']*\'|[^\[\]"\'])*)\]#',
			static function ( array $found ): string {
				$plugin = 'wpforms' === $found[1] ? 'wpforms' : 'cf7';
				$id     = trim( (string) ( \shortcode_parse_atts( $found[2] )['id'] ?? '' ), " \t/" );
				// Contact Form 7 now writes letters and digits of its own, and reads them before a number.
				$by_hash = 'cf7' === $plugin && \function_exists( 'wpcf7_get_contact_form_by_hash' ) ? \wpcf7_get_contact_form_by_hash( $id ) : null;
				$number  = $by_hash ? (int) $by_hash->id() : ( ctype_digit( $id ) ? (int) $id : 0 );

				return self::plugin_of( $number ) === $plugin ? self::marked( $number ) : $found[0];
			},
			$content
		);
	}

	/**
	 * Words with each mark of mark() written as `[form 14]`.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Words.
	 * @return array{0: string, 1: int[]} The words, and the numbers of the forms in them, in order.
	 */
	public static function numbered( string $text ): array {
		$forms = [];
		$text  = (string) preg_replace_callback(
			'/' . self::MARK . '(\d+)' . self::MARK . '/',
			static function ( array $found ) use ( &$forms ): string {
				$forms[] = (int) $found[1];

				return "[form {$found[1]}]";
			},
			$text
		);

		return [ $text, array_values( array_unique( $forms ) ) ];
	}

	/**
	 * The mark for one form, on a line of its own.
	 *
	 * @param int $id Form number.
	 * @return string
	 */
	private static function marked( int $id ): string {
		return "\n" . self::MARK . $id . self::MARK . "\n";
	}

	/**
	 * A form's name as one short line of plain text.
	 *
	 * @param string $title Title as stored.
	 * @return string
	 */
	private static function name( string $title ): string {
		$name = html_entity_decode( \wp_strip_all_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return mb_substr( trim( (string) preg_replace( '/[\p{C}\s]+/u', ' ', $name ) ), 0, self::NAME_MAX );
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
