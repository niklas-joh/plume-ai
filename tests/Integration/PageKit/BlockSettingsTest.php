<?php
/**
 * What a design's CSS becomes in the blocks' own settings.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageKit;

use Plume\PageKit\BlockSettings;
use Plume\PageKit\Blocks;

class BlockSettingsTest extends \WP_UnitTestCase {

	/**
	 * A section holding some blocks, with the values a design's CSS gives them.
	 *
	 * @param string $css   The section's CSS.
	 * @param string ...$inner Blocks, two paragraphs where none are named.
	 * @return array<string, mixed> The section, parsed.
	 */
	private static function designed( string $css, string ...$inner ): array {
		$inner = $inner ? $inner : [
			Blocks::paragraph( 'One', [ 'class' => 'pl-text' ] ),
			Blocks::paragraph( 'Two', [ 'class' => 'pl-text' ] ),
		];

		return parse_blocks( BlockSettings::apply( Blocks::group( Blocks::join( $inner ), [ 'class' => 'pl-section' ] ), $css ) )[0];
	}

	private static function button(): string {
		return '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/order">Order</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
	}

	public function test_a_selector_reaches_only_the_blocks_it_names(): void {
		$blocks = self::designed( '& .pl-text:nth-child(2){letter-spacing:2px;}& > .pl-text + .pl-text{text-transform:uppercase;}' )['innerBlocks'];

		$this->assertArrayNotHasKey( 'style', $blocks[0]['attrs'] );
		$this->assertSame( '2px', $blocks[1]['attrs']['style']['typography']['letterSpacing'] );
		$this->assertSame( 'uppercase', $blocks[1]['attrs']['style']['typography']['textTransform'] );
	}

	public function test_a_selector_of_many_sibling_steps_is_answered_at_once(): void {
		$many = array_fill( 0, 30, Blocks::paragraph( 'Line', [ 'class' => 'pl-text' ] ) );

		$section = self::designed( '& .pl-none' . str_repeat( '~*', 90 ) . '{letter-spacing:2px;}', ...$many );

		$this->assertCount( 30, $section['innerBlocks'] );
	}

	public function test_a_gradient_that_is_tiled_stays_in_the_blocks_css(): void {
		$tiled = self::designed( 'background:linear-gradient(90deg,red,blue);background-size:40px 40px;' );
		$plain = self::designed( 'background:linear-gradient(90deg,red,blue);' );

		$this->assertArrayNotHasKey( 'style', $tiled['attrs'] );
		$this->assertStringContainsString( 'linear-gradient', $plain['attrs']['style']['color']['gradient'] );
	}

	public function test_a_buttons_border_in_current_colour_follows_its_words(): void {
		$css = '& .wp-block-button__link{color:#ff0000;border:2px solid currentColor;}';

		$button = self::designed( $css, self::button() )['innerBlocks'][0]['innerBlocks'][0]['attrs'];

		$this->assertSame( '#ff0000', $button['style']['border']['color'] );
	}

	public function test_what_could_pull_or_paint_over_other_parts_stays_in_the_css(): void {
		$section = self::designed( '& .wp-block-button__link{margin-top:-99vh;margin-bottom:1rem;box-shadow:0 0 0 99vmax #000;}', self::button() );
		$button  = $section['innerBlocks'][0]['innerBlocks'][0]['attrs']['style'] ?? [];

		$this->assertArrayNotHasKey( 'shadow', $button );
		$this->assertArrayNotHasKey( 'top', $button['spacing']['margin'] ?? [] );

		$far = self::designed( '& .wp-block-button__link{box-shadow:0 0 0 99in #000;}', self::button() );

		$this->assertArrayNotHasKey( 'shadow', $far['innerBlocks'][0]['innerBlocks'][0]['attrs']['style'] ?? [] );

		$close = self::designed( '& .wp-block-button__link{box-shadow:4px 4px 0 #000;}', self::button() );

		$this->assertSame( '4px 4px 0 #000', $close['innerBlocks'][0]['innerBlocks'][0]['attrs']['style']['shadow'] );
	}

	public function test_a_picture_with_a_border_in_a_theme_colour_is_marked_as_the_editor_marks_it(): void {
		add_filter(
			'wp_theme_json_data_theme',
			static fn( \WP_Theme_JSON_Data $data ): \WP_Theme_JSON_Data => $data->update_with(
				[
					'version'  => 3,
					'settings' => [
						'color' => [
							'palette' => [
								[
									'slug'  => 'field',
									'name'  => 'Field',
									'color' => '#336633',
								],
							],
						],
					],
				]
			)
		);
		wp_clean_theme_json_cache();
		$id      = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$picture = [
			'id'  => $id,
			'url' => wp_get_attachment_url( $id ),
			'alt' => 'Field',
		];

		$markup = BlockSettings::apply(
			Blocks::group( Blocks::image( $picture, '', '' ), [ 'class' => 'pl-section' ] ),
			'& img{border-color:var(--wp--preset--color--field);}'
		);
		wp_clean_theme_json_cache();

		$this->assertMatchesRegularExpression( '/<figure class="[^"]*has-custom-border/', $markup );
	}

	public function test_what_is_for_an_open_answer_beats_the_setting(): void {
		$this->assertSame(
			'& p{color:#111;}& details[open] p{color:#f00!important;}',
			BlockSettings::over( '& p{color:#111;}& details[open] p{color:#f00;}', false )
		);
	}
}
