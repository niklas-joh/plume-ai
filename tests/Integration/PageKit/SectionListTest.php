<?php
/**
 * What the section list accepts and refuses.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageKit;

use Plume\PageKit\SectionList;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\StrictSchema;

/**
 * The list is untrusted: anything outside the rules is refused with the place of the fault.
 */
class SectionListTest extends IntegrationTestCase {

	/**
	 * Sign in as someone who can write pages.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * A section with the fields a model always sends.
	 *
	 * @param array<string, mixed> $fields Fields to set.
	 * @return array<string, mixed>
	 */
	private static function section( array $fields = [] ): array {
		return $fields + [
			'type'    => 'text',
			'tone'    => 'plain',
			'title'   => 'A title',
			'text'    => 'Some words.',
			'detail'  => '',
			'items'   => [],
			'buttons' => [],
		];
	}

	/**
	 * A call to action with one button to an address.
	 *
	 * @param mixed $link The address.
	 * @return array<string, mixed>
	 */
	private static function button_to( mixed $link ): array {
		return self::section(
			[
				'type'    => 'call_to_action',
				'buttons' => [
					[
						'label' => 'Go',
						'link'  => $link,
					],
				],
			]
		);
	}

	/**
	 * Sections that must be refused, with the field each refusal names.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function refused_sections(): array {
		$entry = [
			'title'  => 'Name',
			'text'   => 'Words',
			'detail' => '',
		];

		return [
			'unknown type'                   => [ self::section( [ 'type' => 'carousel' ] ), 'type' ],
			'unknown tone'                   => [ self::section( [ 'tone' => 'neon' ] ), 'tone' ],
			'unknown field'                  => [ self::section( [ 'className' => 'x' ] ), '' ],
			'filled field the type ignores'  => [ self::section( [ 'detail' => 'Unseen' ] ), 'detail' ],
			'number where text belongs'      => [ self::section( [ 'title' => 12 ] ), 'title' ],
			'list where text belongs'        => [ self::section( [ 'text' => [ 'a', 'b' ] ] ), 'text' ],
			'missing text'                   => [ self::section( [ 'text' => '  ' ] ), 'text' ],
			'line break in a title'          => [ self::section( [ 'title' => "One\nTwo" ] ), 'title' ],
			'direction override'             => [ self::section( [ 'title' => "abc\u{202E}def" ] ), 'title' ],
			'control character'              => [ self::section( [ 'text' => "abc\x07def" ] ), 'text' ],
			'shortcode in a title'           => [ self::section( [ 'title' => 'See [gallery ids="1"]' ] ), 'title' ],
			'shortcode in body text'         => [ self::section( [ 'text' => 'See [gallery' ] ), 'text' ],
			'shortcode before two hyphens'   => [ self::section( [ 'title' => 'See [gallery-- ids=1]' ] ), 'title' ],
			'bare video address'             => [ self::section( [ 'text' => 'https://www.youtube.com/watch?v=abc' ] ), 'text' ],
			'body address with an odd space' => [ self::section( [ 'text' => "https://example.com/a\u{00A0}b" ] ), 'text' ],
			'bare address as a title'        => [ self::section( [ 'title' => 'https://example.com/video' ] ), 'title' ],
			'layout where there is none'     => [ self::section( [ 'layout' => false ] ), 'layout' ],
			'needed field sent empty'        => [ self::section( [ 'title' => '' ] ), 'title' ],
			'address with an odd space'      => [ self::section( [ 'title' => "https://example.com/a\u{00A0}b" ] ), 'title' ],
			'script link in text'            => [ self::section( [ 'text' => 'A [link](javascript:alert) here.' ] ), 'text' ],
			'code formatting'                => [ self::section( [ 'text' => 'Run `this` now.' ] ), 'text' ],
			'script link on a button'        => [ self::button_to( 'javascript:alert(1)' ), 'buttons, link' ],
			'another site without a scheme'  => [ self::button_to( '//example.com' ), 'buttons, link' ],
			'short address with a colon'     => [ self::button_to( '/wiki/Help:Contents' ), 'buttons, link' ],
			'title over the limit'           => [ self::section( [ 'title' => str_repeat( 'a', 201 ) ] ), 'title' ],
			'text over the limit'            => [ self::section( [ 'text' => str_repeat( 'a ', 1001 ) ] ), 'text' ],
			'too many items'                 => [
				self::section(
					[
						'type'  => 'questions',
						'text'  => '',
						'items' => array_fill( 0, 13, $entry ),
					]
				),
				'items',
			],
			'too many buttons'               => [
				self::section(
					[
						'type'    => 'call_to_action',
						'buttons' => array_fill(
							0,
							3,
							[
								'label' => 'Go',
								'link'  => '/go',
							]
						),
					]
				),
				'buttons',
			],
			'featured that is not yes or no' => [
				self::section(
					[
						'type'  => 'pricing',
						'text'  => '',
						'items' => [
							[
								'title'    => 'Plan',
								'text'     => '',
								'detail'   => '10',
								'featured' => 'yes',
							],
						],
					]
				),
				'items 1, featured',
			],
		];
	}

	/**
	 * Each fault is refused, and the refusal says where without repeating the value.
	 *
	 * @dataProvider refused_sections
	 *
	 * @param array<string, mixed> $section The section.
	 * @param string               $field   The field the refusal names.
	 * @return void
	 */
	public function test_a_faulty_section_is_refused_with_its_place( array $section, string $field ): void {
		$result = SectionList::check( [ 'sections' => [ self::section(), $section ] ] );

		$this->assertWPError( $result );
		$this->assertSame( 2, $result->get_error_data()['section'] );
		$this->assertSame( $field, $result->get_error_data()['field'] );
		foreach ( [ 'javascript', 'gallery', 'youtube', 'Help:Contents', 'carousel' ] as $value ) {
			$this->assertStringNotContainsString( $value, $result->get_error_message() );
		}
	}

