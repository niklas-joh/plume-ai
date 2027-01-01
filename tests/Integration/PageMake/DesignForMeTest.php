<?php
/**
 * "Design it for me": the AI styles a written page, and the page keeps the styling on its blocks.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\DB\Schema;
use Plume\PageMake\PageBuilder;
use Plume\PageMake\PageDesigner;
use Plume\PageMake\PageList;
use Plume\PageMake\PageLooks;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageRedesign;
use Plume\PageMake\PageSource;
use Plume\PageMake\PageTools;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Designing is asked for by the person, costs what it says, and only ever styles the page.
 */
class DesignForMeTest extends IntegrationTestCase {

	/**
	 * Answers the fake service gives, in order.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $replies = [];

	/**
	 * Requests the fake service was sent.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $calls = [];

	/**
	 * What happens while the fake service is thinking.
	 *
	 * @var (\Closure(): void)|null
	 */
	private ?\Closure $meanwhile = null;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		Schema::create_tables();
	}

	public function setUp(): void {
		parent::setUp();
		if ( ! is_wp_version_compatible( '7.0' ) ) {
			$this->markTestSkipped( 'Blocks hold their own CSS from WordPress 7.0.' );
		}
		wp_set_current_user( self::$editor_user_id );
		$this->replies = [];
		$this->calls     = [];
		$this->meanwhile = null;
		add_filter( 'pre_http_request', [ $this, 'service' ], 10, 3 );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'service' ], 10 );
		parent::tearDown();
	}

	/**
	 * The managed service, answering from $replies.
	 *
	 * @param mixed                $preempt Unused.
	 * @param array<string, mixed> $args    Request arguments.
	 * @param string               $url     Address.
	 * @return array<string, mixed>
	 */
	public function service( $preempt, array $args, string $url ): array {
		$body = [];
		if ( str_ends_with( $url, '/v1/chat' ) ) {
			$this->calls[] = (array) json_decode( (string) $args['body'], true );
			$body          = array_shift( $this->replies ) ?? [ 'content' => 'Nothing to say.' ];
			null === $this->meanwhile || ( $this->meanwhile )();
		}

		return [
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode( $body ),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
		];
	}

	/**
	 * An answer that gives a design.
	 *
	 * @param array<string, mixed> $design Arguments of design_page.
	 * @return array<string, mixed>
	 */
	private static function design( array $design ): array {
		return [
			'tool_calls'      => [
				[
					'id'        => 'call_design',
					'name'      => 'design_page',
					'arguments' => $design,
				],
			],
			'credits_charged' => 9,
		];
	}

	/**
	 * A design whose styling is all allowed.
	 *
	 * @return array<string, mixed>
	 */
	private static function good(): array {
		return self::design(
			[
				'every'    => [ 'all' => '& .pl-title{letter-spacing:-0.02em}' ],
				'sections' => [
					[
						'all'    => 'padding:6rem 1rem',
						'mobile' => 'padding:2rem 1rem',
					],
					[ 'all' => '& .pl-text{color:#bada55}& .pl-text{max-width:30rem}' ],
				],
			]
		);
	}

	/**
	 * Keep a two section page as the chat tool does.
	 *
	 * @return string List ID.
	 */
	private function planned(): string {
		$result = ( new PageTools() )->plan(
			[
				'title'    => 'Opening hours',
				'analysis' => 'A page.',
				'sections' => [
					[
						'type'  => 'hero',
						'tone'  => 'plain',
						'title' => 'Come and see us',
						'text'  => 'We are open every weekday.',
					],
					[
						'type'  => 'text',
						'tone'  => 'soft',
						'title' => 'What to expect',
						'text'  => 'A warm welcome.',
					],
				],
				'to_check' => [],
			],
			get_current_user_id()
		);

		return $result['id'];
	}

	public function test_the_look_that_suits_the_business_is_marked_on_the_card(): void {
		$rules = ( new PageTools() )->plan( [], get_current_user_id() )['rules'];
		$this->assertStringContainsString( 'painted (bakeries, crafts, florists)', $rules );

		$this->assertSame( 'painted', $this->marked( 'painted' ) );
		// The theme's own look is no suggestion, and neither is a name Plume does not know.
		$this->assertSame( '', $this->marked( 'theme' ) );
		$this->assertSame( '', $this->marked( 'gothic' ) );
		$this->assertSame( '', $this->marked( [ 'painted' ] ) );
	}

	public function test_no_look_is_suggested_where_design_it_for_me_is_off(): void {
		add_filter( 'plume_page_design_enabled', '__return_false' );

		$rules = ( new PageTools() )->plan( [], get_current_user_id() )['rules'];

		$this->assertStringNotContainsString( 'suggested_feel', $rules );
	}

	/**
	 * The look a card marks, for a page written with this one named as suiting the business.
	 *
	 * @param mixed $named What the AI sent.
	 * @return string
	 */
	private function marked( mixed $named ): string {
		$id = ( new PageTools() )->plan(
			[
				'title'          => 'Our bakery',
				'sections'       => [
					[
						'type'  => 'text',
						'tone'  => 'plain',
						'title' => 'Bread',
						'text'  => 'Every morning.',
					],
				],
				'suggested_feel' => $named,
			],
			get_current_user_id()
		)['id'];

		return $this->rest_do( 'GET', "/plume/v1/pages/{$id}" )->get_data()['design_for_me']['suggested'];
	}

	/**
	 * Ask for a design.
	 *
	 * @param string $id   List ID.
	 * @param bool   $keep Whether the theme's colours stay.
	 * @return \WP_REST_Response
	 */
	private function ask( string $id, bool $keep = true ): \WP_REST_Response {
		return $this->rest_do(
			'POST',
			"/plume/v1/pages/{$id}/design",
			[
				'style'        => PageDesigner::SURPRISE,
				'keep_colours' => $keep,
			]
		);
	}

	public function test_a_written_page_is_styled_and_made_with_its_styling_on_its_blocks(): void {
		$id            = $this->planned();
		$this->replies = [ self::good() ];

		$response = $this->ask( $id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( PageDesigner::LOOK, $response->get_data()['look'] );
		$this->assertSame( 9, $response->get_data()['credits'] );
		$this->assertStringContainsString( 'max-width:30rem', $response->get_data()['preview'] );
		$this->assertStringNotContainsString( 'bada55', $response->get_data()['preview'] );
		$this->assertArrayNotHasKey( 'palette', $this->calls[0]['tools'][0]['input_schema']['properties'] ?? $this->calls[0]['tools'][0]['parameters']['properties'] );

		( new PageMaker() )->make( $id, self::$editor_user_id );
		$post_id = (int) PageList::get( $id )['post_id'];
		$blocks  = array_values( array_filter( parse_blocks( get_post( $post_id )->post_content ), static fn( array $block ): bool => null !== $block['blockName'] ) );
		$this->assertCount( 2, $blocks );
		$first = $blocks[0]['attrs']['style'];
		$this->assertStringContainsString( 'letter-spacing:-0.02em', $first['css'] );
		// WordPress draws a phone's styling of its own from 7.2.
		if ( is_wp_version_compatible( '7.2' ) ) {
			$this->assertStringContainsString( 'padding:2rem 1rem', $first['@mobile']['css'] );
		} else {
			$this->assertArrayNotHasKey( '@mobile', $first );
		}
		// Without its own layout box, a margin inside a section can move the one above.
		$this->assertStringContainsString( 'contain:layout!important', $first['css'] );
		// WordPress reads what follows a rule as part of it, so the section's own come first.
		$this->assertLessThan( strpos( $first['css'], '&' ), strpos( $first['css'], 'padding:6rem 1rem' ) );
		$this->assertNull( PageSource::of( $post_id ) );
	}

	public function test_the_ai_is_told_what_the_business_does(): void {
		update_option( 'blogdescription', 'Bread and cakes on Mill Lane' );
		$this->replies = [ self::good() ];

		$this->ask( $this->planned() );

		$sent = (string) wp_json_encode( $this->calls[0]['messages'] );
		$this->assertStringContainsString( 'Bread and cakes on Mill Lane', $sent );
		$this->assertStringContainsString( 'We are open every weekday.', $sent );
	}

	/**
	 * What the AI was sent for the last design, and the properties it was asked to answer with.
	 *
	 * @return array{0: string, 1: string[]}
	 */
	private function sent(): array {
		$tool = $this->calls[0]['tools'][0];

		return [ (string) wp_json_encode( $this->calls[0]['messages'] ), array_keys( ( $tool['input_schema'] ?? $tool['parameters'] )['properties'] ) ];
	}

	public function test_a_layout_and_a_look_are_asked_for_together_and_kept(): void {
		$id            = $this->planned();
		$this->replies = [ self::good() ];

		$this->rest_do(
			'POST',
			"/plume/v1/pages/{$id}/design",
			[
				'style'        => 'mosaic',
				'feel'         => 'playful',
				'keep_colours' => false,
			]
		);

		[ $message, $asked ] = $this->sent();
		$this->assertStringContainsString( 'Layout. Mosaic:', $message );
		$this->assertStringContainsString( 'Look. Playful:', $message );
		// The look draws the tiles, so the layout's own way of drawing them is not sent.
		$this->assertStringNotContainsString( 'rounded 12px to 24px', $message );
		$this->assertContains( 'palette', $asked );
		$this->assertSame( 'playful', PageList::get( $id )['design']['feel'] );
		$this->assertSame( 'mosaic', PageList::get( $id )['design']['style'] );
	}

	public function test_the_themes_look_asks_for_the_layout_drawn_its_own_way(): void {
		$id            = $this->planned();
		$this->replies = [ self::good() ];

		$this->rest_do( 'POST', "/plume/v1/pages/{$id}/design", [ 'style' => 'mosaic' ] );

		[ $message ] = $this->sent();
		$this->assertStringContainsString( 'Style. Mosaic:', $message );
		$this->assertStringContainsString( 'rounded 12px to 24px', $message );
		$this->assertStringNotContainsString( 'Look.', $message );
		$this->assertSame( 'theme', PageList::get( $id )['design']['feel'] );
	}

	public function test_a_look_that_does_not_exist_is_refused_before_any_credit(): void {
		$id = $this->planned();

		$response = $this->rest_do(
			'POST',
			"/plume/v1/pages/{$id}/design",
			[
				'style' => 'mosaic',
				'feel'  => 'neon',
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( [], $this->calls );
	}

	public function test_a_look_asked_for_as_an_ability_brings_its_own_colours(): void {
		$id            = $this->planned();
		$this->replies = [ self::good() ];

		PageDesigner::call(
			[
				'page' => $id,
				'feel' => 'solid',
			],
			self::$editor_user_id
		);

		[ $message, $asked ] = $this->sent();
		$this->assertStringContainsString( 'Look. Solid:', $message );
		$this->assertContains( 'palette', $asked );
	}

	public function test_a_designs_values_show_in_the_editors_own_boxes_without_losing_a_colour(): void {
		$id            = $this->planned();
		$this->replies = [
			self::design(
				[
					'every'    => [ 'all' => '' ],
					'sections' => [
						[ 'all' => 'padding:6rem 1rem;background-image:linear-gradient(90deg,transparent,white)' ],
						[ 'all' => '' ],
					],
				]
			),
		];
		$this->ask( $id );
		( new PageMaker() )->make( $id, self::$editor_user_id );

		$post  = get_post( (int) PageList::get( $id )['post_id'] );
		$style = parse_blocks( $post->post_content )[0]['attrs']['style'];

		$this->assertSame( '6rem', $style['spacing']['padding']['top'] );
		// The section has a background colour, so the gradient stays where it lies over it.
		$this->assertArrayNotHasKey( 'gradient', $style['color'] ?? [] );
		$this->assertStringContainsString( 'linear-gradient', $style['css'] );
	}

	public function test_centred_buttons_are_set_with_the_blocks_own_alignment(): void {
		$design = self::design(
			[
				'every'    => [ 'all' => '& .wp-block-buttons{justify-content:center}' ],
				'sections' => [ [ 'all' => '' ], [ 'all' => '' ] ],
			]
		);

		preg_match( '/<!-- wp:buttons (\{.*?\}) -->/', $this->designed_order_page( $design ), $block );

		$this->assertSame( 'center', json_decode( $block[1] ?? '{}', true )['layout']['justifyContent'] ?? '' );
	}

	public function test_styling_stays_with_its_section_when_one_above_is_left_out(): void {
		$id            = $this->planned();
		$this->replies = [ self::good() ];
		$this->ask( $id );
		$list = PageList::get( $id );

		$content = PageBuilder::draw( [ $list['sections'][1] ], PageLooks::settings( PageDesigner::LOOK ), true, PageDesigner::of( $list ) );

		$this->assertStringContainsString( 'max-width:30rem', $content );
		$this->assertStringNotContainsString( 'padding:6rem 1rem', $content );
	}

	public function test_what_the_editor_can_change_is_set_the_way_the_editor_sets_it(): void {
		// A classic theme, so that the accent button has to state its colours.
		add_filter( 'pre_option_stylesheet', static fn(): string => 'twentytwentyone' );
		add_filter( 'pre_option_template', static fn(): string => 'twentytwentyone' );
		$content = $this->designed_order_page();

		// The cards are a row, so the editor's block spacing is the space between them.
		$this->assertMatchesRegularExpression( '/"className":"pl-items","layout":\{"type":"flex","flexWrap":"wrap"/', $content );
		// A classic theme may paint every button in its brand colour, so on that colour the button states its own.
		$this->assertMatchesRegularExpression( '/<!-- wp:button \{[^\n]*(backgroundColor|"background")/', $content );
	}

	public function test_a_designed_button_on_the_accent_colour_takes_the_sections_colours_the_other_way_round(): void {
		$theme = get_stylesheet();
		switch_theme( 'twentytwentyfive' );
		$content = $this->designed_order_page();
		switch_theme( $theme );

		$blocks  = array_values( array_filter( parse_blocks( $content ), static fn( array $block ): bool => null !== $block['blockName'] ) );
		$section = $blocks[1]['attrs']['style']['color'];
		preg_match( '/<!-- wp:button (\{.*?\}) -->/', $content, $found );
		$button = json_decode( $found[1] ?? '{}', true )['style']['color'] ?? [];

		$this->assertSame( $section['text'], $button['background'] );
		$this->assertSame( $section['background'], $button['text'] );
	}

	/**
	 * A page of cards and an accent section with a button, designed and saved.
	 */
	private function designed_order_page( ?array $design = null ): string {
		$id = ( new PageTools() )->plan(
			[
				'title'    => 'What we make',
				'analysis' => 'A page.',
				'sections' => [
					[
						'type'  => 'cards',
						'tone'  => 'plain',
						'title' => 'What we make',
						'items' => [
							[
								'title' => 'Bread',
								'text'  => 'Every morning.',
							],
							[
								'title' => 'Cakes',
								'text'  => 'To order.',
							],
						],
					],
					[
						'type'    => 'call_to_action',
						'tone'    => 'accent',
						'title'   => 'Order a cake',
						'buttons' => [
							[
								'label' => 'Order',
								'link'  => '/order',
							],
						],
					],
				],
				'to_check' => [],
			],
			get_current_user_id()
		)['id'];
		$this->replies = [ $design ?? self::good() ];
		$this->ask( $id );
		( new PageMaker() )->make( $id, self::$editor_user_id );

		return get_post( (int) PageList::get( $id )['post_id'] )->post_content;
	}

	public function test_a_page_already_made_and_untouched_is_redrawn_in_the_design(): void {
		$id = $this->planned();
		( new PageMaker() )->make( $id, self::$editor_user_id );
		$post_id       = (int) PageList::get( $id )['post_id'];
		$this->replies = [ self::good() ];

		$response = $this->ask( $id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'max-width:30rem', get_post( $post_id )->post_content );
		// The editor offers no ready-made design for a page in its own one.
		$this->assertNull( PageRedesign::editor_data( $post_id ) );
	}

	public function test_a_page_made_while_it_was_being_designed_gets_the_design(): void {
		$id              = $this->planned();
		$this->replies   = [ self::good() ];
		$this->meanwhile = static function () use ( $id ): void {
			( new PageMaker() )->make( $id, self::$editor_user_id );
		};

		$response = $this->ask( $id );

		$this->assertSame( 200, $response->get_status() );
		$list = PageList::get( $id );
		$this->assertTrue( $list['made'] );
		$this->assertStringContainsString( 'max-width:30rem', get_post( (int) $list['post_id'] )->post_content );
	}

	public function test_colours_of_its_own_are_kept_only_where_words_can_be_read(): void {
		$id            = $this->planned();
		$this->replies = [
			self::design(
				[
					'palette'  => [
						'page' => [
							'bg'  => '#FDF6EC',
							'ink' => '#231a12',
						],
						'soft' => [
							'bg'  => '#eeeeee',
							'ink' => '#dddddd',
						],
					],
					'every'    => [ 'all' => 'letter-spacing:0' ],
					'sections' => [],
				]
			),
		];

		$this->assertSame( 200, $this->ask( $id, false )->get_status() );

		$palette = PageList::get( $id )['design']['palette'];
		$this->assertSame(
			[
				'bg'   => '#fdf6ec',
				'text' => '#231a12',
			],
			$palette['plain']
		);
		$this->assertNotSame( '#eeeeee', $palette['soft']['bg'] );
	}

	public function test_all_readable_colours_of_its_own_are_stored_for_every_tone(): void {
		$id            = $this->planned();
		$this->replies = [
			self::design(
				[
					'palette'  => [
						'page'  => [ 'bg' => '#FFFFFF', 'ink' => '#000000' ],
						'soft'  => [ 'bg' => '#F5F5F5', 'ink' => '#111111' ],
						'deep'  => [ 'bg' => '#1A1A2E', 'ink' => '#E0E0E0' ],
						'brand' => [ 'bg' => '#0A3D62', 'ink' => '#FFFFFF' ],
					],
					'every'    => [ 'all' => 'letter-spacing:0' ],
					'sections' => [],
				]
			),
		];

		$response = $this->ask( $id, false );
		$this->assertSame( 200, $response->get_status() );

		$palette = PageList::get( $id )['design']['palette'];
		$this->assertSame( [ 'bg' => '#ffffff', 'text' => '#000000' ], $palette['plain'] );
		$this->assertSame( [ 'bg' => '#f5f5f5', 'text' => '#111111' ], $palette['soft'] );
		$this->assertSame( [ 'bg' => '#1a1a2e', 'text' => '#e0e0e0' ], $palette['strong'] );
		$this->assertSame( [ 'bg' => '#0a3d62', 'text' => '#ffffff' ], $palette['accent'] );
		$this->assertStringContainsString( '--pl-page:#ffffff', $response->get_data()['preview'] );
	}

	public function test_styling_that_is_all_refused_is_asked_for_again_and_then_given_up(): void {
		$id            = $this->planned();
		$bad           = self::design(
			[
				'every'    => [ 'all' => 'color:red' ],
				'sections' => [],
			]
		);
		$this->replies = [ $bad, $bad ];
		$before        = PageList::get( $id );

		$response = $this->ask( $id );

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 18, $response->get_data()['data']['credits'] );
		$this->assertSame( $before, PageList::get( $id ) );
	}

	public function test_a_design_cut_off_at_the_length_limit_leaves_the_page_as_it_was(): void {
		$id            = $this->planned();
		$this->replies = [ self::good() + [ 'stop_reason' => 'max_tokens' ] ];
		$before        = PageList::get( $id );

		$response = $this->ask( $id );

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'plume_page_cut_off', $response->get_data()['code'] );
		$this->assertSame( 'The design could not be finished. Please try again.', $response->get_data()['message'] );
		$this->assertSame( 9, $response->get_data()['data']['credits'] );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( $before, PageList::get( $id ) );
	}

	public function test_nobody_is_offered_a_design_their_site_would_not_keep(): void {
		$id = $this->planned();
		add_filter( 'plume_page_design_enabled', '__return_false' );

		$this->assertSame( 403, $this->ask( $id )->get_status() );
		$this->assertSame( [], $this->calls );
		$this->assertArrayNotHasKey( 'design_for_me', $this->rest_do( 'GET', "/plume/v1/pages/{$id}" )->get_data() );
	}

	public function test_nobody_can_design_another_persons_page(): void {
		$id = $this->planned();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame( 404, $this->ask( $id )->get_status() );
		$this->assertSame( [], $this->calls );
	}

	public function test_designing_a_page_is_an_ability_kept_to_those_who_may_make_pages(): void {
		$ability = wp_get_ability( 'plume/design-kept-page' );
		$this->assertNotNull( $ability );
		$this->assertFalse( $ability->get_meta()['show_in_rest'] );

		wp_set_current_user( self::$subscriber_user_id );
		$this->assertNotTrue( $ability->check_permissions( [ 'page' => 'x' ] ) );
	}
}
