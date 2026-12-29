<?php
/**
 * What of an Elementor page may be changed.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\ElementorFields;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Real WordPress, because the checks rely on its HTML, shortcode and media functions.
 * The elements are in the shape Elementor stores them.
 *
 * @group integration
 */
class ElementorFieldsTest extends IntegrationTestCase {

	private static function widget( string $id, string $type, array $settings ): array {
		return [
			'id'         => $id,
			'elType'     => 'widget',
			'widgetType' => $type,
			'settings'   => $settings,
			'elements'   => [],
		];
	}

	private static function container( string $id, array $children ): array {
		return [
			'id'       => $id,
			'elType'   => 'container',
			'settings' => [],
			'elements' => $children,
		];
	}

	private static function page(): array {
		return [
			self::container(
				'c1',
				[
					self::widget( 'h1', 'heading', [ 'title' => 'Welcome' ] ),
					self::widget(
						'b1',
						'button',
						[
							'text' => 'Read more',
							'link' => [
								'url'         => '/about/',
								'is_external' => 'on',
							],
						]
					),
				]
			),
			self::container(
				'c2',
				[
					self::widget( 'x1', 'html', [ 'html' => '<script>a()</script>' ] ),
					self::widget( 's1', 'spacer', [] ),
					self::widget( 'g1', 'global', [] ) + [ 'templateID' => 7 ],
					self::widget(
						'a1',
						'accordion',
						[
							'tabs' => [
								[
									'tab_title'   => 'Delivery?',
									'tab_content' => '<p>Yes.</p>',
								],
								[
									'tab_title'   => 'Hours?',
									'tab_content' => '[gallery]',
								],
							],
						]
					),
					self::widget(
						'h2',
						'heading',
						[
							'title'       => 'From elsewhere',
							'__dynamic__' => [ 'title' => '[elementor-tag]' ],
						]
					),
				]
			),
		];
	}

	public function test_only_listed_words_and_links_are_offered_and_the_rest_is_left_alone(): void {
		$parts = array_column( ElementorFields::parts( self::page() ), null, 'id' );

		$this->assertSame( [ 'h1', 'b1', 'x1', 'g1', 'a1', 'h2' ], array_keys( $parts ) );
		$this->assertSame( 'Welcome', $parts['h1']['fields']['title']['value'] );
		$this->assertSame( '/about/', $parts['b1']['fields']['link']['value'] );
		$this->assertSame( [], $parts['x1']['fields'] );
		$this->assertSame( 'global', $parts['g1']['widget'] );
		$this->assertSame( [], $parts['g1']['fields'] );
		$this->assertArrayHasKey( 'tabs.0.tab_content', $parts['a1']['fields'] );
		$this->assertContains( 'tabs.1.tab_content', $parts['a1']['left'] );
		$this->assertContains( 'title', $parts['h2']['left'] );
		$this->assertArrayNotHasKey( 'title', $parts['h2']['fields'] );
		$this->assertSame( 1, $parts['a1']['section'] );
	}

	public function test_a_change_touches_one_field_and_a_link_keeps_how_it_opens(): void {
		$changed = ElementorFields::apply(
			self::page(),
			[
				[
					'id'    => 'b1',
					'field' => 'link',
					'new'   => '/weddings/',
				],
				[
					'id'    => 'a1',
					'field' => 'tabs.0.tab_title',
					'new'   => 'Do you deliver?',
				],
			]
		);

		$expected                                                   = self::page();
		$expected[0]['elements'][1]['settings']['link']['url']       = '/weddings/';
		$expected[1]['elements'][3]['settings']['tabs'][0]['tab_title'] = 'Do you deliver?';
		$this->assertSame( $expected, $changed );
	}

	/**
	 * @dataProvider refused_values
	 */
	public function test_values_that_would_do_more_than_show_words_are_refused( string $type, string $value ): void {
		$this->assertWPError(
			ElementorFields::clean(
				[
					'type'  => $type,
					'value' => '',
				],
				$value,
				0
			)
		);
	}

	public static function refused_values(): array {
		return [
			'script'                    => [ 'rich', '<p>Hi</p><script>a()</script>' ],
			'event handler'             => [ 'rich', '<p onclick="a()">Hi</p>' ],
			'frame'                     => [ 'rich', '<iframe src="https://example.org"></iframe>' ],
			'style'                     => [ 'rich', '<p style="color:red">Hi</p>' ],
			'link that runs code'       => [ 'rich', '<a href="javascript:a()">Hi</a>' ],
			'tag that never closes'     => [ 'rich', 'Fresh bread daily. <img src=x onerror=alert(document.domain)//<p>Come in.</p>' ],
			'tag cut off at the end'    => [ 'rich', 'Fresh bread daily. <img src=x onerror=alert(document.domain)' ],
			'handler after a slash'     => [ 'rich', '<p/onclick=a()>Hi</p>' ],
			'second attribute on a link' => [ 'rich', '<a href="/a/"onclick="a()">Hi</a>' ],
			'vertical tab in a tag'     => [ 'rich', "<p><a\x0Bhref=\"x autofocus tabindex=1 onfocus=a() \">Hi</a></p>" ],
			'control character'         => [ 'plain', "Big\x00news" ],
			'shortcode'                 => [ 'rich', 'See [gallery]' ],
			'address alone on a line'   => [ 'rich', "Watch this\nhttps://example.org/video" ],
			'tags in a plain field'     => [ 'plain', '<strong>Big</strong>' ],
			'address that runs code'    => [ 'link', 'javascript:a()' ],
			'another scheme'            => [ 'link', 'data:text/html,hi' ],
			'nothing'                   => [ 'plain', '   ' ],
			'too long'                  => [ 'plain', str_repeat( 'a', 5001 ) ],
		];
	}

	/**
	 * @dataProvider taken_values
	 */
	public function test_ordinary_words_and_links_are_taken_as_written( string $type, string $value ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame(
			$value,
			ElementorFields::clean(
				[
					'type'  => $type,
					'value' => '',
				],
				$value,
				0
			)
		);
	}

	public static function taken_values(): array {
		return [
			'formatted text' => [ 'rich', '<p>Roses &amp; <strong>lilies</strong> & more.</p><ul><li><a href="/weddings/">Weddings</a></li></ul>' ],
			'plain words'    => [ 'plain', 'Tom & Sons, 2 to 3 days' ],
			'telephone'      => [ 'link', 'tel:01632960418' ],
			'path'           => [ 'link', '/contact/' ],
		];
	}

	public function test_without_the_right_to_post_any_html_a_value_is_kept_as_elementor_will_store_it(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$field = [
			'type'  => 'plain',
			'value' => '',
		];

		$this->assertSame( 'Bread &amp; cakes', ElementorFields::clean( $field, 'Bread & cakes', 0 ) );
	}

	public function test_a_picture_must_be_one_from_the_media_library_the_person_may_see(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$picture = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		update_post_meta( $picture, '_wp_attachment_image_alt', 'A field' );
		$field = [
			'type'  => 'picture',
			'value' => [
				'id'     => 1,
				'url'    => 'https://example.org/old.jpg',
				'source' => 'library',
			],
		];

		$new = ElementorFields::clean( $field, '', $picture );

		$this->assertSame( $picture, $new['id'] );
		$this->assertSame( wp_get_attachment_url( $picture ), $new['url'] );
		$this->assertSame( 'library', $new['source'] );
		$this->assertWPError( ElementorFields::clean( $field, 'https://example.org/other.jpg', 0 ) );
		$this->assertWPError( ElementorFields::clean( $field, '', self::factory()->post->create() ) );
	}
}
