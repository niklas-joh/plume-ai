<?php
/**
 * The words, links and pictures of an Elementor page that Plume may change.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads an Elementor page's elements into numbered parts, checks each new value, and puts
 * accepted values back into the elements. Only what is listed here can ever change: anything
 * else is shown to the model as left alone, and no markup, script or style is ever written.
 *
 * A field is named `title`, or for a line of a repeater `tabs.1.tab_title`.
 *
 * @since NEXT_VERSION
 */
final class ElementorFields {

	/**
	 * Fields that may change, by widget. `rich` takes a few tags, `plain` none, `link` an
	 * address and `picture` a Media Library picture. An array is a repeater's own fields.
	 *
	 * @since NEXT_VERSION
	 */
	private const FIELDS = [
		'heading'     => [
			'title' => 'rich',
			'link'  => 'link',
		],
		'text-editor' => [ 'editor' => 'rich' ],
		'button'      => [
			'text' => 'plain',
			'link' => 'link',
		],
		'icon-box'    => [
			'title_text'       => 'plain',
			'description_text' => 'rich',
			'link'             => 'link',
		],
		'image-box'   => [
			'image'            => 'picture',
			'title_text'       => 'plain',
			'description_text' => 'rich',
			'link'             => 'link',
		],
		'image'       => [
			'image' => 'picture',
			'link'  => 'link',
		],
		'icon-list'   => [
			'icon_list' => [
				'text' => 'plain',
				'link' => 'link',
			],
		],
		'accordion'   => [ 'tabs' => self::PANEL ],
		'tabs'        => [ 'tabs' => self::PANEL ],
		'toggle'      => [ 'tabs' => self::PANEL ],
		'testimonial' => [
			'testimonial_content' => 'rich',
			'testimonial_image'   => 'picture',
			'testimonial_name'    => 'plain',
			'testimonial_job'     => 'plain',
			'link'                => 'link',
		],
		'alert'       => [
			'alert_title'       => 'plain',
			'alert_description' => 'rich',
		],
		'counter'     => [ 'title' => 'plain' ],
	];

	private const PANEL = [
		'tab_title'   => 'plain',
		'tab_content' => 'rich',
	];

	/**
	 * Widgets with nothing to read, which are not worth mentioning.
	 */
	private const SILENT = [ 'divider', 'spacer', 'icon', 'menu-anchor', 'social-icons', 'google_maps', 'star-rating', 'rating' ];

	/**
	 * The only forms of tag a rich value may hold. A link has its address and nothing else.
	 * The spaces are spelt out: to a browser a vertical tab is not one, so a tag name runs on
	 * through it and what looked like an address becomes attributes.
	 */
	private const TAG_FORMS = '#</?(?:p|br|strong|b|em|i|ul|ol|li|h[2-6]|blockquote)[ \t\r\n\f]*/?>|<a[ \t\r\n\f]+href=(?:"[^"<>]*"|\'[^\'<>]*\')[ \t\r\n\f]*>|</a[ \t\r\n\f]*>#i';

	/**
	 * The page's widgets that hold something, numbered in the order they appear.
	 *
	 * @since NEXT_VERSION
	 * @param array<mixed> $elements The page's elements.
	 * @return array<int, array{number: int, id: string, widget: string, fields: array<string, array{type: string, value: mixed}>, left: string[], section: int}>
	 *         `left` names fields of the widget that stay as they are. A part with no `fields` is left alone whole.
	 */
	public static function parts( array $elements ): array {
		$parts = [];
		foreach ( array_values( $elements ) as $section => $element ) {
			self::walk( (array) $element, $section, $parts );
		}

		return $parts;
	}