	/**
	 * A model may send every field it does not use as an empty one.
	 *
	 * @return void
	 */
	public function test_an_unused_field_may_be_sent_empty(): void {
		$empty = [
			'picture' => '',
			'layout'  => '',
			'columns' => '',
			'points'  => '',
			'buttons' => '',
			'items'   => '',
		];
		$item  = [
			'title'    => 'One',
			'text'     => 'Words.',
			'detail'   => '',
			'picture'  => [],
			'points'   => '',
			'buttons'  => '',
			'featured' => '',
		];
		$cards = [
			'type'  => 'cards',
			'tone'  => 'soft',
			'items' => [ $item, $item ],
		];

		$this->assertNotWPError( SectionList::check( [ 'sections' => [ self::section( $empty ), $cards + [ 'picture' => [] ] ] ] ) );
	}

	/**
	 * Faults in the list as a whole.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function refused_lists(): array {
		$long = self::section( [ 'text' => str_repeat( 'word ', 399 ) ] );

		return [
			'not a list'        => [ 'sections' ],
			'no sections'       => [ [ 'sections' => [] ] ],
			'extra field'       => [
				[
					'sections' => [ self::section() ],
					'css'      => 'x',
				],
			],
			'too many sections' => [ [ 'sections' => array_fill( 0, 21, self::section() ) ] ],
			'too long'          => [ [ 'sections' => array_fill( 0, 20, $long + [ 'points' => [ str_repeat( 'a', 500 ) ] ] ) ] ],
			'not valid UTF-8'   => [ [ 'sections' => [ self::section( [ 'title' => "a\xC3" ] ) ] ] ],
		];
	}

	/**
	 * A list that is too big or the wrong shape is refused whole, never shortened.
	 *
	 * @dataProvider refused_lists
	 *
	 * @param mixed $input The list.
	 * @return void
	 */
	public function test_a_list_of_the_wrong_shape_or_size_is_refused( mixed $input ): void {
		$this->assertWPError( SectionList::check( $input ) );
	}

