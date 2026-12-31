<?php
/**
 * The list of sections a model fills in, and the check of what comes back.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageKit;

use Plume\PageEdit\InlineText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A page described by type, tone, words and pictures. Never block markup, HTML, class names,
 * colours, sizes or picture addresses.
 *
 * The list is untrusted: only the fields and types named here are accepted, nothing is cast,
 * and nothing is shortened or dropped. A refusal names the section and field so that the
 * model can correct it, and never repeats the value.
 *
 * @since 2.7.0
 */
final class SectionList {

	/**
	 * Tones a section may have.
	 *
	 * @since 2.7.0
	 */
	public const TONES = [ 'plain', 'soft', 'strong', 'accent' ];

	/**
	 * Where a section's picture may go.
	 *
	 * @since 2.7.0
	 */
	private const LAYOUTS = [ 'picture_left', 'picture_right', 'picture_behind', 'no_picture' ];

	/**
	 * Column counts a model may ask for.
	 *
	 * @since 2.7.0
	 */
	private const COLUMNS = [ 2, 3, 4 ];

	/**
	 * Most sections a page may have.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_SECTIONS = 20;

	/**
	 * Size limits. Technical ones, the same for everybody.
	 *
	 * @since 2.7.0
	 */
	private const MAX_BYTES   = 40000;
	private const MAX_ENTRIES = 12;
	private const MAX_BUTTONS = 2;
	private const MAX_PLAIN   = 200;
	private const MAX_BODY    = 2000;
	private const MAX_LINK    = 2000;

	/**
	 * Fields of a section and of an item. Anything else is refused.
	 *
	 * @since 2.7.0
	 */
	private const SECTION_FIELDS = [ 'type', 'tone', 'title', 'text', 'detail', 'items', 'buttons', 'points', 'picture', 'layout', 'columns', 'form' ];
	private const ITEM_FIELDS    = [ 'title', 'text', 'detail', 'points', 'buttons', 'picture', 'featured' ];

	/**
	 * What each type of section uses. `need` must be filled, `may` can be.
	 * `items` and `buttons` give the fewest and most allowed.
	 *
	 * @since 2.7.0
	 */
	private const TYPES = [
		'hero'           => [
			'need'    => [ 'title' ],
			'may'     => [ 'text', 'detail', 'picture', 'layout' ],
			'buttons' => [ 0, self::MAX_BUTTONS ],
			'layouts' => self::LAYOUTS,
		],
		'cards'          => [
			'need'  => [],
			'may'   => [ 'title', 'text', 'columns' ],
			'items' => [ 2, self::MAX_ENTRIES ],
			'item'  => [
				'need' => [ 'title', 'text' ],
				'may'  => [ 'picture' ],
			],
		],
		'media'          => [
			'need'    => [ 'title', 'text' ],
			'may'     => [ 'points', 'picture', 'layout' ],
			'buttons' => [ 0, self::MAX_BUTTONS ],
			'layouts' => [ 'picture_left', 'picture_right', 'no_picture' ],
		],
		'steps'          => [
			'need'  => [],
			'may'   => [ 'title', 'text' ],
			'items' => [ 3, 4 ],
			'item'  => [
				'need' => [ 'title', 'text' ],
				'may'  => [],
			],
		],
		'stats'          => [
			'need'  => [],
			'may'   => [ 'title', 'text' ],
			'items' => [ 2, 4 ],
			'item'  => [
				'need'  => [ 'title', 'text' ],
				'may'   => [],
				'plain' => true,
			],
		],
		'pricing'        => [
			'need'  => [],
			'may'   => [ 'title', 'text' ],
			'items' => [ 1, 4 ],
			'item'  => [
				'need'    => [ 'title', 'detail' ],
				'may'     => [ 'text', 'points', 'featured' ],
				'buttons' => 1,
			],
		],
		'quotes'         => [
			'need'  => [],
			'may'   => [ 'title' ],
			'items' => [ 1, self::MAX_ENTRIES ],
			'item'  => [
				'need' => [ 'title', 'text' ],
				'may'  => [ 'detail' ],
			],
		],
		'questions'      => [
			'need'  => [],
			'may'   => [ 'title', 'text' ],
			'items' => [ 1, self::MAX_ENTRIES ],
			'item'  => [
				'need' => [ 'title', 'text' ],
				'may'  => [],
			],
		],
		'facts'          => [
			'need'  => [ 'title' ],
			'may'   => [ 'text' ],
			'items' => [ 1, self::MAX_ENTRIES ],
			'item'  => [
				'need' => [ 'title', 'text' ],
				'may'  => [],
			],
		],
		'text'           => [
			'need' => [ 'title', 'text' ],
			'may'  => [],
		],
		'call_to_action' => [
			'need'    => [ 'title' ],
			'may'     => [ 'text' ],
			'buttons' => [ 1, self::MAX_BUTTONS ],
		],
		'form'           => [
			'need'  => [ 'title', 'form' ],
			'may'   => [ 'text' ],
			// A form plugin styles its own fields, which may not be readable on a dark section.
			'tones' => [ 'plain', 'soft' ],
		],
	];