	/**
	 * Add an element's widgets to the list.
	 *
	 * @param array $element Element.
	 * @param int   $section Top level element it sits in.
	 * @param array $parts   List so far.
	 * @return void
	 */
	private static function walk( array $element, int $section, array &$parts ): void {
		$widget = (string) ( $element['widgetType'] ?? '' );
		if ( '' === $widget ) {
			foreach ( (array) ( $element['elements'] ?? [] ) as $child ) {
				self::walk( (array) $child, $section, $parts );
			}
			return;
		}
		if ( \in_array( $widget, self::SILENT, true ) ) {
			return;
		}
		// A global widget or a template placed in a page is kept somewhere else, and shows on other pages too.
		$shared   = 'global' === $widget || ! empty( $element['templateID'] );
		$settings = (array) ( $element['settings'] ?? [] );
		$fields   = [];
		$left     = [];
		foreach ( $shared ? [] : ( self::FIELDS[ $widget ] ?? [] ) as $name => $type ) {
			if ( \is_array( $type ) ) {
				foreach ( (array) ( $settings[ $name ] ?? [] ) as $line => $item ) {
					foreach ( $type as $inner => $inner_type ) {
						self::read( (array) $item, $inner, $inner_type, "{$name}.{$line}.{$inner}", $widget, $fields, $left );
					}
				}
			} else {
				self::read( $settings, $name, $type, $name, $widget, $fields, $left );
			}
		}
		$parts[] = [
			'number'  => \count( $parts ),
			'id'      => (string) ( $element['id'] ?? '' ),
			'widget'  => $shared ? 'global' : $widget,
			'fields'  => $fields,
			'left'    => $left,
			'section' => $section,
		];
	}

	/**
	 * Note one field, unless the widget does not show it.
	 *
	 * @param array  $settings Settings of the widget, or of a repeater line.
	 * @param string $name     Setting.
	 * @param string $type     Field type.
	 * @param string $key      Field name as the model is told it.
	 * @param string $widget   Widget.
	 * @param array  $fields   Fields that may change, added to.
	 * @param array  $left     Fields that stay, added to.
	 * @return void
	 */
	private static function read( array $settings, string $name, string $type, string $key, string $widget, array &$fields, array &$left ): void {
		$value = $settings[ $name ] ?? null;
		if ( 'link' === $type ) {
			$value = \is_array( $value ) ? (string) ( $value['url'] ?? '' ) : '';
			// A button always has a link; elsewhere one that is not set is not shown.
			if ( ( '' === $value && 'button' !== $widget ) || ( 'image' === $widget && 'custom' !== ( $settings['link_to'] ?? '' ) ) ) {
				return;
			}
		} elseif ( 'picture' === $type ) {
			if ( empty( $value['url'] ) ) {
				return;
			}
		} elseif ( ! \is_string( $value ) || '' === trim( $value ) ) {
			return;
		}

		// Filled from somewhere else, or holding what these rules could not write back.
		$dynamic = isset( $settings['__dynamic__'][ $name ] );
		$coded   = ( 'plain' === $type && ( \wp_strip_all_tags( $value ) !== $value || InlineText::opens_shortcode( $value ) ) )
			|| ( 'rich' === $type && ( ! self::within_tags( $value ) || InlineText::opens_shortcode( $value ) ) );
		if ( $dynamic || $coded ) {
			$left[] = $key;
			return;
		}
		$fields[ $key ] = [
			'type'  => $type,
			'value' => $value,
		];
	}

	/**
	 * Check one new value, and give it as it would be stored.
	 *
	 * @since NEXT_VERSION
	 * @param array{type: string, value: mixed} $field  The field as read.
	 * @param mixed                             $value  New words or address.
	 * @param mixed                             $image  New picture's ID.
	 * @return mixed|\WP_Error
	 */
	public static function clean( array $field, mixed $value, mixed $image ): mixed {
		if ( 'picture' === $field['type'] ) {
			$id = \absint( $image );
			if ( 0 === $id || ! \wp_attachment_is_image( $id ) || ! \current_user_can( 'read_post', $id ) ) {
				return self::refuse( 'There is no such picture in the Media Library.' );
			}

			return array_merge(
				(array) $field['value'],
				[
					'id'  => $id,
					'url' => self::as_saved( (string) \wp_get_attachment_url( $id ) ),
					'alt' => self::as_saved( (string) \get_post_meta( $id, '_wp_attachment_image_alt', true ) ),
				]
			);
		}

		$value = \is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return self::refuse( 'The new value is empty.' );
		}
		if ( \mb_strlen( $value ) > PageChanges::MAX_TEXT_LENGTH ) {
			return self::refuse( 'The new value is too long. The most is ' . PageChanges::MAX_TEXT_LENGTH . ' characters.' );
		}
		if ( preg_match( '/[\x00-\x08\x0B\x0E-\x1F\x7F]/', $value ) ) {
			return self::refuse( 'Leave out control characters.' );
		}
		if ( 'link' === $field['type'] ) {
			return InlineText::is_allowed_link( $value ) ? self::as_saved( $value ) : self::refuse( 'A link must be an http, https, mailto or tel address, or a path on this site.' );
		}
		// The text widget would run a shortcode, and turn a lone address into an embed.
		if ( InlineText::opens_shortcode( $value ) ) {
			return self::refuse( 'Leave out shortcodes, which would run on the page.' );
		}
		$lines = (array) preg_split( '/\n|<[^>]*>/', $value );
		foreach ( $lines as $line ) {
			if ( preg_match( '#^\s*https?://[^\s<>"]+\s*$#i', str_replace( "\xC2\xA0", ' ', (string) $line ) ) ) {
				return self::refuse( 'A web address on a line of its own would turn into an embed. Put it behind some words as a link.' );
			}
		}
		if ( 'plain' === $field['type'] ) {
			return \wp_strip_all_tags( $value ) === $value && ! str_contains( $value, '<' ) ? self::as_saved( $value ) : self::refuse( 'This field takes plain words only, with no tags.' );
		}
		if ( ! self::within_tags( $value ) ) {
			return self::refuse( 'Use only paragraphs, lists, headings, bold, italic and links, with no attributes.' );
		}
		foreach ( self::links( $value ) as $url ) {
			if ( ! InlineText::is_allowed_link( $url ) ) {
				return self::refuse( 'A link must be an http, https, mailto or tel address, or a path on this site.' );
			}
		}

