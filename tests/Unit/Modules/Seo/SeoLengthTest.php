<?php
/**
 * Tests that generated SEO titles and descriptions fit the search result limits.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Seo;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Seo\SeoModule;
use Plume\Tests\Helpers\WpdbStubFactory;

class SeoLengthTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional test stub.

		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Great Post';
		$post->post_excerpt = '';
		$post->post_content = 'Some content here.';

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = null ) {
				if ( 'plume_default_provider' === $key ) {
					return 'claude';
				}
				if ( 'plume_provider_settings' === $key ) {
					return [];
				}
				if ( 'plume_site_tier' === $key ) {
					return 'pro_byok';
				}
				return $default;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( 'pro_byok' );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );

		putenv( 'CLAUDE_API_KEY=sk-ant-test' );
	}

	protected function tearDown(): void {
		putenv( 'CLAUDE_API_KEY=' );
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional test stub.
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Run generate_for_post() against a model reply holding the given values.
	 *
	 * @param string $meta_title     Title the model returns.
	 * @param string $og_description Description the model returns.
	 * @return array<string,mixed>
	 */
	private function generate( string $meta_title, string $og_description = '' ): array {
		$seo_json = json_encode(
			[
				'meta_title'     => $meta_title,
				'og_description' => $og_description,
				'excerpt'        => '',
				'alt_text'       => '',
			]
		);
		Functions\when( 'wp_remote_post' )->justReturn(
			[
				'response' => [ 'code' => 200 ],
				'body'     => json_encode(
					[
						'content' => [ [ 'type' => 'text', 'text' => $seo_json ] ],
						'model'   => 'claude-sonnet-4-6',
						'usage'   => [ 'input_tokens' => 10, 'output_tokens' => 5 ],
					]
				),
			]
		);

		$result = SeoModule::generate_for_post( 1, 1 );
		$this->assertIsArray( $result );
		return $result;
	}

	public function test_long_title_is_cut_at_a_word_boundary(): void {
		$title = 'Ten practical ways to grow tomatoes on a small balcony in a cold climate';

		$this->assertSame( 'Ten practical ways to grow tomatoes on a small balcony in a', $this->generate( $title )['meta_title'] );
	}

	public function test_description_ends_at_a_sentence_past_half_the_limit(): void {
		$first       = 'Growing tomatoes on a balcony is easier than it looks when you pick the right compact variety and pot.';
		$description = $first . ' Here is how to water, feed and shelter them so that they ripen well before the first cold nights arrive.';

		$this->assertSame( $first, $this->generate( '', $description )['og_description'] );
	}

	public function test_description_ignores_a_sentence_end_before_half_the_limit(): void {
		$description = 'Grow your own! Tomatoes on a balcony are easier than they look when you pick a compact variety, use a deep pot, water them evenly and shelter the young plants from wind and cold nights in spring';

		$this->assertSame(
			'Grow your own! Tomatoes on a balcony are easier than they look when you pick a compact variety, use a deep pot, water them evenly and shelter the young plants',
			$this->generate( '', $description )['og_description']
		);
	}

	public function test_text_at_exactly_the_limit_is_unchanged(): void {
		$title       = str_repeat( 'a', 29 ) . ' ' . str_repeat( 'b', 29 ) . ',';
		$description = str_repeat( 'c', 159 ) . '-';

		$result = $this->generate( $title, $description );

		$this->assertSame( $title, $result['meta_title'] );
		$this->assertSame( $description, $result['og_description'] );
	}

	public function test_multibyte_text_is_counted_in_characters(): void {
		$title = str_repeat( 'é', 60 );

		$this->assertSame( $title, $this->generate( $title )['meta_title'] );
		$this->assertSame( $title, $this->generate( $title . 'é' )['meta_title'] );
	}

	public function test_text_without_spaces_is_cut_at_the_limit(): void {
		$result = $this->generate( str_repeat( 'a', 90 ), str_repeat( 'b', 200 ) );

		$this->assertSame( str_repeat( 'a', 60 ), $result['meta_title'] );
		$this->assertSame( str_repeat( 'b', 160 ), $result['og_description'] );
	}

	public function test_trimming_a_dash_keeps_a_cyrillic_word_whole(): void {
		// The cut falls straight after the dash, which follows a word ending in "р".
		$kept = str_repeat( 'а', 54 ) . ' сыр';

		$fitted = $this->generate( $kept . ' — и ещё немного текста' )['meta_title'];

		$this->assertSame( $kept, $fitted );
		$this->assertTrue( mb_check_encoding( $fitted, 'UTF-8' ) );
	}

	public function test_one_early_space_does_not_reduce_the_text_to_its_first_word(): void {
		$title = 'Guide ' . str_repeat( 'a', 90 );

		$this->assertSame( mb_substr( $title, 0, 60 ), $this->generate( $title )['meta_title'] );
	}

	/**
	 * @dataProvider provide_full_stops_that_end_no_sentence
	 *
	 * @param string $title    Title the model returns.
	 * @param string $expected Title after fitting.
	 */
	public function test_full_stop_that_ends_no_sentence_is_not_cut_at( string $title, string $expected ): void {
		$this->assertSame( $expected, $this->generate( $title )['meta_title'] );
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function provide_full_stops_that_end_no_sentence(): array {
		return [
			'version number at the cut' => [
				'Everything that site owners should know about Plume version 2.5 today',
				'Everything that site owners should know about Plume version',
			],
			'domain at the cut'         => [
				'A closer and more careful look at what is new over at example.com today',
				'A closer and more careful look at what is new over at',
			],
			'abbreviation'              => [
				"Everything you need to know about St. Patrick's Day in Dublin this year",
				"Everything you need to know about St. Patrick's Day in",
			],
			'German ordinal'            => [
				'Die schönsten Weihnachtsmärkte öffnen am 24. Dezember wieder ihre Tore',
				'Die schönsten Weihnachtsmärkte öffnen am 24. Dezember wieder',
			],
		];
	}

	public function test_leading_dash_never_leaves_an_empty_string(): void {
		$title = '- ' . str_repeat( 'a', 90 );

		$this->assertSame( mb_substr( $title, 0, 60 ), $this->generate( $title )['meta_title'] );
	}

	public function test_a_separator_left_at_the_end_of_a_cut_title_is_dropped(): void {
		$title = 'Growing tomatoes on a small balcony in a cold climate | The Garden Diary';

		$this->assertSame( 'Growing tomatoes on a small balcony in a cold climate | The', $this->generate( $title )['meta_title'] );
		$this->assertSame( str_repeat( 'a', 56 ), $this->generate( str_repeat( 'a', 56 ) . ' | (and much more besides)' )['meta_title'] );

		// The cut falls in the word after the separator, so the separator is left at the end.
		$description = str_repeat( 'a', 156 ) . ' | andmuchmore';
		$this->assertSame( str_repeat( 'a', 156 ), $this->generate( '', $description )['og_description'] );
	}
}
