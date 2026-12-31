<?php
/**
 * Integration tests: each page of a new site is written, and paid for, once.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Core\Access;
use Plume\Extension\Pages;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\SiteSetup\Drafts;
use Plume\Pro\SiteSetup\PageWriter;
use Plume\Pro\SiteSetup\SetupState;
use Plume\Pro\SiteSetup\SetupStore;
use Plume\Pro\SiteSetup\SiteSetup;
use Plume\Pro\Tests\Integration\Pages\LicenceStandIn;

/**
 * With the real free plugin, Action Scheduler and lock.
 *
 * @group integration
 */
class PageWriterTest extends SetupTestCase {

	/**
	 * Pending actions that would carry on writing.
	 */
	private static function booked(): int {
		return count(
			as_get_scheduled_actions(
				[
					'hook'   => PageWriter::HOOK,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				],
				'ids'
			)
		);
	}

	private static function page( string $name ): array {
		return SetupStore::read()['pages'][ $name ];
	}

	public function tear_down(): void {
		self::licence( null );
		remove_all_filters( 'plume_pro_page_layouts_enabled' );
		parent::tear_down();
	}

	/**
	 * The licence the extra layouts ask for. null takes the stand-in away.
	 */
	private static function licence( ?bool $paying ): void {
		$sdk = null;
		if ( null !== $paying ) {
			$sdk         = ( new \ReflectionClass( LicenceStandIn::class ) )->newInstanceWithoutConstructor();
			$sdk->paying = $paying;
		}
		( new \ReflectionProperty( Freemius::class, 'instance' ) )->setValue( null, $sdk );
	}

	private static function content( string $name ): string {
		return get_post( self::page( $name )['post_id'] )->post_content;
	}

	public function test_a_written_page_keeps_the_layout_pro_chose_for_it(): void {
		$setup         = $this->stored();
		$quotes        = self::reply(
			'plan_page',
			[
				'sections' => [
					[
						'type'  => 'quotes',
						'tone'  => 'plain',
						'title' => 'What our lead baker hears',
						'items' => array_fill(
							0,
							3,
							[
								'title' => 'Ann',
								'text'  => 'Good bread.',
							]
						),
					],
				],
				'to_check' => [],
			],
			6
		);
		$this->replies = [ $quotes, $quotes, $quotes ];
		self::licence( true );
		PageWriter::write( $setup['id'], 'p1' );
		add_filter( 'plume_pro_page_layouts_enabled', '__return_false' );
		PageWriter::write( $setup['id'], 'p2' );
		remove_all_filters( 'plume_pro_page_layouts_enabled' );
		self::licence( false );
		PageWriter::write( $setup['id'], 'p3' );

		$this->assertSame( 'quotes-lead', self::page( 'p1' )['sections'][0]['variant'] );
		$this->assertArrayNotHasKey( 'variant', self::page( 'p2' )['sections'][0], 'Switched off.' );
		$this->assertArrayNotHasKey( 'variant', self::page( 'p3' )['sections'][0], 'No licence.' );
		$written = PageWriter::brief( SetupStore::read(), 'p2' )['data']['already_written'];
		$this->assertStringNotContainsString( 'quotes-lead', $written );

		$filled = 0;
		$gap    = [
			'label' => 'Town',
			'text'  => 'lead',
		];
		$typed  = PageWriter::filled( [ 'to_check' => [ $gap ] ] + self::page( 'p1' ), 'Town', 'Ely', $filled );
		$this->assertSame( 'What our Ely baker hears', $typed['sections'][0]['title'] );
		$this->assertSame( 'quotes-lead', $typed['sections'][0]['variant'] );

		foreach ( [ 'clear', 'mosaic' ] as $design ) {
			SetupStore::save(
				[
					'design' => $design,
					'step'   => 'pages',
				] + SetupStore::read()
			);
			Drafts::make( (int) SetupStore::read()['version'] );

			$this->assertNotSame( self::content( 'p2' ), self::content( 'p1' ), "Drawn in the layout: {$design}." );
			$this->assertSame( self::content( 'p2' ), self::content( 'p3' ) );
		}
	}

	public function test_a_page_is_written_once_and_again_only_on_request(): void {
		$setup = $this->stored();

		PageWriter::write( $setup['id'], 'p1' );
		PageWriter::write( $setup['id'], 'p1' );

		$this->assertCount( 1, $this->calls );
		$this->assertSame( 'written', self::page( 'p1' )['state'] );
		$this->assertSame( 'We bake every morning.', self::page( 'p1' )['sections'][0]['text'] );
		$this->assertSame( 0, SetupStore::read()['version'], 'A stored page blocks no button.' );

		PageWriter::write( $setup['id'], 'p1', true );

		$this->assertCount( 2, $this->calls );
		$this->assertSame( 12, self::page( 'p1' )['credits'] );
		$this->assertSame( 12, SetupStore::read()['spent'] );
	}

