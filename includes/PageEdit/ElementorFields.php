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
 * A field is named `title`, or for a line of a repeater `tabs.1.tab_title`. Elementor's newer
 * elements keep each value with its type beside it, as `{$$type, value}`: the type is kept and
 * only what it holds changes.
 *
 * @since NEXT_VERSION
 */
final class ElementorFields {

	/**
	 * Fields that may change, by widget. `rich` takes a few tags, `inline` only those inside a
	 * line of words, `plain` none, `link` an address and `picture` a Media Library picture. An
	 * array is a repeater's own fields.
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
		'e-heading'   => [
			'title' => 'inline',
			'link'  => 'link',
		],
		'e-paragraph' => [
			'paragraph' => 'inline',
			'link'      => 'link',
		],
		'e-button'    => [
			'text' => 'plain',
			'link' => 'link',
		],
		'e-image'     => [
			'image' => 'picture',
			'link'  => 'link',
		],
	];

	private const PANEL = [
		'tab_title'   => 'plain',
		'tab_content' => 'rich',
	];

	/**
	 * Widgets with nothing to read, which are not worth mentioning.
	 */
	private const SILENT = [ 'divider', 'spacer', 'icon', 'menu-anchor', 'social-icons', 'google_maps', 'star-rating', 'rating', 'e-divider', 'e-svg' ];

	/**
	 * Elements that only hold other elements, and may be moved, removed or copied with them.
	 */
	public const BOXES = [ 'container', 'section', 'column', 'e-flexbox', 'e-div-block', 'e-grid' ];

	/** Tags that run, send, embed or change how the whole page is read. */
	private const ACTIVE_TAGS = [ 'SCRIPT', 'IFRAME', 'FRAME', 'FORM', 'INPUT', 'SELECT', 'TEXTAREA', 'BUTTON', 'STYLE', 'OBJECT', 'EMBED', 'SVG', 'MATH', 'LINK', 'META', 'BASE', 'NOSCRIPT' ];

	/**
	 * The only forms of tag a rich value may hold. A link has its address and nothing else.
	 * The spaces are spelt out: to a browser a vertical tab is not one, so a tag name runs on
	 * through it and what looked like an address becomes attributes.
	 */
	private const TAG_FORMS = '#</?(?:p|br|strong|b|em|i|ul|ol|li|h[2-6]|blockquote)[ \t\r\n\f]*/?>|<a[ \t\r\n\f]+href=(?:"[^"<>]*"|\'[^\'<>]*\')[ \t\r\n\f]*>|</a[ \t\r\n\f]*>#i';

	/**
	 * The same for words inside a heading or a paragraph, where a block cannot go.
	 */
	private const INLINE_FORMS = '#</?(?:br|strong|b|em|i|u|s|sup|sub)[ \t\r\n\f]*/?>|<a[ \t\r\n\f]+href=(?:"[^"<>]*"|\'[^\'<>]*\')[ \t\r\n\f]*>|</a[ \t\r\n\f]*>#i';

