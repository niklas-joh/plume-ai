<?php
/**
 * Integration tests: the routes of the new site set-up.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Core\Access;
use Plume\Extension\Pages;
use Plume\Pro\SiteSetup\Drafts;
use Plume\Pro\SiteSetup\PageWriter;
use Plume\Pro\SiteSetup\SetupStore;
use Plume\Pro\SiteSetup\SiteSetup;

/**
 * Through the REST server, with recorded answers.
 *
 * @group integration
 */
class SetupRestTest extends SetupTestCase {

	private const SENTENCE = 'We are a bakery in the old town.';

	/**
	 * @return array{0: int, 1: array<string, mixed>} Status and body.
	 */
	private static function call( string $method, string $path = '', array $params = [] ): array {
		$request = new \WP_REST_Request( $method, '/plume-pro/v1/site-setup' . $path );
		if ( 'GET' === $method || 'DELETE' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		$response = rest_get_server()->dispatch( $request );

		// As the screen receives it.
		return [ $response->get_status(), (array) json_decode( (string) wp_json_encode( rest_get_server()->response_to_data( $response, false ) ), true ) ];
	}

	private function start(): array {
		$this->replies[] = self::planned();

		return self::call( 'POST', '', [ 'sentence' => self::SENTENCE ] )[1];
	}

	public function test_someone_the_site_keeps_out_of_plume_reaches_no_route(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 200, self::call( 'GET' )[0] );
		Access::set( 'administrator' );

		foreach ( [
			[ 'GET', '', [] ],
			[ 'POST', '', [ 'sentence' => self::SENTENCE ] ],
			[ 'DELETE', '', [ 'version' => 1 ] ],
			[ 'POST', '/read', [] ],
			[ 'POST', '/pages/p1', [] ],
			[ 'POST', '/drafts', [ 'version' => 1 ] ],
			[ 'POST', '/undo', [] ],
			[ 'GET', '/preview/p1', [] ],
		] as [ $method, $path, $params ] ) {
			[ $status, $body ] = self::call( $method, $path, $params );
			$this->assertSame( [ 403, 'plume_no_access' ], [ $status, $body['code'] ], $method . $path );
		}
		$this->assertCount( 0, $this->calls );
	}

	public function test_from_one_sentence_to_every_ticked_page_written(): void {
		$empty = self::call( 'GET' )[1];
		$this->assertSame( 'business', $empty['step'] );
		$this->assertNull( $empty['refusal'] );
		$this->assertSame( [], $empty['pages'] );
		$this->assertSame(
			[
				'low'  => 2,
				'high' => 2,
			],
			$empty['estimate']
		);

		$state = $this->start();
		$this->assertSame( 'Bakery', SetupStore::read()['business'] );
		$this->assertSame( [ 'offer', 'first_step', 'prices', 'reach' ], array_column( $state['questions'], 'id' ) );
		$this->assertSame( [ 'p1', 'p2', 'p3' ], array_column( $state['pages'], 'name' ) );
		$this->assertSame( 2, $state['spent'] );
		$this->assertArrayNotHasKey( 'sections', $state['pages'][0] );

		[ $status, $state ] = self::call(
			'POST',
			'/answers',
			[
				'version' => $state['version'],
				'answers' => [
					'prices' => 'fill',
					'reach'  => [ 'email' => 'bread@example.org' ],
				],
			]
		);
		$this->assertSame( 200, $status );
		$this->assertSame( 'design', $state['step'] );
		$this->assertSame( [ 'p1', 'p2', 'p4', 'p3' ], array_column( $state['pages'], 'name' ) );
		$this->assertSame( 'bread@example.org', $state['answers']['reach']['email'] );

		$state = self::call( 'POST', '/pages/p1' )[1];
		$this->assertSame( 'written', $state['pages'][0]['state'] );
		$this->assertSame( 6, SetupStore::read()['pages']['p1']['credits'] );

		$state = self::call(
			'POST',
			'/choices',
			[
				'version' => $state['version'],
				'design'  => 'mosaic',
				'pages'   => [ 'p2' => false ],
				'added'   => [
					'title'   => 'Our <b>oven</b>',
					'purpose' => 'How we bake.',
				],
				'asked'   => true,
			]
		)[1];
		$this->assertSame( 'pages', $state['step'] );
		$this->assertSame( 'mosaic', $state['design'] );
		$this->assertSame( 'mosaic', Pages::designs()['current'] );
		$this->assertSame( [ 'p4', 'p5', 'p3' ], $state['asked'] );
		$this->assertSame(
			[
				'low'  => 12,
				'high' => 24,
			],
			$state['estimate']
		);
		$this->assertSame( 'Our oven', $state['pages'][3]['title'] );
		$this->assertNotFalse( as_next_scheduled_action( PageWriter::HOOK ) );

		foreach ( $state['asked'] as $name ) {
			$state = self::call( 'POST', '/pages/' . $name )[1];
		}
		$this->assertSame( [ 'written', 'planned', 'written', 'written', 'written' ], array_column( $state['pages'], 'state' ) );
		$this->assertSame( 26, $state['spent'] );
		$this->assertCount( 5, $this->calls );
	}