	public function test_the_writer_is_told_the_other_pages_and_only_what_was_typed_is_known(): void {
		$setup = $this->stored(
			[
				'answers' => [
					'first_step' => [
						'value' => 'call',
						'typed' => false,
					],
					'reach'      => [
						'value' => [ 'phone' => '020 7946 0018' ],
						'typed' => true,
					],
				],
			]
		);
		PageWriter::write( $setup['id'], 'p1' );

		PageWriter::write( $setup['id'], 'p2' );

		$sent = $this->calls[1]['messages'][0]['content'];
		$this->assertStringContainsString( '/plume-page-p1/', $sent );
		$this->assertStringContainsString( 'We bake every morning.', $sent );
		$this->assertStringContainsString( 'Call or write to us', $sent );
		$this->assertSame( "A bakery in town.\n020 7946 0018", PageWriter::brief( SetupStore::read(), 'p2' )['known'] );
		$this->assertStringContainsString( '"left_out":["Email","Address","Opening hours"]', $sent );
	}

	public function test_nothing_is_named_as_left_out_when_every_contact_detail_was_given(): void {
		$setup = $this->stored(
			[
				'answers' => [
					'reach' => [
						'value' => [
							'email'   => 'a@example.net',
							'phone'   => '020 7946 0018',
							'address' => '1 High Street',
							'hours'   => 'Weekdays',
						],
						'typed' => true,
					],
				],
			]
		);

		PageWriter::write( $setup['id'], 'p1' );

		$this->assertStringNotContainsString( 'left_out', $this->calls[0]['messages'][0]['content'] );
	}

	public function test_a_second_tab_and_the_scheduled_action_never_pay_for_a_claimed_page(): void {
		$setup           = $this->stored( [ 'asked' => [ 'p1', 'p2', 'p3' ] ] );
		$second          = null;
		$this->replies[] = function () use ( $setup, &$second ): array {
			$second = PageWriter::write( $setup['id'], 'p1', true );
			PageWriter::carry_on( $setup['id'] );

			return self::written();
		};

		PageWriter::write( $setup['id'], 'p1' );

		$this->assertSame( 'plume_setup_writing', $second->get_error_code() );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( 1, self::booked(), 'The action waits rather than writing beside the browser.' );
		$this->assertSame( 'written', self::page( 'p1' )['state'] );
	}

	public function test_a_killed_browser_write_is_not_asked_for_again_and_the_next_page_is_written(): void {
		$setup = $this->stored( [ 'asked' => [ 'p1', 'p2' ] ] );
		// A request that died leaves its claim.
		$setup['pages']['p1'] = array_replace(
			$setup['pages']['p1'],
			[
				'state'      => 'writing',
				'claim'      => 'gone',
				'claimed_at' => time() - SetupStore::CLAIM_LIFE - 1,
			]
		);
		SetupStore::save( $setup );

		PageWriter::carry_on( $setup['id'] );

		$this->assertCount( 1, $this->calls );
		$this->assertSame( 'written', self::page( 'p2' )['state'] );
		$this->assertSame( [], self::page( 'p1' )['sections'] );
		$this->assertSame( [ 'p2' ], SetupStore::read()['asked'] );
		$this->assertTrue( SetupStore::read()['cut'] );
		$this->assertSame( 0, self::booked() );
		$shown = SetupState::build( SetupStore::read() )['pages'][0];
		$this->assertSame( 'failed', $shown['state'] );
		$this->assertSame( 'This was interrupted and may still have used credits.', $shown['note'] );
	}

	public function test_a_fault_of_the_service_is_said_on_the_page_without_its_number(): void {
		$setup         = $this->stored();
		$this->replies = [ 500 ];

		$this->assertSame( [ 'refusal' => null ], PageWriter::write( $setup['id'], 'p1' ) );
		$this->assertSame( 'failed', self::page( 'p1' )['state'] );

		PageWriter::write( $setup['id'], 'p1' );
		$this->replies = [ 500 ];
		$rewrite       = PageWriter::write( $setup['id'], 'p1', true );

		$this->assertSame( 'Home could not be written. Try again.', $rewrite['refusal']['message'] );
		$this->assertSame( 'written', self::page( 'p1' )['state'] );
	}

	public function test_a_long_page_in_another_alphabet_keeps_its_end(): void {
		$setup           = $this->stored();
		$section         = [
			'type'  => 'text',
			'tone'  => 'plain',
			'title' => 'Хлеб',
			'text'  => trim( str_repeat( 'Мы печём хлеб. ', 120 ) ),
		];
		$this->replies[] = self::reply(
			'plan_page',
			[
				'sections' => array_fill( 0, 6, $section ),
				'to_check' => [],
			],
			6
		);

		PageWriter::write( $setup['id'], 'p1' );

		$this->assertCount( 6, self::page( 'p1' )['sections'] );
	}

