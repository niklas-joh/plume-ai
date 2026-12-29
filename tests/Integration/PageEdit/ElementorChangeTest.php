<?php
/**
 * What a proposed change to an Elementor page comes to, and where a kept one stands.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\EditCard;
use Plume\PageEdit\ElementorChange;
use Plume\PageEdit\ElementorFields;
use Plume\PageEdit\ElementorPage;
use Plume\PageEdit\KeptChange;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * @group integration
 */
class ElementorChangeTest extends IntegrationTestCase {

	private const ELEMENTS = [
		[
			'id'         => 'h',
			'elType'     => 'widget',
			'widgetType' => 'heading',
			'settings'   => [ 'title' => 'Write to shop@elsewhere.test' ],
		],
		[
			'id'         => 'b',
			'elType'     => 'widget',
			'widgetType' => 'button',
			'settings'   => [
				'text' => 'Order',
				'link' => [ 'url' => 'https://orders.test/' ],
			],
		],
	];

	private int $page;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->page = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_post_meta( $this->page, '_elementor_data', wp_slash( (string) wp_json_encode( self::ELEMENTS ) ) );
	}

	/**
	 * What checking one change to the button's link gives.
	 *
	 * @param string $url     New address.
	 * @param string $request What the person asked.
	 */
	private function link_to( string $url, string $request = 'Change the button' ): array {
		$result = ElementorChange::checked(
			[
				'changes' => [
					[
						'part'  => 1,
						'field' => 'link',
						'value' => $url,
					],
				],
			],
			ElementorFields::parts( self::ELEMENTS ),
			self::ELEMENTS,
			$request
		);

		return $result['lines'];
	}

	public function test_an_address_nobody_gave_starts_switched_off(): void {
		$this->assertTrue( $this->link_to( 'https://unknown.test/' )[0]['off'] );
		// Written in the page's words is not the same as linked from it.
		$this->assertTrue( $this->link_to( 'mailto:shop@elsewhere.test' )[0]['off'] );
		$this->assertFalse( $this->link_to( '/contact/' )[0]['off'] );
		$this->assertFalse( $this->link_to( 'https://unknown.test/', 'Link to https://unknown.test/' )[0]['off'] );
		$this->assertSame( [], $this->link_to( 'https://orders.test/' ), 'A value that does not change is no line.' );
	}

	public function test_a_part_or_field_that_was_not_offered_is_refused(): void {
		$result = ElementorChange::checked(
			[
				'changes' => [
					[
						'part'  => 0,
						'field' => 'size',
						'value' => 'xl',
					],
				],
			],
			ElementorFields::parts( self::ELEMENTS ),
			self::ELEMENTS,
			'Bigger'
		);

		$this->assertSame( 'plume_page_bad_change', $result->get_error_code() );
	}

	/**
	 * A first change, then a second asked for while it waits.
	 *
	 * @param array $input   What the model gives the second time.
	 * @param array $waiting Lines of the first.
	 */
	private function then( array $input, array $waiting ): array|\WP_Error {
		return ElementorChange::checked( $input, ElementorFields::parts( self::ELEMENTS ), self::ELEMENTS, 'And the heading', $waiting );
	}

	public function test_a_second_change_holds_what_still_waits_and_keeps_what_was_ticked(): void {
		$link  = [
			'part'  => 1,
			'field' => 'link',
			'value' => 'https://unknown.test/',
		];
		$title = [
			'part'  => 0,
			'field' => 'title',
			'value' => 'Say hello',
		];
		$first = $this->link_to( 'https://unknown.test/' );
		// An address nobody typed, which the person has ticked since.
		$first[0]['off'] = false;

		$without = $this->then( [ 'changes' => [ $title ] ], $first );
		$both    = $this->then( [ 'changes' => [ $link, $title ] ], $first );

		$this->assertSame( 'plume_page_bad_change', $without->get_error_code() );
		$this->assertStringContainsString( 'leaves out waiting change 0', $without->get_error_message() );
		$this->assertSame( [ false, false ], array_column( $both['lines'], 'off' ) );
		$this->assertTrue( $both['replaces'] );
	}

	public function test_a_line_nobody_has_ticked_yet_is_carried_and_stays_off(): void {
		$link  = [
			'part'  => 1,
			'field' => 'link',
			'value' => 'https://unknown.test/',
		];
		$title = [
			'part'  => 0,
			'field' => 'title',
			'value' => 'Say hello',
		];
		$first = $this->link_to( 'https://unknown.test/' );

		$both = $this->then( [ 'changes' => [ $link, $title ] ], $first );

		$this->assertSame( [ true, false ], array_column( $both['lines'], 'off' ) );
		$this->assertSame( [ true, false ], array_column( $both['lines'], 'unasked' ) );
	}

	public function test_a_waiting_change_is_dropped_only_when_taken_back(): void {
		$first = $this->link_to( '/contact/' );

		$question = $this->then( [ 'answer' => 'It goes to the order page.' ], $first );
		$dropped  = $this->then( [ 'take_back' => [ 0 ] ], $first );

		$this->assertFalse( $question['replaces'] );
		$this->assertTrue( $dropped['replaces'] );
		$this->assertSame( [], $dropped['lines'] );
	}

	public function test_a_link_reads_as_a_page_only_when_it_goes_to_this_site(): void {
		$about = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'About us',
			]
		);
		$line  = static fn( string $url ): array => [
			'id'      => 'b',
			'field'   => 'link',
			'label'   => 'Button',
			'after'   => '',
			'added'   => [ $url ],
			'removed' => [],
			'off'     => false,
		];
		$shown = ElementorChange::preview(
			[
				'answer' => '',
				'lines'  => [
					$line( "/?page_id={$about}" ),
					$line( "mailto:a@b.test?page_id={$about}" ),
					$line( "https://elsewhere.test/?page_id={$about}" ),
				],
			]
		);

		$this->assertSame(
			[ 'About us', "mailto:a@b.test?page_id={$about}", "https://elsewhere.test/?page_id={$about}" ],
			array_column( $shown['lines'], 'opens' )
		);
	}

	public function test_a_change_waits_only_while_the_page_is_as_it_was_prepared_on(): void {
		$change = KeptChange::keep(
			get_current_user_id(),
			$this->page,
			[
				'fingerprint' => ElementorPage::fingerprint( $this->page ),
				'lines'       => [ [ 'part' => 0 ] ],
				'answer'      => '',
			]
		);
		$chat   = [
			[
				'meta' => wp_json_encode(
					[
						EditCard::META_KEY => [
							'id'     => $this->page,
							'change' => $change,
						],
					]
				),
			],
		];

		$this->assertSame( 'waiting', ElementorChange::state( get_post( $this->page ), $change )['state'] );
		$this->assertSame( [ $this->page ], EditCard::waiting_pages( $chat ) );

		// A page in the bin cannot take the change, though its data is unchanged.
		wp_trash_post( $this->page );
		$this->assertSame( [], EditCard::waiting_pages( $chat ) );
		wp_untrash_post( $this->page );

		update_post_meta( $this->page, '_elementor_data', wp_slash( '[]' ) );

		$this->assertSame( 'gone', ElementorChange::state( get_post( $this->page ), $change )['state'] );
		$this->assertSame( [], EditCard::waiting_pages( $chat ) );
	}

	public function test_an_address_counts_as_given_only_when_typed_whole(): void {
		$request = 'Link the button to https://flourmill.test/shop, please.';

		$this->assertFalse( $this->link_to( 'https://flourmill.test/shop', $request )[0]['off'] );
		$this->assertTrue( $this->link_to( 'https://flourmill.te', $request )[0]['off'] );
	}

	public function test_only_an_elementor_page_is_opened_after_a_picture_look_up(): void {
		$designed = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph --></div><!-- /wp:column --></div><!-- /wp:columns -->',
			]
		);
		$post     = self::factory()->post->create();
		$tools    = new ToolExecutor( new ToolRegistry() );

		// A designed block page keeps the guard as it was.
		$this->assertFalse( $tools->opens_page( [ 'post_id' => $designed ], get_current_user_id() ) );
		$this->assertFalse( $tools->opens_page( [ 'post_id' => $post ], get_current_user_id() ) );
		$this->assertFalse( $tools->opens_page( [], get_current_user_id() ) );
	}
}