	public function test_the_routes_are_for_the_owner_of_the_set_up(): void {
		$state = $this->start();
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$other  = self::factory()->user->create( [ 'role' => 'editor' ] );
		$admin  = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$writes = [
			[ 'POST', '', [ 'sentence' => self::SENTENCE ] ],
			[
				'POST',
				'/answers',
				[
					'version' => $state['version'],
					'answers' => [ 'prices' => 'none' ],
				],
			],
			[ 'POST', '/pages/p1', [] ],
			[ 'POST', '/choices', [ 'asked' => false ] ],
			[ 'POST', '/drafts', [ 'version' => $state['version'] ] ],
			[
				'POST',
				'/publish',
				[
					'version' => $state['version'],
					'hashes'  => [ 'p1' => '' ],
				],
			],
		];

		foreach ( [ 0, $author ] as $user ) {
			wp_set_current_user( $user );
			foreach ( [ ...$writes, [ 'GET', '', [] ], [ 'DELETE', '', [ 'version' => 1 ] ] ] as $write ) {
				$this->assertContains( self::call( ...$write )[0], [ 401, 403 ] );
			}
		}
		foreach ( [ $other, $admin ] as $user ) {
			wp_set_current_user( $user );
			$seen = self::call( 'GET' )[1];
			$this->assertSame( [ 'id', 'mine', 'owner_name', 'version', 'step', 'view_url', 'frame_same_origin', 'can' ], array_keys( $seen ) );
			$this->assertSame( $user === $admin, $seen['can']['restart'] );
			foreach ( $writes as $write ) {
				$this->assertSame( 403, self::call( ...$write )[0] );
			}
		}
		wp_set_current_user( $other );
		$this->assertSame( 403, self::call( 'DELETE', '', [ 'version' => $state['version'] ] )[0] );
		wp_set_current_user( $admin );
		$this->assertSame( 200, self::call( 'DELETE', '', [ 'version' => $state['version'] ] )[0] );
		$this->assertNull( SetupStore::read() );
		$this->assertCount( 1, $this->calls );
	}

	public function test_a_change_from_an_old_screen_is_refused_with_the_newer_state(): void {
		$state  = $this->start();
		$change = [
			'version' => $state['version'],
			'pages'   => [ 'p2' => false ],
		];
		self::call( 'POST', '/choices', $change );

		[ $status, $body ] = self::call( 'POST', '/choices', $change );

		$this->assertSame( 409, $status );
		$this->assertSame( 'plume_setup_stale', $body['code'] );
		$this->assertSame( $state['version'] + 1, $body['data']['state']['version'] );
		$this->assertSame( 409, self::call( 'DELETE', '', [ 'version' => $state['version'] ] )[0] );
	}

	public function test_a_busy_set_up_is_said_to_be_busy_and_stop_here_needs_no_version(): void {
		$this->stored(
			[
				'asked'   => [ 'p1' ],
				'version' => 3,
			]
		);
		PageWriter::book( SetupStore::read()['id'] );
		update_option( SetupStore::LOCK . '.lock', time(), false );

		$this->assertSame( 409, self::call( 'POST', '/choices', [ 'version' => 3, 'menu' => false ] )[0] );

		update_option( SetupStore::LOCK . '.lock', time() - SetupStore::RELEASE + 2, false );
		[ $status, $state ] = self::call( 'POST', '/choices', [ 'asked' => false ] );

		$this->assertSame( 200, $status );
		$this->assertSame( [], $state['asked'] );
		$this->assertSame( 3, $state['version'] );
		$this->assertFalse( as_next_scheduled_action( PageWriter::HOOK ) );
	}

	public function test_a_useless_plan_gives_the_standard_set_up(): void {
		$this->replies = [ self::reply( 'answer', [ 'pages' => [] ], 1 ), self::reply( 'answer', [ 'pages' => [] ], 1 ) ];

		$state = self::call( 'POST', '', [ 'sentence' => self::SENTENCE ] )[1];

		$this->assertSame( [ 'Home', 'About', 'Services', 'Contact' ], array_column( $state['pages'], 'title' ) );
		$this->assertSame( [ 'offer', 'first_step', 'prices', 'reach' ], array_column( $state['questions'], 'id' ) );
		$this->assertSame( 2, $state['spent'] );
	}