	public function test_a_late_answer_without_its_claim_is_not_stored_but_is_counted(): void {
		$setup           = $this->stored();
		$this->replies[] = static function (): array {
			$setup                         = SetupStore::read();
			$setup['pages']['p1']['claim'] = 'another';
			SetupStore::save( $setup );

			return self::written();
		};

		PageWriter::write( $setup['id'], 'p1' );

		$this->assertSame( [], self::page( 'p1' )['sections'] );
		$this->assertSame( 'another', self::page( 'p1' )['claim'] );
		$this->assertSame( 6, SetupStore::read()['spent'] );
	}

	public function test_a_paid_page_waits_for_a_busy_lock(): void {
		$setup           = $this->stored();
		$this->replies[] = static function (): array {
			update_option( SetupStore::LOCK . '.lock', time() - SetupStore::RELEASE + 2, false );

			return self::written();
		};

		PageWriter::write( $setup['id'], 'p1' );

		$this->assertSame( 'written', self::page( 'p1' )['state'] );
	}

	public function test_stop_here_keeps_the_page_being_written(): void {
		$setup           = $this->stored( [ 'asked' => [ 'p1', 'p2' ] ] );
		$this->replies[] = static function (): array {
			$setup          = SetupStore::read();
			$setup['asked'] = [];
			SetupStore::save( $setup );

			return self::written();
		};

		PageWriter::carry_on( $setup['id'] );

		$this->assertSame( 'written', self::page( 'p1' )['state'] );
		$this->assertSame( 0, self::booked() );
		$this->assertSame( $this->editor, get_current_user_id() );
	}

	public function test_carrying_on_writes_one_page_at_a_time_in_the_order_of_the_site(): void {
		$setup = $this->stored( [ 'asked' => [ 'p3', 'p2' ] ] );
		wp_set_current_user( 0 );

		PageWriter::carry_on( $setup['id'] );

		$this->assertCount( 1, $this->calls );
		$this->assertSame( 'written', self::page( 'p2' )['state'] );
		$this->assertSame( 1, self::booked() );
		$this->assertSame( 0, get_current_user_id(), 'Switched back.' );

		PageWriter::carry_on( $setup['id'] );

		$this->assertSame( 'written', self::page( 'p3' )['state'] );
		$this->assertSame( 'planned', self::page( 'p1' )['state'], 'Never asked for.' );
		$this->assertSame( 0, self::booked() );
	}

	public function test_someone_shut_out_since_asking_has_nothing_more_written(): void {
		$setup = $this->stored( [ 'asked' => [ 'p1', 'p2' ] ] );
		PageWriter::book( $setup['id'] );
		Access::set( 'administrator' );

		PageWriter::carry_on( $setup['id'] );

		$this->assertCount( 0, $this->calls );
		$this->assertSame( [], SetupStore::read()['asked'] );
		$this->assertSame( 0, self::booked() );
	}

	/**
	 * Each reason, as something done to the site or the set-up.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function reasons(): array {
		return array_map(
			static fn( string $reason ): array => [ $reason ],
			[
				'another set-up'   => 'another',
				'not asked'        => 'not_asked',
				'feature off'      => 'off',
				'right lost'       => 'right',
				'licence ended'    => 'licence',
				'cannot write'     => 'connection',
				'credits used up'  => 'credits',
				'page making off'  => 'pages_off',
			]
		);
	}

	/**
	 * @dataProvider reasons
	 */
	public function test_carrying_on_stops_for_good( string $reason ): void {
		$setup = $this->stored( [ 'asked' => [ 'p1' ] ] );
		$id    = $setup['id'];
		switch ( $reason ) {
			case 'another':
				$id = 'gone';
				break;
			case 'not_asked':
				$this->stored( [ 'id' => $id ] );
				break;
			case 'off':
				add_filter( 'plume_pro_site_setup_enabled', '__return_false' );
				break;
			case 'right':
				get_userdata( $this->editor )->add_cap( 'publish_pages', false );
				break;
			case 'licence':
				SiteSetup::check_licence_with( static fn(): bool => false );
				break;
			case 'connection':
				delete_option( \Plume\Proxy\SiteRegistration::OPTION_TOKEN );
				update_option( 'plume_connection_route', 'none' );
				break;
			case 'credits':
				update_option(
					'plume_site_used',
					[
						'month' => gmdate( 'Y-m' ),
						'used'  => 1000000,
					]
				);
				break;
			case 'pages_off':
				add_filter( 'plume_page_creation_enabled', '__return_false' );
				break;
		}
		if ( 'credits' === $reason ) {
			$this->assertSame( 0, Pages::credits_left() );
		}
		// As Action Scheduler does, with nobody signed in.
		wp_set_current_user( 0 );

		PageWriter::carry_on( $id );

		$this->assertSame( [], $this->calls );
		$this->assertSame( 0, self::booked() );
		if ( 'another' !== $reason ) {
			$this->assertSame( [], SetupStore::read()['asked'], 'Nothing is written again without a press.' );
		}
	}