		return self::as_saved( $value );
	}

	/**
	 * A text as Elementor stores it for this person. Without the right to post any HTML, it
	 * cleans every text as it saves, and a value it rewrote would be refused as lost after
	 * the model has been paid for.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function as_saved( string $text ): string {
		return \current_user_can( 'unfiltered_html' ) ? $text : \wp_kses_post( $text );
	}

	/**
	 * The addresses a value holds.
	 *
	 * @since NEXT_VERSION
	 * @param string $type  Field type.
	 * @param mixed  $value Value.
	 * @return string[]
	 */
	public static function addresses( string $type, mixed $value ): array {
		if ( 'link' === $type ) {
			return '' === $value ? [] : [ (string) $value ];
		}

		return 'rich' === $type ? self::links( (string) $value ) : [];
	}

	/**
	 * The page's elements with new values put in.
	 *
	 * @since NEXT_VERSION
	 * @param array<mixed>                                             $elements The page's elements.
	 * @param array<int, array{id: string, field: string, new: mixed}> $changes  Checked changes.
	 * @return array<mixed>
	 */
	public static function apply( array $elements, array $changes ): array {
		foreach ( $elements as &$element ) {
			foreach ( $changes as $change ) {
				if ( ( $element['id'] ?? '' ) !== $change['id'] ) {
					continue;
				}
				$path = explode( '.', $change['field'] );
				if ( 3 === \count( $path ) ) {
					$target = &$element['settings'][ $path[0] ][ (int) $path[1] ];
				} else {
					$target = &$element['settings'];
				}
				$name = end( $path );
				// Only the address of a link changes: whether it opens in a new tab stays.
				$target[ $name ] = 'link' === $name ? array_merge( (array) ( $target[ $name ] ?? [] ), [ 'url' => $change['new'] ] ) : $change['new'];
				unset( $target );
			}
			if ( ! empty( $element['elements'] ) ) {
				$element['elements'] = self::apply( $element['elements'], $changes );
			}
		}

		return $elements;
	}

	/**
	 * Whether rich text holds nothing but the listed tags.
	 *
	 * Elementor prints it as it is, so no other "<" may be left, not even one that never
	 * closes: the browser would still read it as the start of a tag.
	 *
	 * @param string $html Text.
	 * @return bool
	 */
	private static function within_tags( string $html ): bool {
		return ! str_contains( (string) preg_replace( self::TAG_FORMS, '', $html ), '<' );
	}

	/**
	 * Link addresses in rich text.
	 *
	 * @param string $html Text.
	 * @return string[]
	 */
	private static function links( string $html ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$links     = [];
		while ( $processor->next_tag( [ 'tag_name' => 'A' ] ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( \is_string( $href ) ) {
				$links[] = $href;
			}
		}

		return $links;
	}

	/**
	 * A refusal the model is told.
	 *
	 * @param string $message Why.
	 * @return \WP_Error
	 */
	private static function refuse( string $message ): \WP_Error {
		return new \WP_Error( 'plume_page_bad_change', $message, [ 'status' => 409 ] );
	}
}