	public function test_with_no_credits_the_sentence_is_kept_and_can_be_sent_again(): void {
		$this->replies = [ 429 ];

		$state = self::call( 'POST', '', [ 'sentence' => self::SENTENCE ] )[1];

		$this->assertSame( 'out_of_credits', $state['refusal']['code'] );
		$this->assertSame( self::SENTENCE, $state['sentence'] );
		$this->assertSame( [], $state['pages'] );
		$this->assertFalse( $state['planning'] );

		$this->assertCount( 3, $this->start()['pages'] );
		$this->assertSame( 'plume_setup_exists', self::call( 'POST', '', [ 'sentence' => self::SENTENCE ] )[1]['code'] );
		$this->assertCount( 2, $this->calls );
	}

	public function test_a_second_press_while_planning_asks_nothing(): void {
		$second          = null;
		$this->replies[] = function () use ( &$second ): array {
			$second = self::call( 'POST', '', [ 'sentence' => self::SENTENCE ] );

			return self::planned();
		};

		self::call( 'POST', '', [ 'sentence' => self::SENTENCE ] );

		$this->assertSame( 409, $second[0] );
		$this->assertTrue( $second[1]['data']['state']['planning'] );
		$this->assertCount( 1, $this->calls );
	}

	public function test_nothing_is_started_where_it_should_not_be(): void {
		$this->assertSame( 400, self::call( 'POST', '', [ 'sentence' => 'Bread' ] )[0] );
		$this->assertSame( 400, self::call( 'POST', '', [ 'sentence' => str_repeat( 'a', 601 ) ] )[0] );

		self::factory()->post->create(
			[
				'post_type'     => 'page',
				'post_status'   => 'publish',
				'post_password' => 'secret',
			]
		);
		$state = self::call( 'POST', '', [ 'sentence' => self::SENTENCE ] )[1];

		$this->assertSame( 'none', $state['refusal']['code'] );
		$this->assertNull( SetupStore::read() );
		$this->assertSame( [], $this->calls );
	}

	public function test_a_lapsed_licence_stops_planning_and_writing_only(): void {
		$state = $this->start();
		SiteSetup::check_licence_with( static fn(): bool => false );

		$written = self::call( 'POST', '/pages/p1' )[1];
		$asked   = self::call(
			'POST',
			'/choices',
			[
				'version' => $state['version'],
				'asked'   => true,
			]
		)[1];
		$ticked  = self::call(
			'POST',
			'/choices',
			[
				'version' => $state['version'],
				'pages'   => [ 'p2' => false ],
			]
		)[1];

		$this->assertSame( 'licence', $written['refusal']['code'] );
		$this->assertSame( [], $asked['asked'] );
		$this->assertFalse( $written['can']['write'] );
		$this->assertFalse( $ticked['pages'][1]['wanted'] );
		$this->assertCount( 1, $this->calls );

		self::call( 'DELETE', '', [ 'version' => $ticked['version'] ] );
		$this->assertSame( 'licence', self::call( 'POST', '', [ 'sentence' => self::SENTENCE ] )[1]['refusal']['code'] );
		$this->assertCount( 1, $this->calls );
	}

	public function test_a_claim_left_behind_is_shown_as_interrupted(): void {
		$setup                = $this->stored();
		$setup['pages']['p1'] = array_replace(
			$setup['pages']['p1'],
			[
				'state'      => 'writing',
				'claim'      => 'gone',
				'claimed_at' => time() - SetupStore::CLAIM_LIFE - 1,
			]
		);
		SetupStore::save( $setup );

		$state = self::call( 'GET' )[1];

		$this->assertSame( 'failed', $state['pages'][0]['state'] );
		$this->assertNotSame( '', $state['pages'][0]['note'] );
		$this->assertSame( [], $state['writing'] );
		$this->assertTrue( $state['spent_at_least'] );
	}

	public function test_asking_again_for_an_interrupted_page_lets_it_be_written_without_the_screen(): void {
		$setup                = $this->stored();
		$setup['pages']['p1'] = array_replace(
			$setup['pages']['p1'],
			[
				'state'      => 'writing',
				'claim'      => 'gone',
				'claimed_at' => time() - SetupStore::CLAIM_LIFE - 1,
			]
		);
		SetupStore::save( $setup );

		$state = self::call(
			'POST',
			'/choices',
			[
				'version' => 0,
				'asked'   => true,
			]
		)[1];
		PageWriter::carry_on( $setup['id'] );

		$this->assertTrue( $state['spent_at_least'] );
		$this->assertSame( 'written', SetupStore::read()['pages']['p1']['state'] );
	}