	/**
	 * A layout's name is put on after the words were accepted, so it must not push them over.
	 *
	 * @return void
	 */
	public function test_layout_names_do_not_count_against_the_size_of_a_list(): void {
		$sections = array_fill( 0, 20, self::section( [ 'text' => '' ] ) );
		$spare    = 40000 - strlen( (string) wp_json_encode( [ 'sections' => $sections ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		foreach ( $sections as $index => $section ) {
			$sections[ $index ]['text'] = str_repeat( 'a', intdiv( $spare, 20 ) + ( $index < $spare % 20 ? 1 : 0 ) );
		}
		$this->assertNotWPError( SectionList::check( [ 'sections' => $sections ] ), 'At the limit.' );

		$named = array_map( static fn( array $section ): array => $section + [ 'variant' => 'quotes-lead' ], $sections );

		$this->assertNotWPError( SectionList::check( [ 'sections' => $named ] ) );
	}

	/**
	 * A strict tool call sends every field, so a picture numbered 0 is no picture.
	 *
	 * @return void
	 */
	public function test_a_picture_numbered_zero_is_no_picture(): void {
		$result = SectionList::check_section(
			self::section(
				[
					'type'    => 'hero',
					'picture' => [
						'id'  => 0,
						'alt' => '',
					],
				]
			)
		);

		$this->assertNotWPError( $result );
		$this->assertEmpty( $result['picture'] ?? null );
	}

	/**
	 * Every picture that cannot be used is refused in the same words, so that a refusal
	 * says nothing about an attachment the person may not see.
	 *
	 * @return void
	 */
	public function test_every_unusable_picture_is_refused_alike(): void {
		$owner   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$private = self::factory()->post->create(
			[
				'post_status' => 'private',
				'post_author' => $owner,
			]
		);
		$hidden  = self::picture( $private );
		$paper   = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'application/pdf',
				'post_status'    => 'inherit',
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );

		$messages = [];
		foreach ( [ 999999, $hidden, $paper, (string) $paper, -1 ] as $id ) {
			$result = SectionList::check_section(
				self::section(
					[
						'type'    => 'hero',
						'picture' => [
							'id'  => $id,
							'alt' => '',
						],
					]
				)
			);
			$this->assertWPError( $result );
			$messages[] = $result->get_error_message();
		}

		$this->assertCount( 1, array_unique( $messages ) );
	}

	/**
	 * Text from the media library is held to the same rules as text from the model.
	 *
	 * @return void
	 */
	public function test_alt_text_from_the_library_is_checked(): void {
		$id      = self::picture();
		$section = self::section(
			[
				'type'    => 'hero',
				'picture' => [
					'id'  => $id,
					'alt' => '',
				],
			]
		);

		update_post_meta( $id, '_wp_attachment_image_alt', 'A "red" door' );
		$this->assertSame( 'A "red" door', SectionList::check_section( $section )['picture']['alt'] );

		foreach ( [ '[gallery]', 'a < b', "two\nlines" ] as $hostile ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $hostile );
			$this->assertWPError( SectionList::check_section( $section ) );
		}

		update_post_meta( $id, '_wp_attachment_image_alt', [ 'door' ] );
		$this->assertSame( '', SectionList::check_section( $section )['picture']['alt'] );
	}

	/**
	 * The tool parameters stay inside what strict tool calls allow.
	 *
	 * @return void
	 */
	public function test_the_schema_can_be_sent_as_a_strict_tool(): void {
		$strict = StrictSchema::derive( SectionList::schema() );

		$this->assertNotNull( $strict );
		$this->assertLessThanOrEqual( StrictSchema::MAX_OPTIONAL, $strict['optional'] );
	}

	/**
	 * A picture in the media library.
	 *
	 * @param int $parent Post it is attached to.
	 * @return int
	 */
	private static function picture( int $parent = 0 ): int {
		$id = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
				'post_parent'    => $parent,
			]
		);
		update_post_meta( $id, '_wp_attached_file', '2026/12/door.jpg' );

		return $id;
	}
}