	/**
	 * The page's widgets that hold something, numbered in the order they appear.
	 *
	 * @since NEXT_VERSION
	 * @param array<mixed> $elements The page's elements.
	 * @return array<int, array{number: int, id: string, widget: string, fields: array<string, array{type: string, value: mixed, typed?: bool}>, left: string[], section: int}>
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
	 * The setting that holds a widget's list lines, tabs or accordion lines.
	 *
	 * @since NEXT_VERSION
	 * @param string $widget Widget.
	 * @return string Empty when it has none.
	 */
	public static function list_of( string $widget ): string {
		return (string) array_key_first( array_filter( self::FIELDS[ $widget ] ?? [], 'is_array' ) );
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
		$typed = isset( $value['$$type'] );
		if ( $typed ) {
			$value = self::held_by( $value );
			if ( null === $value ) {
				$left[] = $key;
				return;
			}
		}
		if ( 'link' === $type ) {
			$value = \is_array( $value ) ? (string) ( $value['url'] ?? '' ) : (string) ( $typed ? $value : '' );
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
			|| ( \in_array( $type, [ 'rich', 'inline' ], true ) && ( ! self::within_tags( $value, $type ) || InlineText::opens_shortcode( $value ) ) );
		if ( $dynamic || $coded ) {
			$left[] = $key;
			return;
		}
		$fields[ $key ] = [
			'type'  => $type,
			'value' => $value,
		] + ( $typed ? [ 'typed' => true ] : [] );
	}

	/**
	 * What a newer element's value holds: words, an address or a picture.
	 *
	 * @param array $value The value with its type.
	 * @return mixed Null for one filled from somewhere else, or of a shape these rules do not know.
	 */
	private static function held_by( array $value ): mixed {
		$inner = $value['value'] ?? null;
		switch ( $value['$$type'] ) {
			case 'string':
			case 'html':
			case 'escaped-html':
				return \is_string( $inner ) ? $inner : null;
			case 'html-v2':
			case 'html-v3':
				$content = $inner['content']['value'] ?? $inner['content'] ?? null;
				return \is_string( $content ) ? $content : null;
			case 'link':
				return 'url' === ( $inner['destination']['$$type'] ?? '' ) ? (string) $inner['destination']['value'] : null;
			case 'image':
				$src = $inner['src']['value'] ?? [];
				$id  = (int) ( $src['id']['value'] ?? 0 );
				$url = $id ? (string) \wp_get_attachment_url( $id ) : (string) ( $src['url']['value'] ?? '' );
				return \is_array( $src ) ? [
					'id'  => $id,
					'url' => $url,
				] : null;
			default:
				return null;
		}
	}

	/**
	 * A newer element's value with new content, its type and everything else as it was.
	 *
	 * @param array $value The value with its type.
	 * @param mixed $content Words, an address, or a picture as clean() gave it.
	 * @return array<string, mixed>
	 */
	private static function filled( array $value, mixed $content ): array {
		switch ( $value['$$type'] ) {
			case 'html-v2':
			case 'html-v3':
				$value['value']['content']  = isset( $value['value']['content']['$$type'] ) ? [
					'$$type' => 'string',
					'value'  => $content,
				] : $content;
				$value['value']['children'] = [];
				break;
			case 'link':
				$value['value']['destination']['value'] = $content;
				break;
			case 'image':
				$value['value']['src']['value'] = [
					'id'  => [
						'$$type' => 'image-attachment-id',
						'value'  => $content['id'],
					],
					'url' => null,
				];
				break;
			default:
				$value['value'] = $content;
		}

		return $value;
	}

	/**
	 * What may be done with an element as a whole, without what it holds.
	 *
	 * @since NEXT_VERSION
	 * @param array $element Element.
	 * @return int 0 to move, remove or copy it, 1 to move or remove it only, 2 for none of these.
	 *             Code, shortcodes and being hidden on every screen size make it 2.
	 */
	public static function fixed( array $element ): int {
		$widget   = (string) ( $element['widgetType'] ?? '' );
		$known    = '' === $widget
			? \in_array( $element['elType'] ?? '', self::BOXES, true )
			: isset( self::FIELDS[ $widget ] ) || \in_array( $widget, self::SILENT, true );
		$variants = array_merge( [], ...array_values( array_map( static fn( $style ): array => (array) ( $style['variants'] ?? [] ), (array) ( $element['styles'] ?? [] ) ) ) );
		$styled   = array_column( $variants, 'custom_css' );
		$settings = (array) ( $element['settings'] ?? [] );
		// Hidden from everyone: what is taken out of it would be shown.
		$hidden = ! empty( $settings['hide_desktop'] ) && ! empty( $settings['hide_tablet'] ) && ! empty( $settings['hide_mobile'] );
		// A newer element is hidden by its desktop style, which the smaller screens take after.
		foreach ( $variants as $variant ) {
			$hidden = $hidden || ( 'desktop' === ( $variant['meta']['breakpoint'] ?? 'desktop' ) && 'none' === ( $variant['props']['display']['value'] ?? '' ) );
		}
		if ( ! $known || $hidden || ! empty( $element['templateID'] ) || ! empty( $element['interactions'] ) || [] !== array_filter( $styled ) || self::has_extras( $settings ) || self::runs( $settings ) ) {
			return 2;
		}
		if ( '' === $widget ) {
			return 0;
		}
		// A copy would repeat what cannot be given its own words, or share styles this Elementor cannot rename.
		$part = self::parts( [ $element ] )[0] ?? null;

		return ( $part && [] !== $part['left'] )
			|| ( ! empty( $element['styles'] ) && ! class_exists( \Elementor\Modules\AtomicWidgets\ImportExport\Modifiers\Styles_Ids_Modifier::class ) ) ? 1 : 0;
	}

	/**
	 * Whether settings hold custom CSS or JavaScript, custom attributes, display or visibility
	 * conditions, or a value filled from somewhere else.
	 *
	 * @param array $settings Settings, or part of them.
	 * @return bool
	 */
	private static function has_extras( array $settings ): bool {
		foreach ( $settings as $name => $value ) {
			if ( ! empty( $value ) && ( preg_match( '/custom_css|custom_js|attributes|condition|visibility|^ecl_|__dynamic__/i', (string) $name ) || ( '$$type' === $name && 'dynamic' === $value ) ) ) {
				return true;
			}
			if ( \is_array( $value ) && self::has_extras( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether any setting holds a shortcode, a script, a form or an embed. Plain formatting does
	 * not count.
	 *
	 * @param array $settings Settings, or part of them.
	 * @return bool
	 */
	private static function runs( array $settings ): bool {
		foreach ( $settings as $value ) {
			if ( \is_array( $value ) ? self::runs( $value ) : \is_string( $value ) && ( InlineText::opens_shortcode( $value ) || self::is_code( $value ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a value is, or holds mark-up that is, more than words, read as a browser reads it.
	 *
	 * @param string $value Setting.
	 * @return bool
	 */
	private static function is_code( string $value ): bool {
		// A whole value that is a script address. "JavaScript: the basics" is only a title.
		if ( preg_match( '/^\s*javascript:(?:\S|.*[(=;`])/is', (string) preg_replace( '/[\x00-\x1F]/', '', $value ) ) ) {
			return true;
		}
		if ( ! str_contains( $value, '<' ) ) {
			return false;
		}
		$tags = new \WP_HTML_Tag_Processor( $value );
		while ( $tags->next_tag() ) {
			if ( \in_array( $tags->get_tag(), self::ACTIVE_TAGS, true ) || $tags->get_attribute_names_with_prefix( 'on' ) ) {
				return true;
			}
			foreach ( [ 'href', 'src', 'action', 'formaction', 'xlink:href' ] as $name ) {
				$address = $tags->get_attribute( $name );
				if ( \is_string( $address ) && preg_match( '/^\s*javascript:/i', (string) preg_replace( '/[\x00-\x1F]/', '', $address ) ) ) {
					return true;
				}
			}
		}

		// A tag left open would take in what follows it on the page.
		return $tags->paused_at_incomplete_token();
	}

	/**
	 * Check one new value, and give it as it would be stored.
	 *
	 * @since NEXT_VERSION
	 * @param array{type: string, value: mixed, typed?: bool} $field  The field as read.
	 * @param mixed                                           $value  New words or address.
	 * @param mixed                                           $image  New picture's ID.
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
		$typed = ! empty( $field['typed'] );
		if ( 'link' === $field['type'] ) {
			if ( ! InlineText::is_allowed_link( $value ) ) {
				return self::refuse( 'A link must be an http, https, mailto or tel address, or a path on this site.' );
			}

			return $typed ? \esc_url_raw( $value ) : self::as_saved( $value );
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
			if ( \wp_strip_all_tags( $value ) !== $value || str_contains( $value, '<' ) ) {
				return self::refuse( 'This field takes plain words only, with no tags.' );
			}
		} elseif ( ! self::within_tags( $value, $field['type'] ) ) {
			return self::refuse(
				'inline' === $field['type']
					? 'Use only bold, italic, line breaks and links, with no attributes.'
					: 'Use only paragraphs, lists, headings, bold, italic and links, with no attributes.'
			);
		}
		foreach ( self::links( $value ) as $url ) {
			if ( ! InlineText::is_allowed_link( $url ) ) {
				return self::refuse( 'A link must be an http, https, mailto or tel address, or a path on this site.' );
			}
		}

		// The newer elements clean every text, whoever writes it.
		return $typed ? \wp_kses_post( $value ) : self::as_saved( $value );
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

		return \in_array( $type, [ 'rich', 'inline' ], true ) ? self::links( (string) $value ) : [];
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
				if ( isset( $target[ $name ]['$$type'] ) ) {
					$target[ $name ] = self::filled( $target[ $name ], $change['new'] );
				} else {
					// Only the address of a link changes: whether it opens in a new tab stays.
					$target[ $name ] = 'link' === $name ? array_merge( (array) ( $target[ $name ] ?? [] ), [ 'url' => $change['new'] ] ) : $change['new'];
				}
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
	 * @param string $type `rich` or `inline`.
	 * @return bool
	 */
	private static function within_tags( string $html, string $type ): bool {
		return ! str_contains( (string) preg_replace( 'inline' === $type ? self::INLINE_FORMS : self::TAG_FORMS, '', $html ), '<' );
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