	/**
	 * The tool parameters for a whole page. Passes StrictSchema.
	 *
	 * @since 2.7.0
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		$string = [ 'type' => 'string' ];
		$points = [
			'type'  => 'array',
			'items' => $string,
		];
		$object = static fn( array $properties, array $required ): array => [
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		];
		$list   = static fn( array $items ): array => [
			'type'  => 'array',
			'items' => $items,
		];

		$buttons = $list(
			$object(
				[
					'label' => $string,
					'link'  => $string,
				],
				[ 'label', 'link' ]
			)
		);
		$picture = $object(
			[
				'id'  => [
					'type'        => 'integer',
					'description' => 'Media library ID of a picture you were given. Never guess one.',
				],
				'alt' => $string,
			],
			[ 'id', 'alt' ]
		);
		$item    = $object(
			[
				'title'    => $string,
				'text'     => $string,
				'detail'   => $string,
				'points'   => $points,
				'buttons'  => $buttons,
				'picture'  => $picture,
				'featured' => [ 'type' => 'boolean' ],
			],
			[ 'title', 'text', 'detail' ]
		);
		$section = $object(
			[
				'type'    => [
					'type' => 'string',
					'enum' => array_keys( self::TYPES ),
				],
				'tone'    => [
					'type' => 'string',
					'enum' => self::TONES,
				],
				'title'   => $string,
				'text'    => $string,
				'detail'  => $string,
				'items'   => $list( $item ),
				'buttons' => $buttons,
				'points'  => $points,
				'picture' => $picture,
				'layout'  => [
					'type' => 'string',
					'enum' => self::LAYOUTS,
				],
				'columns' => [
					'type' => 'integer',
					'enum' => self::COLUMNS,
				],
				'form'    => [
					'type'        => 'integer',
					'description' => 'Number of a contact form on the "Contact forms" line. Never guess one.',
				],
			],
			[ 'type', 'tone', 'title', 'text', 'detail', 'items', 'buttons' ]
		);

		return $object( [ 'sections' => $list( $section ) ], [ 'sections' ] );
	}

	/**
	 * How to choose and fill sections, for the model that writes the list.
	 *
	 * @since 2.7.0
	 * @return string
	 */
	public static function guide(): string {
		$intro = 'You choose the sections, their order, their tone and the words. Plume builds the page in the theme\'s colours and fonts.';
		$links = <<<'GUIDE'
 An address, on a button too, comes from the request or from a tool result (get_pages gives each published page's). Never make one up: without one, use a section that needs no button.
GUIDE;
		$last  = <<<'GUIDE'
Keep every other section the person asked for. Where a detail is missing, write plain placeholder words such as "Your street and town" or "Your opening hours", never square brackets, and list each one in to_check. Add an email or phone button only when the address or number came from the request or the site; otherwise put the placeholder words in a text section.
GUIDE;

		return implode( "\n\n", [ $intro, self::section_types(), self::word_rules() . $links, self::no_inventing(), $last ] );
	}

	/**
	 * What each field that is not plain words holds, for a model that is not shown the schema.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function field_shapes(): string {
		return 'Field shapes: items and buttons are lists of objects. A button is {"label","link"}. points is a list of strings. picture is {"id","alt"}. layout is one of ' . implode( ', ', self::LAYOUTS ) . '. columns is one of ' . implode( ', ', self::COLUMNS ) . '. form is a whole number. featured is true or false.';
	}

	/**
	 * The types of section, the fields each uses and the tones.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function section_types(): string {
		return <<<'GUIDE'
Sections, with the fields each uses. Leave every other field as "" or [], or leave it out.
- hero: opens a page. title, text, detail (short line above the title), up to 2 buttons, picture, layout.
- cards: 2 to 12 things side by side. title, text, columns, items (title, text, picture on all or none, no buttons).
- media: one picture beside words. title, text, points, up to 2 buttons, picture, layout.
- steps: 3 or 4 things in order. title, text, items (title, text).
- stats: 2 to 4 figures. title, text, items (title is the figure, text says what it counts).
- pricing: 1 to 4 plans. title, text, items (title is the plan, detail the price, text a note, points, 1 button, featured for one plan).
- quotes: things people said. title, items (text is the quote, title the name, detail their role).
- questions: title, text, items (title is the question, text the answer).
- facts: a small table, for example opening hours. title, text, items (title is the label, text the value).
- text: title, text. A blank line starts a new paragraph.
- call_to_action: the next step. title, text, 1 or 2 buttons.
- form: a contact form the site already has. title, text, form (its number on the "Contact forms" line). Tone plain or soft. Only use it when that line lists a form.

Tones: plain (page background), soft (light tint), strong (the reverse of the page), accent (brand colour). Vary tone and type from one section to the next, and use strong or accent at most twice on a page.
GUIDE;
	}

	/**
	 * What words may hold.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function word_rules(): string {
		return <<<'GUIDE'
Words: plain text. In text, points and answers you may use **bold**, *italic* and [words](address). Links start with https://, mailto:, tel: or /. Put a web address behind words, never alone. No HTML and no [shortcodes].
GUIDE . ' ' . self::time_rule();
	}

	/**
	 * How times are written, for a new page and for a change to one.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function time_rule(): string {
		return 'In the words you write, always give a time in digits, such as 8:00, never in words. A range of times or dates may use a hyphen, such as 8:00-16:00.';
	}

	/**
	 * What must never be made up.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function no_inventing(): string {
		return <<<'GUIDE'
Never invent facts, figures, prices, names, reviews, quotes, email addresses, phone numbers or street addresses. Use quotes, stats and pricing only for what you were told; if there is nothing to put in one, leave it out and say so. Use only picture IDs you were given, and describe each picture in alt.
GUIDE;
	}

	/**
	 * Check a whole page.
	 *
	 * @since 2.7.0
	 * @param mixed $input What the model sent: `[ 'sections' => [ ... ] ]`.
	 * @return array<int, array<string, mixed>>|\WP_Error The sections in the shape SectionKit builds from.
	 */
	public static function check( mixed $input ): array|\WP_Error {
		$too_big = self::size( $input );
		if ( $too_big ) {
			return $too_big;
		}
		if (
			! is_array( $input ) || array_keys( $input ) !== [ 'sections' ]
			|| ! is_array( $input['sections'] ) || ! array_is_list( $input['sections'] )
		) {
			return self::refuse( 0, 'sections', \__( 'send one field, sections, holding a list of sections.', 'plume' ) );
		}
		if ( ! $input['sections'] || count( $input['sections'] ) > self::MAX_SECTIONS ) {
			return self::refuse(
				0,
				'sections',
				/* translators: %d: the most sections allowed. */
				\sprintf( \__( 'send between 1 and %d sections.', 'plume' ), self::MAX_SECTIONS )
			);
		}

		$sections = [];
		foreach ( $input['sections'] as $index => $section ) {
			$checked = self::section( $section, $index + 1 );
			if ( \is_wp_error( $checked ) ) {
				return $checked;
			}
			$sections[] = $checked;
		}

		return $sections;
	}

	/**
	 * The tone a section is drawn in.
	 *
	 * Form plugins leave their fields to the theme, which styles them for the page's background.
	 * On a tint some themes' fields cannot be seen, so a form is never tinted.
	 *
	 * @since NEXT_VERSION
	 * @param string      $type  Section type.
	 * @param string|null $asked Tone asked for.
	 * @return string|null
	 */
	public static function drawn_tone( string $type, ?string $asked ): ?string {
		return 'form' === $type ? 'plain' : $asked;
	}

	/**
	 * Check one section on its own, for adding or swapping one.
	 *
	 * @since 2.7.0
	 * @param mixed $section What the model sent for one section.
	 * @param int   $number  Its place on the page, for the refusal message.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function check_section( mixed $section, int $number = 1 ): array|\WP_Error {
		return self::size( $section ) ?? self::section( $section, $number );
	}

	/**
	 * Refuse an input that is too big, before anything else is done with it.
	 *
	 * @since 2.7.0
	 * @param mixed $input Anything.
	 * @return \WP_Error|null
	 */
	private static function size( mixed $input ): ?\WP_Error {
		// wp_json_encode() would quietly repair bad UTF-8, which has to be refused.
		$json = json_encode( $input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode

		if ( false === $json ) {
			return self::refuse( 0, 'sections', \__( 'the list holds text that is not valid UTF-8, or is nested too deeply.', 'plume' ) );
		}
		// An add-on's layout names do not count against the words a list may hold.
		if ( strlen( (string) preg_replace( '/,?"variant":"[a-z0-9-]{1,40}"/', '', $json ) ) > self::MAX_BYTES ) {
			return self::refuse( 0, 'sections', \__( 'the list is too long. Send fewer sections or shorter text.', 'plume' ) );
		}

		return null;
	}

	/**
	 * Check one section's fields against its type.
	 *
	 * @since 2.7.0
	 * @param mixed $section The section as sent.
	 * @param int   $number  Its place on the page.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function section( mixed $section, int $number ): array|\WP_Error {
		// An add-on's choice of layout, kept with the list. The model is never asked for it.
		$variant = '';
		if ( is_array( $section ) && array_key_exists( 'variant', $section ) ) {
			$variant = self::is_variant( $section['variant'] ) ? $section['variant'] : '';
			unset( $section['variant'] );
		}

		$unknown = self::fields( $section, self::SECTION_FIELDS, $number, '' );
		if ( $unknown ) {
			return $unknown;
		}
		$section = self::filled( $section );
		$type    = $section['type'] ?? null;
		if ( ! is_string( $type ) || ! isset( self::TYPES[ $type ] ) ) {
			return self::refuse( $number, 'type', \__( 'this is not a type of section.', 'plume' ) );
		}
		if ( ! in_array( $section['tone'] ?? null, self::TONES, true ) ) {
			return self::refuse( $number, 'tone', \__( 'use plain, soft, strong or accent.', 'plume' ) );
		}
		$rules = self::TYPES[ $type ];
		if ( isset( $rules['tones'] ) && ! in_array( $section['tone'], $rules['tones'], true ) ) {
			return self::refuse( $number, 'tone', \__( 'use plain or soft for this type of section.', 'plume' ) );
		}
		$allowed = array_merge( [ 'type', 'tone' ], $rules['need'], $rules['may'] );
		if ( isset( $rules['items'] ) ) {
			$allowed[] = 'items';
		}
		if ( isset( $rules['buttons'] ) ) {
			$allowed[] = 'buttons';
		}
		$unused = self::unused( $section, $allowed, $rules['need'], $number, '' );
		if ( $unused ) {
			return $unused;
		}

		$title  = self::plain( $section['title'] ?? '', $number, 'title' );
		$detail = self::plain( $section['detail'] ?? '', $number, 'detail' );
		$text   = 'text' === $type
			? self::paragraphs( $section['text'] ?? '', $number, 'text' )
			: self::body( $section['text'] ?? '', $number, 'text' );
		foreach ( [ $title, $detail, $text ] as $checked ) {
			if ( \is_wp_error( $checked ) ) {
				return $checked;
			}
		}

		$points  = self::points( $section['points'] ?? [], $number, 'points' );
		$buttons = self::buttons( $section['buttons'] ?? [], $rules['buttons'] ?? [ 0, 0 ], $number, 'buttons' );
		$picture = array_key_exists( 'picture', $section ) ? self::picture( $section['picture'], $number, 'picture' ) : null;
		foreach ( [ $points, $buttons, $picture ] as $checked ) {
			if ( \is_wp_error( $checked ) ) {
				return $checked;
			}
		}

		$form = null;
		if ( 'form' === $type ) {
			$id     = $section['form'];
			$plugin = is_int( $id ) ? ContactForms::plugin_of( $id ) : null;
			if ( null === $plugin ) {
				return self::refuse( $number, 'form', \__( 'this is not a contact form on this site.', 'plume' ) );
			}
			$form = [
				'id'     => $id,
				'plugin' => $plugin,
			];
		}

		$items = [];
		if ( isset( $rules['items'] ) ) {
			$items = self::items( $section['items'] ?? [], $type, $number );
			if ( \is_wp_error( $items ) ) {
				return $items;
			}
		}

		$layout = null === $picture ? 'no_picture' : 'picture_right';
		if ( array_key_exists( 'layout', $section ) ) {
			if ( ! in_array( $section['layout'], $rules['layouts'] ?? [], true ) ) {
				return self::refuse( $number, 'layout', \__( 'this type of section cannot use that layout.', 'plume' ) );
			}
			if ( 'no_picture' === $section['layout'] && null !== $picture ) {
				return self::refuse( $number, 'layout', \__( 'a picture was given, so choose where it goes or leave the picture out.', 'plume' ) );
			}
			// A layout that wants a picture still has to look finished without one.
			$layout = null === $picture ? 'no_picture' : $section['layout'];
		}

		$columns = $section['columns'] ?? null;
		if ( null !== $columns && ! in_array( $columns, self::COLUMNS, true ) ) {
			return self::refuse( $number, 'columns', \__( 'use 2, 3 or 4.', 'plume' ) );
		}
		$count     = count( $items );
		$columns ??= $count <= 4 ? max( 1, $count ) : ( 0 === $count % 4 ? 4 : 3 );

		return [
			'type'    => $type,
			'tone'    => self::drawn_tone( $type, $section['tone'] ),
			'title'   => $title,
			'detail'  => $detail,
			'text'    => (array) ( '' === $text ? [] : $text ),
			'points'  => $points,
			'buttons' => $buttons,
			'picture' => $picture,
			'layout'  => $layout,
			'items'   => $items,
			'columns' => $columns,
			'form'    => $form,
			'variant' => $variant,
		];
	}

	/**
	 * Sections as a model sent them, without any layout it named: only an add-on may.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $sections Anything.
	 * @return mixed
	 */
	public static function without_layouts( mixed $sections ): mixed {
		return is_array( $sections )
			? array_map( static fn( mixed $section ): mixed => is_array( $section ) ? array_diff_key( $section, [ 'variant' => true ] ) : $section, $sections )
			: $sections;
	}

	/**
	 * Whether a type's item words are kept as plain text, for whoever draws them to escape.
	 *
	 * @since NEXT_VERSION
	 * @param string $type Section type.
	 * @return bool
	 */
	public static function has_plain_items( string $type ): bool {
		return ! empty( self::TYPES[ $type ]['item']['plain'] );
	}

	/**
	 * Whether a value can name a section layout.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $value Anything.
	 * @return bool
	 */
	public static function is_variant( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-z0-9-]{1,40}$/D', $value );
	}

	/**
	 * Check the items of a section.
	 *
	 * @since 2.7.0
	 * @param mixed  $items  The list as sent.
	 * @param string $type   Section type.
	 * @param int    $number Section number.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private static function items( mixed $items, string $type, int $number ): array|\WP_Error {
		[ $fewest, $most ] = self::TYPES[ $type ]['items'];
		$rules             = self::TYPES[ $type ]['item'];

		if ( ! is_array( $items ) || ! array_is_list( $items ) || count( $items ) < $fewest || count( $items ) > $most ) {
			return self::refuse(
				$number,
				'items',
				/* translators: 1: the fewest items allowed, 2: the most. */
				\sprintf( \__( 'this type of section takes a list of %1$d to %2$d items.', 'plume' ), $fewest, $most )
			);
		}

		$allowed = array_merge( $rules['need'], $rules['may'] );
		if ( isset( $rules['buttons'] ) ) {
			$allowed[] = 'buttons';
		}

		$out      = [];
		$pictures = 0;
		foreach ( $items as $index => $item ) {
			$at    = 'items ' . ( $index + 1 ) . ', ';
			$error = self::fields( $item, self::ITEM_FIELDS, $number, $at );
			if ( $error ) {
				return $error;
			}
			$item = self::filled( $item );
			// A card with a picture already looks finished without words under its title.
			$need  = 'cards' === $type && isset( $item['picture'] ) ? [ 'title' ] : $rules['need'];
			$error = self::unused( $item, $allowed, $need, $number, $at );
			if ( $error ) {
				return $error;
			}

			$title   = self::plain( $item['title'] ?? '', $number, $at . 'title' );
			$detail  = self::plain( $item['detail'] ?? '', $number, $at . 'detail' );
			$text    = empty( $rules['plain'] )
				? self::body( $item['text'] ?? '', $number, $at . 'text' )
				: self::plain( $item['text'] ?? '', $number, $at . 'text' );
			$points  = self::points( $item['points'] ?? [], $number, $at . 'points' );
			$buttons = self::buttons( $item['buttons'] ?? [], [ 0, $rules['buttons'] ?? 0 ], $number, $at . 'buttons' );
			$picture = array_key_exists( 'picture', $item ) ? self::picture( $item['picture'], $number, $at . 'picture' ) : null;
			foreach ( [ $title, $detail, $text, $points, $buttons, $picture ] as $checked ) {
				if ( \is_wp_error( $checked ) ) {
					return $checked;
				}
			}

			$featured = $item['featured'] ?? false;
			if ( ! is_bool( $featured ) ) {
				return self::refuse( $number, $at . 'featured', \__( 'use true or false.', 'plume' ) );
			}

			// Two fields shown as one line are checked again as that line.
			$citation = '' === $detail ? $title : "{$title}, {$detail}";
			if ( InlineText::opens_shortcode( $citation ) ) {
				return self::refuse( $number, $at . 'detail', self::shortcode_reason() );
			}

			$pictures += null === $picture ? 0 : 1;
			$out[]     = [
				'title'    => $title,
				'detail'   => $detail,
				'citation' => $citation,
				'text'     => $text,
				'points'   => $points,
				'buttons'  => $buttons,
				'picture'  => $picture,
				'featured' => $featured,
			];
		}

		if ( $pictures && count( $out ) !== $pictures ) {
			return self::refuse( $number, 'items', \__( 'give every item a picture, or none.', 'plume' ) );
		}

		return $out;
	}

	/**
	 * Refuse anything that is not an object, or that has a field that does not exist.
	 *
	 * @since 2.7.0
	 * @param mixed    $value  A section, item, button or picture.
	 * @param string[] $fields The fields it may have.
	 * @param int      $number Section number.
	 * @param string   $at     Where in the section.
	 * @return \WP_Error|null
	 */
	private static function fields( mixed $value, array $fields, int $number, string $at ): ?\WP_Error {
		if ( ! is_array( $value ) || ! $value || array_is_list( $value ) || array_diff( array_keys( $value ), $fields ) ) {
			return self::refuse(
				$number,
				rtrim( $at, ', ' ),
				/* translators: %s: a list of field names. */
				\sprintf( \__( 'this takes an object with these fields only: %s.', 'plume' ), implode( ', ', $fields ) )
			);
		}

		return null;
	}

	/**
	 * Leave out the fields sent empty, which the design guide allows for any field not in use.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed> $value A section or item.
	 * @return array<string, mixed>
	 */
	private static function filled( array $value ): array {
		foreach ( $value as $field => $given ) {
			// A number or picture nobody chose arrives as 0 from some models.
			$blank = '' === $given || [] === $given
				|| ( 0 === $given && in_array( $field, [ 'columns', 'form' ], true ) )
				|| ( 'picture' === $field && is_array( $given ) && empty( $given['id'] ) );
			if ( $blank ) {
				unset( $value[ $field ] );
			}
		}

		return $value;
	}

	/**
	 * Refuse a filled field the type would leave off the page, and an empty one it needs.
	 *
	 * @since 2.7.0
	 * @param array<string, mixed> $value   A section or item.
	 * @param string[]             $allowed Fields its type uses.
	 * @param string[]             $needed  Fields its type must have.
	 * @param int                  $number  Section number.
	 * @param string               $at      Where in the section.
	 * @return \WP_Error|null
	 */
	private static function unused( array $value, array $allowed, array $needed, int $number, string $at ): ?\WP_Error {
		foreach ( $value as $field => $given ) {
			if ( ! in_array( $field, $allowed, true ) && false !== $given ) {
				return self::refuse( $number, $at . $field, \__( 'this type of section does not show this field, so leave it out.', 'plume' ) );
			}
		}
		foreach ( $needed as $field ) {
			if ( ! isset( $value[ $field ] ) || ( is_string( $value[ $field ] ) && '' === trim( $value[ $field ] ) ) ) {
				return self::refuse( $number, $at . $field, \__( 'this is needed and is missing.', 'plume' ) );
			}
		}

		return null;
	}

	/**
	 * A heading, label, price, name or alt text: one line of plain text.
	 *
	 * @since 2.7.0
	 * @param mixed  $value  The value as sent.
	 * @param int    $number Section number.
	 * @param string $field  Field name.
	 * @return string|\WP_Error
	 */
	private static function plain( mixed $value, int $number, string $field ): string|\WP_Error {
		$error = self::string( $value, $number, $field, self::MAX_PLAIN, '' );
		if ( $error ) {
			return $error;
		}
		// No "u" flag, to match autoembed: it does not count a non-breaking or wide space as a space.
		if ( 1 === preg_match( '~^\s*https?://\S+\s*$~i', $value ) ) {
			return self::refuse( $number, $field, \__( 'a web address alone would turn into an embed. Use words instead.', 'plume' ) );
		}

		return trim( $value );
	}

	/**
	 * Body text, converted to the HTML that goes inside a block.
	 *
	 * @since 2.7.0
	 * @param mixed  $value  The value as sent.
	 * @param int    $number Section number.
	 * @param string $field  Field name.
	 * @return string|\WP_Error Empty for empty text.
	 */
	private static function body( mixed $value, int $number, string $field ): string|\WP_Error {
		$value = is_string( $value ) ? str_replace( "\r\n", "\n", $value ) : $value;
		$error = self::string( $value, $number, $field, self::MAX_BODY, "\n" );
		if ( $error ) {
			return $error;
		}
		if ( '' === trim( $value ) ) {
			return '';
		}
		$html = InlineText::to_html( trim( $value ) );
		if ( \is_wp_error( $html ) ) {
			// The check's own message can quote the address, so only its code is passed on.
			return self::refuse( $number, $field, self::body_reason( (string) $html->get_error_code() ) );
		}

		// Several themes give code its own colour, which cannot be read on a coloured section.
		if ( str_contains( $html, '<code>' ) ) {
			return self::refuse( $number, $field, \__( 'code formatting cannot be used here. Leave out the backticks.', 'plume' ) );
		}

		$links = new \WP_HTML_Tag_Processor( $html );
		while ( $links->next_tag( [ 'tag_name' => 'a' ] ) ) {
			if ( self::cut_on_save( (string) $links->get_attribute( 'href' ) ) ) {
				return self::refuse( $number, $field, self::colon_reason() );
			}
		}

		return $html;
	}

	/**
	 * Body text split into paragraphs at blank lines.
	 *
	 * @since 2.7.0
	 * @param mixed  $value  The value as sent.
	 * @param int    $number Section number.
	 * @param string $field  Field name.
	 * @return string[]|\WP_Error
	 */
	private static function paragraphs( mixed $value, int $number, string $field ): array|\WP_Error {
		// Before the check, which lets a new line through but not a carriage return.
		$value = is_string( $value ) ? str_replace( "\r\n", "\n", $value ) : $value;
		$error = self::string( $value, $number, $field, self::MAX_BODY, "\n" );
		if ( $error ) {
			return $error;
		}

		$out = [];
		foreach ( preg_split( '/\n\s*\n/', trim( $value ) ) as $paragraph ) {
			$html = self::body( $paragraph, $number, $field );
			if ( \is_wp_error( $html ) ) {
				return $html;
			}
			$out[] = $html;
		}

		return array_values( array_filter( $out, static fn( string $html ): bool => '' !== $html ) );
	}

	/**
	 * A list of short body texts.
	 *
	 * @since 2.7.0
	 * @param mixed  $value  The value as sent.
	 * @param int    $number Section number.
	 * @param string $field  Field name.
	 * @return string[]|\WP_Error
	 */
	private static function points( mixed $value, int $number, string $field ): array|\WP_Error {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_ENTRIES ) {
			/* translators: %d: the most points allowed. */
			return self::refuse( $number, $field, \sprintf( \__( 'this takes a list of up to %d texts.', 'plume' ), self::MAX_ENTRIES ) );
		}

		$out = [];
		foreach ( $value as $point ) {
			$html = self::body( $point, $number, $field );
			if ( \is_wp_error( $html ) ) {
				return $html;
			}
			if ( '' === $html ) {
				return self::refuse( $number, $field, \__( 'a point is empty.', 'plume' ) );
			}
			$out[] = $html;
		}

		return $out;
	}

	/**
	 * Buttons, each a label and a link.
	 *
	 * @since 2.7.0
	 * @param mixed  $value  The value as sent.
	 * @param int[]  $range  Fewest and most.
	 * @param int    $number Section number.
	 * @param string $field  Field name.
	 * @return array<int, array{label: string, link: string}>|\WP_Error
	 */
	private static function buttons( mixed $value, array $range, int $number, string $field ): array|\WP_Error {
		[ $fewest, $most ] = $range;
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < $fewest || count( $value ) > $most ) {
			return self::refuse(
				$number,
				$field,
				/* translators: 1: the fewest buttons allowed, 2: the most. */
				\sprintf( \__( 'this takes a list of %1$d to %2$d buttons.', 'plume' ), $fewest, $most )
			);
		}

		$out = [];
		foreach ( $value as $button ) {
			$error = self::fields( $button, [ 'label', 'link' ], $number, $field . ', ' );
			if ( $error ) {
				return $error;
			}
			$label = self::plain( $button['label'] ?? '', $number, $field . ', label' );
			if ( \is_wp_error( $label ) ) {
				return $label;
			}
			if ( '' === $label ) {
				return self::refuse( $number, $field . ', label', \__( 'this is needed and is missing.', 'plume' ) );
			}

			$link  = $button['link'] ?? '';
			$error = self::string( $link, $number, $field . ', link', self::MAX_LINK, '' );
			if ( $error ) {
				return $error;
			}
			if ( ! InlineText::is_allowed_link( $link ) ) {
				return self::refuse( $number, $field . ', link', \__( 'use an address that starts with https://, mailto:, tel: or /.', 'plume' ) );
			}
			if ( self::cut_on_save( $link ) ) {
				return self::refuse( $number, $field . ', link', self::colon_reason() );
			}

			$out[] = [
				'label' => $label,
				'link'  => $link,
			];
		}

		return $out;
	}

	/**
	 * A picture from the media library that this person may see.
	 *
	 * @since 2.7.0
	 * @param mixed  $value  The value as sent: `[ 'id' => 12, 'alt' => '...' ]`.
	 * @param int    $number Section number.
	 * @param string $field  Field name.
	 * @return array{id: int, url: string, alt: string}|\WP_Error
	 */
	private static function picture( mixed $value, int $number, string $field ): array|\WP_Error {
		$error = self::fields( $value, [ 'id', 'alt' ], $number, $field . ', ' );
		if ( $error ) {
			return $error;
		}
		$alt = self::plain( $value['alt'] ?? '', $number, $field . ', alt' );
		if ( \is_wp_error( $alt ) ) {
			return $alt;
		}

		// One message for every failure, so a refusal says nothing about a hidden attachment.
		$missing = self::refuse( $number, $field . ', id', \__( 'this is not a picture you can use.', 'plume' ) );
		$id      = $value['id'] ?? null;
		$url     = is_int( $id ) ? self::picture_address( $id ) : null;
		if ( null === $url ) {
			return $missing;
		}

		if ( '' === $alt ) {
			// Another plugin may have stored something that is not text.
			$stored = \get_post_meta( $id, '_wp_attachment_image_alt', true );
			$alt    = self::plain( is_string( $stored ) ? $stored : '', $number, $field . ', alt' );
			if ( \is_wp_error( $alt ) ) {
				return $alt;
			}
		}
		// WordPress filters a block's settings and its HTML differently, so "<" breaks the block for some authors.
		if ( str_contains( $alt, '<' ) ) {
			return self::refuse( $number, $field . ', alt', \__( 'alt text cannot hold "<".', 'plume' ) );
		}

		return [
			'id'  => $id,
			'url' => $url,
			'alt' => $alt,
		];
	}

	/**
	 * Where a picture is, when the current person may use it.
	 *
	 * @since NEXT_VERSION
	 * @param int $id Attachment ID.
	 * @return string|null Null when the number is no picture this person may see.
	 */
	public static function picture_address( int $id ): ?string {
		if ( $id <= 0 || ! \current_user_can( 'read_post', $id ) || ! \wp_attachment_is_image( $id ) ) {
			return null;
		}
		$url = \wp_get_attachment_image_url( $id, 'large' );

		return $url ? $url : null;
	}

	/**
	 * The checks every string goes through, wherever it came from.
	 *
	 * @since 2.7.0
	 * @param mixed  $value   The value.
	 * @param int    $number  Section number.
	 * @param string $field   Field name.
	 * @param int    $limit   Most characters.
	 * @param string $breaks  Control characters this field may hold.
	 * @return \WP_Error|null
	 */
	private static function string( mixed $value, int $number, string $field, int $limit, string $breaks ): ?\WP_Error {
		if ( ! is_string( $value ) ) {
			return self::refuse( $number, $field, \__( 'this takes text.', 'plume' ) );
		}
		// Control characters, line separators and direction overrides. A failed match refuses too.
		$rest = '' === $breaks ? $value : str_replace( $breaks, '', $value );
		if ( 0 !== preg_match( '/[\x{00}-\x{1F}\x{7F}-\x{9F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $rest ) ) {
			return self::refuse( $number, $field, \__( 'this holds a hidden or control character, or a line break where one cannot go.', 'plume' ) );
		}
		if ( mb_strlen( $value, 'UTF-8' ) > $limit ) {
			/* translators: %d: the most characters allowed. */
			return self::refuse( $number, $field, \sprintf( \__( 'this is over %d characters.', 'plume' ), $limit ) );
		}
		if ( InlineText::opens_shortcode( $value ) ) {
			return self::refuse( $number, $field, self::shortcode_reason() );
		}

		return null;
	}

	/**
	 * Whether WordPress would cut a link when someone without `unfiltered_html` saves it: it
	 * reads whatever is before a colon in a relative address as an unknown protocol.
	 *
	 * @since 2.7.0
	 * @param string $link An allowed address.
	 * @return bool
	 */
	public static function cut_on_save( string $link ): bool {
		return 1 === preg_match( '/^[\/#?][^:]*:/', $link );
	}

	/**
	 * Why a relative link with a colon is refused.
	 *
	 * @since 2.7.0
	 * @return string
	 */
	private static function colon_reason(): string {
		return \__( 'a short address with a colon in it gets cut when saved. Use the full https:// address.', 'plume' );
	}

	/**
	 * Why a shortcode is refused.
	 *
	 * @since 2.7.0
	 * @return string
	 */
	private static function shortcode_reason(): string {
		return \__( 'this holds a shortcode, which would run on the page. Leave it out.', 'plume' );
	}

	/**
	 * Why body text was refused, without repeating it.
	 *
	 * @since 2.7.0
	 * @param string $code Error code from InlineText.
	 * @return string
	 */
	private static function body_reason( string $code ): string {
		return match ( $code ) {
			'plume_page_shortcode'    => self::shortcode_reason(),
			'plume_page_bare_address' => \__( 'a web address alone on a line would turn into an embed. Put it behind words as a link.', 'plume' ),
			'plume_page_link'         => \__( 'a link in this text uses an address that is not allowed. Start it with https://, mailto:, tel: or /.', 'plume' ),
			default                   => \__( 'this text cannot be used. Send plain words.', 'plume' ),
		};
	}

	/**
	 * A refusal that says where the fault is.
	 *
	 * @since 2.7.0
	 * @param int    $number Section number, or 0 for the whole list.
	 * @param string $field  Field name.
	 * @param string $reason What is wrong.
	 * @return \WP_Error
	 */
	private static function refuse( int $number, string $field, string $reason ): \WP_Error {
		$where = 0 === $number
			? $field
			/* translators: 1: section number, 2: field name. */
			: \sprintf( \__( 'Section %1$d, %2$s', 'plume' ), $number, '' === $field ? 'section' : $field );

		return new \WP_Error(
			'plume_page_kit_invalid',
			"{$where}: {$reason}",
			[
				'section' => $number,
				'field'   => $field,
			]
		);
	}
}