	/**
	 * Why a page the screen asked for was refused: what the service answers, or what was lost first.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function refusals(): array {
		return array_map(
			static fn( string $reason ): array => [ $reason ],
			[
				'no answer'       => 'no_answer',
				'no connection'   => 'connection',
				'out of credits'  => 'credits',
				'licence ended'   => 'licence',
				'page making off' => 'pages_off',
			]
		);
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_writing_the_screen_is_told_has_stopped_does_not_carry_on( string $reason ): void {
		$setup = $this->stored( [ 'asked' => [ 'p1', 'p2' ] ] );
		PageWriter::book( $setup['id'] );
		match ( $reason ) {
			'no_answer'  => $this->replies = [ [ 'content' => 'Words only.' ], [ 'content' => 'Words only.' ] ],
			'connection' => $this->replies = [ 401, 401 ],
			'credits'    => $this->replies = [ 429 ],
			'licence'    => SiteSetup::check_licence_with( static fn(): bool => false ),
			'pages_off'  => add_filter( 'plume_page_creation_enabled', '__return_false' ),
		};

		$this->assertNotNull( PageWriter::write( $setup['id'], 'p1' )['refusal'] );

		$this->assertSame( [], SetupStore::read()['asked'] );
		$this->assertSame( 0, self::booked() );
	}

	public function test_a_page_the_screen_could_not_have_written_waits_for_a_press(): void {
		$setup = $this->stored( [ 'asked' => [ 'p1' ] ] );
		PageWriter::book( $setup['id'] );
		$this->replies = [ 500 ];

		PageWriter::write( $setup['id'], 'p1' );
		PageWriter::carry_on( $setup['id'] );

		$this->assertCount( 1, $this->calls );
		$this->assertSame( [], SetupStore::read()['asked'] );
		$this->assertSame( 0, self::booked() );
	}

	public function test_a_page_the_scheduled_action_could_not_write_waits_for_a_press(): void {
		$setup         = $this->stored( [ 'asked' => [ 'p1', 'p2' ] ] );
		$this->replies = [ 500 ];

		PageWriter::carry_on( $setup['id'] );

		$this->assertSame( [ 'p2' ], SetupStore::read()['asked'] );
		$this->assertSame( 'failed', SetupState::build( SetupStore::read() )['pages'][0]['state'] );
		$this->assertSame( 1, self::booked(), 'The next page is still to be written.' );

		PageWriter::carry_on( $setup['id'] );

		$this->assertCount( 2, $this->calls );
		$this->assertSame( 'written', self::page( 'p2' )['state'] );
		$this->assertSame( 0, self::booked() );
	}

	public function test_a_request_that_failed_says_credits_may_have_been_used(): void {
		$setup         = $this->stored();
		$this->replies = [ 500 ];

		PageWriter::write( $setup['id'], 'p1' );

		$this->assertTrue( SetupStore::read()['cut'] );
	}

	public function test_a_busy_set_up_leaves_carrying_on_to_the_next_action(): void {
		$setup = $this->stored( [ 'asked' => [ 'p1' ] ] );
		update_option( SetupStore::LOCK . '.lock', time(), false );

		PageWriter::carry_on( $setup['id'] );

		$this->assertSame( [], $this->calls );
		$this->assertSame( 1, self::booked() );
		delete_option( SetupStore::LOCK . '.lock' );
	}

	public function test_a_page_changed_by_hand_before_it_was_written_is_not_left_to_write(): void {
		$setup = $this->stored( [ 'asked' => [ 'p1', 'p2' ] ] );

		$setup['pages']['p1']['post_id'] = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_content' => 'My own words.',
			]
		);

		$this->assertSame( [ 'p2' ], PageWriter::left( $setup ) );
	}

	public function test_a_draft_the_person_changed_is_not_written_over(): void {
		$setup = $this->stored();
		$post  = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_content' => 'My own words.',
			]
		);

		$setup['pages']['p1'] = array_replace(
			$setup['pages']['p1'],
			[
				'post_id' => $post,
				'hash'    => md5( 'What Plume built.' ),
				'state'   => 'written',
			]
		);
		SetupStore::save( $setup );

		$this->assertSame( 'plume_setup_edited', PageWriter::write( $setup['id'], 'p1', true )->get_error_code() );
		$this->assertSame( [], $this->calls );
	}
}