	public function test_a_rewrite_that_was_cut_off_is_not_paid_for_again(): void {
		$setup = $this->written_setup();

		$setup['pages']['p1'] = array_replace(
			$setup['pages']['p1'],
			[
				'state'      => 'writing',
				'claim'      => 'gone',
				'claimed_at' => time() - SetupStore::CLAIM_LIFE - 1,
			]
		);
		SetupStore::save( $setup );

		$state = self::call( 'GET' )[1];

		$this->assertSame( 'written', $state['pages'][0]['state'] );
		$this->assertNotSame( '', $state['pages'][0]['note'] );
		$this->assertSame( 0, $state['estimate']['high'] );
		$this->assertContains( 'p1', Drafts::names( $setup ) );

		$state = self::call(
			'POST',
			'/choices',
			[
				'version' => 0,
				'asked'   => true,
			]
		)[1];
		self::call( 'POST', '/pages/p1' );

		$this->assertSame( [], $state['asked'] );
		$this->assertSame( [], $this->calls );
	}

	public function test_nothing_is_thrown_away_while_an_answer_is_on_its_way(): void {
		$planning = null;
		$this->replies[] = function () use ( &$planning ): array {
			$planning = self::call( 'DELETE', '', [ 'version' => SetupStore::read()['version'] ] );

			return self::planned();
		};
		self::call( 'POST', '', [ 'sentence' => self::SENTENCE ] );

		$writing         = null;
		$this->replies[] = function () use ( &$writing ): array {
			$writing = self::call( 'DELETE', '', [ 'version' => SetupStore::read()['version'] ] );

			return self::written();
		};
		self::call( 'POST', '/pages/p1' );

		foreach ( [ $planning, $writing ] as [ $status, $body ] ) {
			$this->assertSame( 409, $status );
			$this->assertSame( 'plume_setup_writing', $body['code'] );
		}
		$this->assertSame( 'written', SetupStore::read()['pages']['p1']['state'] );
	}

	public function test_another_administrator_starting_again_leaves_the_drafts(): void {
		$setup = $this->written_setup();
		Drafts::make( 0 );
		$post = SetupStore::read()['pages']['p1']['post_id'];
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$state = self::call(
			'DELETE',
			'',
			[
				'version' => SetupStore::read()['version'],
				'trash'   => true,
			]
		)[1];

		$this->assertSame( [], $state['trashed'] );
		$this->assertSame( [ 'Home', 'About', 'Contact' ], $state['kept'] );
		$this->assertSame( 'draft', get_post_status( $post ) );
		$this->assertNull( SetupStore::read() );
	}

	public function test_addresses_the_person_typed_are_kept_as_typed(): void {
		$typed           = "We bake bread, under <200 kr.\nSee https://mine.example/caf%C3%A9";
		$this->replies[] = self::planned();

		$state = self::call( 'POST', '', [ 'sentence' => $typed . ' <b>today</b>' ] )[1];
		self::call(
			'POST',
			'/answers',
			[
				'version' => $state['version'],
				'answers' => [ 'offer' => 'Bread, https://mine.example/a%20b' ],
			]
		);

		$this->assertSame( "We bake bread, under < 200 kr.\nSee https://mine.example/caf%C3%A9 today", SetupStore::read()['sentence'] );
		$this->assertSame( 'Bread, https://mine.example/a%20b', SetupStore::read()['answers']['offer']['value'] );
	}

	public function test_starting_again_bins_only_drafts_still_as_they_were_built(): void {
		$setup = $this->stored();
		foreach ( [ 'p1', 'p2', 'p3' ] as $name ) {
			$post = self::factory()->post->create(
				[
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => $setup['pages'][ $name ]['title'],
					'post_content' => 'As built.',
				]
			);

			$setup['pages'][ $name ]['post_id'] = $post;
			$setup['pages'][ $name ]['hash']    = md5( 'As built.' );
		}
		SetupStore::save( $setup );
		wp_update_post(
			[
				'ID'           => $setup['pages']['p2']['post_id'],
				'post_content' => 'My own words.',
			]
		);
		wp_publish_post( $setup['pages']['p3']['post_id'] );

		$state = self::call(
			'DELETE',
			'',
			[
				'version' => 0,
				'trash'   => true,
			]
		)[1];

		$this->assertSame( [ 'Home' ], $state['trashed'] );
		$this->assertSame( [ 'About', 'Contact' ], $state['kept'] );
		$this->assertSame( 'trash', get_post_status( $setup['pages']['p1']['post_id'] ) );
		$this->assertSame( 'draft', get_post_status( $setup['pages']['p2']['post_id'] ) );
		$this->assertSame( 'publish', get_post_status( $setup['pages']['p3']['post_id'] ) );
		$this->assertNull( SetupStore::read() );
	}

	public function test_carrying_on_is_hooked_for_action_scheduler(): void {
		$this->assertNotFalse( has_action( PageWriter::HOOK, [ PageWriter::class, 'carry_on' ] ) );
	}
}
