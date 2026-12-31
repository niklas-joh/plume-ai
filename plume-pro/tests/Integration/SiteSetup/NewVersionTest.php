<?php
/**
 * New versions of the pages a site has: written, checked, published and put back.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use PHPUnit\Framework\Attributes\DataProvider;
use Plume\Pro\SiteSetup\Drafts;
use Plume\Pro\SiteSetup\FrameView;
use Plume\Pro\SiteSetup\PageWriter;
use Plume\Pro\SiteSetup\PagePublisher;
use Plume\Pro\SiteSetup\Publisher;
use Plume\Pro\SiteSetup\SetupPrivacy;
use Plume\Pro\SiteSetup\SetupState;
use Plume\Pro\SiteSetup\SetupStore;
use Plume\Pro\SiteSetup\SiteSetup;

/**
 * A bakery with a front page, About us and Contact, as visitors and the person see it.
 */
class NewVersionTest extends ExistingSiteTestCase {

	/**
	 * A menu of the site's own.
	 */
	private int $menu = 0;

	/**
	 * A block menu with a link of the owner's.
	 */
	private function menu(): void {
		$this->menu = (int) self::factory()->post->create(
			[
				'post_type'    => 'wp_navigation',
				'post_content' => '<!-- wp:navigation-link {"label":"Old","url":"/old/","kind":"custom"} /-->',
			]
		);
	}

	/**
	 * What a publish request holds, as the screen builds it.
	 */
	private function request( array $change = [] ): array {
		Drafts::make( (int) SetupStore::read()['version'] );
		$state = SetupState::build( SetupStore::read() );

		return $change + [
			'version'     => $state['version'],
			'hashes'      => array_column( $state['pages'], 'hash', 'name' ),
			'front'       => null,
			'menu'        => null,
			'sample_page' => null,
			'gaps_seen'   => true,
		];
	}

	/**
	 * Everything publishing may change: every page and menu with its settings, and the front page.
	 */
	private function site(): array {
		$posts = get_posts(
			[
				'post_type'   => [ 'page', 'wp_navigation' ],
				'post_status' => 'any',
				'numberposts' => -1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			]
		);
		$rows  = [];
		foreach ( $posts as $post ) {
			clean_post_cache( $post->ID );
			$meta = [];
			foreach ( [ 'site-post-title', 'ast-site-content-layout', 'site-sidebar-layout', '_wp_page_template' ] as $key ) {
				$meta[ $key ] = get_metadata_raw( 'post', $post->ID, $key, false );
			}
			// A new page that was live is a draft again, and keeps the address it got.
			$name   = 'publish' === $post->post_status ? $post->post_name : '';
			$rows[] = [ $post->ID, $post->post_status, $post->post_title, $name, $post->post_parent, $post->menu_order, $post->post_content, $meta ];
		}

		return [
			'rows'  => $rows,
			'front' => [ get_option( 'show_on_front' ), (int) get_option( 'page_on_front' ) ],
		];
	}

	/**
	 * The content of each page that was there.
	 */
	private static function contents( array $pages ): array {
		return array_map(
			static function ( int $id ): string {
				clean_post_cache( $id );

				return get_post( $id )->post_content;
			},
			$pages
		);
	}

	public function test_a_leading_page_without_a_tick_is_written_and_shown_but_published_only_when_ticked(): void {
		$this->editor = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->editor );
		[ $home ] = self::bakery();
		$content  = self::paragraph( self::ABOUT ) . '<!-- wp:video --><figure class="wp-block-video"><video src="a.mp4"></video></figure><!-- /wp:video -->';
		wp_update_post(
			[
				'ID'           => $home,
				'post_content' => wp_slash( $content ),
			]
		);
		$this->replies = [ self::reading() ];
		$state         = self::call( 'POST', '/read' )[1];
		$state         = self::call(
			'POST',
			'/answers',
			[
				'version'  => $state['version'],
				'sentence' => 'We are a bakery in Ely.',
				'answers'  => [],
			]
		)[1];
		$this->assertFalse( $state['pages'][0]['wanted'] );

		[ $status, $state ] = self::call( 'POST', '/pages/p1' );
		$this->assertSame( 200, $status );
		$this->assertSame( 'written', $state['pages'][0]['state'] );
		$this->assertNotSame( '', $state['designs'][0]['preview'], 'It is shown in the designs.' );

		[ $status, $state ] = self::call(
			'POST',
			'/pages/p1',
			[
				'again' => true,
				'hash'  => $state['pages'][0]['hash'],
			]
		);
		$this->assertSame( 200, $status, 'It can be written again.' );
		$this->assertFalse( $state['pages'][0]['wanted'] );

		$state = self::call(
			'POST',
			'/choices',
			[
				'version' => $state['version'],
				'design'  => $state['design'],
			]
		)[1];
		self::call( 'POST', '/pages/p2' );
		$this->assertSame( 200, self::call( 'POST', '/publish', array_filter( $this->request(), static fn( $value ): bool => null !== $value ) )[0] );
		$this->assertSame( $content, self::contents( [ $home ] )[0], 'Without its tick it stays as it was.' );
	}

	public function test_a_leading_page_is_published_once_it_is_ticked(): void {
		$this->editor = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->editor );
		[ $home ] = self::bakery();
		$content  = self::paragraph( self::ABOUT ) . '<!-- wp:video --><figure class="wp-block-video"><video src="a.mp4"></video></figure><!-- /wp:video -->';
		wp_update_post(
			[
				'ID'           => $home,
				'post_content' => wp_slash( $content ),
			]
		);
		$this->replies = [ self::reading() ];
		$state         = self::call( 'POST', '/read' )[1];
		$state         = self::call(
			'POST',
			'/answers',
			[
				'version'  => $state['version'],
				'sentence' => 'We are a bakery in Ely.',
				'answers'  => [],
			]
		)[1];
		self::call( 'POST', '/pages/p1' );
		$state = self::call( 'GET' )[1];
		self::call(
			'POST',
			'/choices',
			[
				'version' => $state['version'],
				'design'  => $state['design'],
				'pages'   => [ 'p1' => true ],
			]
		);
		$this->assertSame( 200, self::call( 'POST', '/publish', array_filter( $this->request(), static fn( $value ): bool => null !== $value ) )[0] );
		$this->assertNotSame( $content, self::contents( [ $home ] )[0] );
	}

	public function test_a_new_version_is_written_from_the_page_and_saved_nowhere(): void {
		$pages = self::bakery();
		$was   = self::contents( $pages );
		foreach ( $pages as $id ) {
			wp_delete_post( $id, true );
		}
		$pages = $this->versions();

		$sent = (string) wp_json_encode( $this->calls[2], JSON_UNESCAPED_SLASHES );
		$this->assertStringContainsString( 'family bakery in Ely', $sent, 'The page itself is read.' );
		$this->assertSame( $was, self::contents( $pages ) );
		foreach ( [ 'p1', 'p2', 'p3' ] as $index => $name ) {
			$page = SetupStore::read()['pages'][ $name ];
			$this->assertSame( 'written', $page['state'] );
			$this->assertSame( md5( $was[ $index ] ), $page['seen'] );
			$this->assertNotSame( '', $page['hash'] );
		}
	}

	public function test_a_page_is_written_again_only_from_what_the_screen_showed(): void {
		$this->versions();
		$calls = count( $this->calls );
		$hash  = SetupState::build( SetupStore::read() )['pages'][1]['hash'];

		[ $status, $data ] = self::call(
			'POST',
			'/pages/p2',
			[
				'again' => true,
				'hash'  => 'stale',
			]
		);
		$this->assertSame( [ 409, 'plume_setup_stale' ], [ $status, $data['code'] ] );
		$this->assertCount( $calls, $this->calls, 'Nothing is paid.' );

		$this->replies = [ self::written( 'Rye on Fridays.' ) ];
		$state         = self::call(
			'POST',
			'/pages/p2',
			[
				'again' => true,
				'hash'  => $hash,
			]
		)[1];

		$this->assertCount( $calls + 1, $this->calls );
		$this->assertNotSame( $hash, $state['pages'][1]['hash'] );
	}

	public function test_publishing_writes_the_new_versions_and_putting_back_restores_the_site(): void {
		$this->menu();
		$pages = $this->versions( [ 'p4' ] );
		$was   = self::contents( $pages );
		$site  = $this->site();

		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->request() ) );

		foreach ( self::contents( $pages ) as $index => $content ) {
			$this->assertStringContainsString( 'We bake every morning.', $content, "Page {$index}" );
		}
		$record = SetupStore::read_record();
		$this->assertSame( array_combine( $pages, $was ), array_combine( $pages, array_map( static fn( string $name ): string => $record['pages'][ $name ]['before']['content'], [ 'p1', 'p2', 'p3' ] ) ) );
		$this->assertNull( $record['pages']['p4']['before'] );
		$state = SetupState::build( SetupStore::read() );
		$this->assertSame( [ true, true, true, true ], array_column( $state['pages'], 'live' ) );
		$this->assertSame( 'existing', $state['record']['kind'] );
		$menu = (string) get_post( $this->menu )->post_content;
		$this->assertStringContainsString( 'Our bread', $menu );
		$this->assertStringNotContainsString( 'About us', $menu, 'Their menu says where their own pages are.' );

		$this->assertSame( [], Publisher::undo()['left'] );

		// The new page stays, as a draft.
		$this->assertSame( $site, $this->site() );
		$this->assertNull( SetupStore::read_record() );
	}

	/**
	 * Die right after the given save, as a killed request does.
	 *
	 * @return array{0: \Closure, 1: \Closure} Takes the hooks off, and says whether it was reached.
	 */
	private static function stop_after( int $write ): array {
		$count = 0;
		$hit   = static function () use ( $write, &$count ): void {
			if ( ++$count === $write ) {
				throw new \Error( 'stopped' );
			}
		};
		$named = static function ( string $option ) use ( $hit ): void {
			if ( in_array( $option, [ SetupStore::OPTION, SetupStore::UNDO, 'show_on_front', 'page_on_front' ], true ) ) {
				$hit();
			}
		};
		$hooks = [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta', 'post_updated' ];
		foreach ( $hooks as $hook ) {
			add_action( $hook, $hit, PHP_INT_MIN, 0 );
		}
		$options = [ 'added_option', 'updated_option', 'deleted_option' ];
		foreach ( $options as $hook ) {
			add_action( $hook, $named, PHP_INT_MIN, 1 );
		}

		return [
			static function () use ( $hooks, $options, $hit, $named ): void {
				foreach ( $hooks as $hook ) {
					remove_action( $hook, $hit, PHP_INT_MIN );
				}
				foreach ( $options as $hook ) {
					remove_action( $hook, $named, PHP_INT_MIN );
				}
			},
			static function () use ( $write, &$count ): bool {
				return $count >= $write;
			},
		];
	}

	/**
	 * Run something and stop it after a save.
	 *
	 * @return bool Whether it was stopped.
	 */
	private static function stopped( int $write, callable $call ): bool {
		[ $off ] = self::stop_after( $write );
		try {
			$call();
		} catch ( \Error $e ) {
			if ( 'stopped' !== $e->getMessage() ) {
				throw $e;
			}

			return true;
		} finally {
			$off();
		}

		return false;
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function after(): array {
		return [
			'publishing goes on' => [ 'again' ],
			'everything is put back' => [ 'back' ],
		];
	}

	#[DataProvider( 'after' )]
	public function test_publishing_stopped_after_any_save_can_be_finished_or_put_back( string $then ): void {
		$this->menu();
		$pages  = $this->versions( [ 'p4' ] );
		$site   = $this->site();
		$stored = get_option( SetupStore::OPTION );
		$write  = 0;
		do {
			++$write;
			update_option( SetupStore::OPTION, $stored, false );
			$request = $this->request();
			$cut     = self::stopped( $write, static fn() => Publisher::publish( $request ) );

			if ( 'again' === $then ) {
				$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->request() ), "Save {$write}" );
				foreach ( self::contents( $pages ) as $content ) {
					$this->assertStringContainsString( 'We bake every morning.', $content, "Save {$write}" );
				}
				$this->assertSame( 'publish', get_post_status( SetupStore::read()['pages']['p4']['post_id'] ), "Save {$write}" );
			}
			$back = Publisher::undo();
			if ( ! is_wp_error( $back ) ) {
				$this->assertSame( [], $back['left'], "Save {$write}" );
			}
			$this->assertSame( $site, $this->site(), "Save {$write}" );
			$this->assertNull( SetupStore::read_record(), "Save {$write}" );
		} while ( $cut );

		$this->assertGreaterThan( 15, $write );
	}

	public function test_putting_back_stopped_after_any_save_can_be_finished(): void {
		$this->menu();
		$this->versions( [ 'p4' ] );
		$site   = $this->site();
		$stored = get_option( SetupStore::OPTION );
		$write  = 0;
		do {
			++$write;
			update_option( SetupStore::OPTION, $stored, false );
			$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->request() ), "Save {$write}" );
			$cut = self::stopped( $write, static fn() => Publisher::undo() );

			if ( $cut && null !== SetupStore::read_record() ) {
				$this->assertSame( [], Publisher::undo()['left'], "Save {$write}" );
			}
			$this->assertSame( $site, $this->site(), "Save {$write}" );
			$this->assertNull( SetupStore::read_record(), "Save {$write}" );
		} while ( $cut );

		$this->assertGreaterThan( 10, $write );
	}

	public function test_a_page_somebody_has_open_is_named_and_the_queue_goes_on(): void {
		[ $home ]      = self::bakery();
		$this->replies = [ self::reading() ];
		$state         = self::call( 'POST', '/read' )[1];
		self::call( 'POST', '/answers', [ 'version' => $state['version'], 'sentence' => 'A bakery.', 'answers' => [] ] );
		SetupStore::save( [ 'asked' => [ 'p1', 'p2' ] ] + SetupStore::read() );
		$other = self::factory()->user->create( [ 'role' => 'administrator' ] );
		update_post_meta( $home, '_edit_lock', time() . ':' . $other );

		$got = PageWriter::write( SetupStore::read()['id'], 'p1' );

		$this->assertNull( $got['refusal'] );
		$this->assertSame( [ 'p2' ], SetupStore::read()['asked'] );
		$this->assertNotSame( '', SetupStore::read()['pages']['p1']['problem'] );
	}

	public function test_after_a_cut_off_the_screen_says_what_visitors_get(): void {
		$pages  = $this->versions();
		$stored = get_option( SetupStore::OPTION );
		$write  = 0;
		do {
			++$write;
			update_option( SetupStore::OPTION, $stored, false );
			$request = $this->request();
			$cut     = self::stopped( $write, static fn() => Publisher::publish( $request ) );
			$new     = array_map( static fn( string $content ): bool => str_contains( $content, 'We bake every morning.' ), self::contents( $pages ) );
			// The fourth is the suggested new page, which is not ticked.
			$shown   = array_slice( SetupState::build( SetupStore::read() )['pages'], 0, 3 );

			$this->assertSame( $new, array_column( $shown, 'live' ), "Save {$write}" );
			$this->assertSame( [ false, false, false ], array_column( $shown, 'edited' ), "Save {$write}" );
			Publisher::undo();
		} while ( $cut );
	}

	public function test_after_a_cut_off_a_version_nobody_saw_does_not_go_live(): void {
		$pages   = $this->versions();
		$was     = self::contents( $pages );
		$request = $this->request();
		$this->assertTrue( self::stopped( 2, static fn() => Publisher::publish( $request ) ) );
		$setup = SetupStore::read();
		array_walk_recursive(
			$setup['pages']['p1']['sections'],
			static function ( &$value ): void {
				$value = is_string( $value ) ? str_replace( 'We bake every morning.', 'Words nobody saw.', $value ) : $value;
			}
		);
		SetupStore::save( $setup );

		$refusal = Publisher::publish( $this->request() );

		$this->assertSame( 'changed', $refusal['refusal']['code'] );
		$this->assertSame( $was, self::contents( $pages ) );
	}

	public function test_an_earlier_version_is_only_promised_where_a_copy_was_kept(): void {
		$pages  = $this->versions();
		$before = PagePublisher::check( SetupStore::read(), 'p2' )['before'];
		wp_update_post(
			[
				'ID'           => $pages[1],
				'post_content' => self::paragraph( 'My own words.' ),
			]
		);

		$this->assertSame( 'You have changed it since, so it was left.', PagePublisher::put_back( $pages[1], $before )['reason'] );
	}

	public function test_a_page_changed_since_it_was_written_is_not_written_over(): void {
		$pages   = $this->versions();
		$request = $this->request();
		wp_update_post(
			[
				'ID'           => $pages[1],
				'post_content' => self::paragraph( 'Newer words of mine.' ),
			]
		);
		$was = self::contents( $pages );

		$refusal = Publisher::publish( $request );

		$this->assertSame( 'plume_setup_changed', $refusal->get_error_code() );
		$this->assertSame( [ 'About us' ], $refusal->get_error_data()['names'] );
		$this->assertSame( $was, self::contents( $pages ) );
		$this->assertNull( SetupStore::read_record() );
		$this->assertTrue( SetupState::build( SetupStore::read() )['pages'][1]['edited'] );
	}

	public function test_a_detail_still_missing_is_never_published_until_it_is_typed_or_the_page_is_left(): void {
		$gap           = self::reply(
			'plan_page',
			[
				'sections' => [
					[
						'type'  => 'text',
						'tone'  => 'plain',
						'title' => 'Fresh bread',
						'text'  => 'Call us on [phone number].',
					],
				],
				'to_check' => [
					[
						'label' => 'Phone number',
						'text'  => '[phone number]',
					],
				],
			],
			6
		);
		$pages         = $this->versions();
		$hash          = SetupState::build( SetupStore::read() )['pages'][0]['hash'];
		$this->replies = [ $gap ];
		self::call(
			'POST',
			'/pages/p1',
			[
				'again' => true,
				'hash'  => $hash,
			]
		);
		$was = self::contents( $pages );

		$request = $this->request( [ 'gaps_seen' => true ] );
		$refusal = Publisher::publish( $request );

		$this->assertSame( 'plume_setup_gaps', $refusal->get_error_code() );
		$this->assertSame( [ 'Welcome' ], $refusal->get_error_data()['names'] );
		$this->assertSame( $was, self::contents( $pages ) );

		$calls = count( $this->calls );
		$state = self::call(
			'POST',
			'/pages/p1/details',
			[
				'version' => $request['version'],
				'details' => [ 'Phone number' => '01353 <b>999 999</b>' ],
			]
		)[1];

		$this->assertSame( [], $state['pages'][0]['to_check'] );
		$this->assertCount( $calls, $this->calls, 'No AI is asked.' );
		$this->assertStringContainsString( '01353 999 999', (string) wp_json_encode( SetupPrivacy::export( wp_get_current_user()->user_email ) ) );
		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $this->request() ) );
		$this->assertStringContainsString( 'Call us on 01353 999 999.', get_post( $pages[0] )->post_content );
	}

	public function test_a_new_version_never_links_to_a_page_that_was_not_written(): void {
		$pages = $this->versions();
		$state = SetupState::build( SetupStore::read() );
		// A new page is wanted, and writing stops before it.
		$state         = self::call(
			'POST',
			'/choices',
			[
				'version' => $state['version'],
				'design'  => $state['design'],
				'pages'   => [ 'p4' => true ],
			]
		)[1];
		$this->replies = [
			self::reply(
				'plan_page',
				[
					'sections' => [
						[
							'type'    => 'call_to_action',
							'tone'    => 'soft',
							'title'   => 'Fresh bread',
							'text'    => 'We bake every morning.',
							'buttons' => [
								[
									'label' => 'Our bread',
									'link'  => '/plume-page-p4/',
								],
							],
						],
					],
					'to_check' => [],
				],
				6
			),
		];
		self::call(
			'POST',
			'/pages/p1',
			[
				'again' => true,
				'hash'  => $state['pages'][0]['hash'],
			]
		);

		$request = $this->request();
		$setup   = SetupStore::read();
		$this->assertStringNotContainsString( 'plume-page-', (string) wp_json_encode( SetupState::build( $setup )['pages'][0]['links'], JSON_UNESCAPED_SLASHES ), 'The check lists no link to it.' );
		// A design is previewed before the other pages are written, with their buttons.
		$this->assertArrayHasKey( 'p4', FrameView::page( $setup, 'p1', [ 'style' => 'mosaic' ] )['links'] );
		$this->assertSame( [ 'refusal' => null ], Publisher::publish( $request ) );

		$front = (string) get_post( $pages[0] )->post_content;
		$this->assertStringContainsString( 'We bake every morning.', $front );
		$this->assertStringNotContainsString( 'plume-page-', $front );
	}

	public function test_a_page_somebody_else_has_open_stops_publishing_before_the_first_change(): void {
		$pages   = $this->versions();
		$was     = self::contents( $pages );
		$request = $this->request();
		$other   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		update_post_meta( $pages[1], '_edit_lock', time() . ':' . $other );

		$refusal = Publisher::publish( $request );

		$this->assertSame( 'locked', $refusal['refusal']['code'] );
		$this->assertStringContainsString( 'About us', $refusal['refusal']['message'] );
		$this->assertSame( $was, self::contents( $pages ) );
		$this->assertNull( SetupStore::read_record() );
	}

	public function test_what_cannot_be_put_back_now_waits_and_the_others_are_put_back(): void {
		$pages = $this->versions();
		$was   = self::contents( $pages );
		Publisher::publish( $this->request() );
		$other = self::factory()->user->create( [ 'role' => 'administrator' ] );
		update_post_meta( $pages[1], '_edit_lock', time() . ':' . $other );

		$left = Publisher::undo()['left'];

		$this->assertSame( [ 'About us' ], array_column( $left, 'title' ) );
		$this->assertNotNull( SetupStore::read_record() );
		$this->assertSame( [ $was[0], $was[2] ], self::contents( [ $pages[0], $pages[2] ] ) );

		delete_post_meta( $pages[1], '_edit_lock' );

		$this->assertSame( [], Publisher::undo()['left'] );
		$this->assertSame( $was, self::contents( $pages ) );
	}

	public function test_a_page_changed_after_publishing_stays_and_is_named(): void {
		$pages = $this->versions();
		$was   = self::contents( $pages );
		Publisher::publish( $this->request() );
		wp_update_post(
			[
				'ID'           => $pages[1],
				'post_content' => self::paragraph( 'My own words.' ),
			]
		);

		$left = Publisher::undo()['left'];

		$this->assertSame( [ 'About us' ], array_column( $left, 'title' ) );
		$this->assertSame( 'You have changed it since, so it was left. Its earlier version is in the editor.', $left[0]['reason'] );
		$this->assertStringContainsString( 'My own words.', get_post( $pages[1] )->post_content );
		$this->assertSame( [ $was[0], $was[2] ], self::contents( [ $pages[0], $pages[2] ] ) );
		$this->assertNull( SetupStore::read_record() );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function statuses(): array {
		return [
			'binned'       => [ 'trash' ],
			'made a draft' => [ 'draft' ],
		];
	}

	#[DataProvider( 'statuses' )]
	public function test_a_replaced_page_taken_offline_gets_its_words_back_and_stays_offline( string $status ): void {
		$pages = $this->versions();
		$was   = self::contents( $pages );
		Publisher::publish( $this->request() );
		if ( 'trash' === $status ) {
			wp_trash_post( $pages[1] );
		} else {
			wp_update_post(
				[
					'ID'          => $pages[1],
					'post_status' => 'draft',
				]
			);
		}

		$left = Publisher::undo()['left'];

		$this->assertSame( [ 'About us' ], array_column( $left, 'title' ) );
		$this->assertStringContainsString( 'trash' === $status ? 'in the bin' : 'a draft', $left[0]['reason'] );
		$this->assertSame( $status, get_post_status( $pages[1] ) );
		$this->assertSame( $was, self::contents( $pages ) );
		$this->assertNull( SetupStore::read_record() );
	}

	public function test_a_page_binned_while_publishing_was_cut_off_is_named_and_the_rest_can_be_put_back(): void {
		$pages   = $this->versions();
		$was     = self::contents( $pages );
		$request = $this->request();
		// Stops after the first save: the record is there and no page is changed.
		$this->assertTrue( self::stopped( 2, static fn() => Publisher::publish( $request ) ) );
		wp_trash_post( $pages[1] );

		$refusal = Publisher::publish( $this->request() );

		$this->assertSame( 'in_bin', $refusal['refusal']['code'] );
		$this->assertStringContainsString( 'About us', $refusal['refusal']['message'] );
		$this->assertSame( [], Publisher::undo()['left'] );
		$this->assertSame( $was, self::contents( $pages ) );
	}

	public function test_a_page_changed_while_publishing_was_cut_off_stays_and_is_not_said_to_be_replaced(): void {
		$pages   = $this->versions();
		$request = $this->request();
		$this->assertTrue( self::stopped( 2, static fn() => Publisher::publish( $request ) ) );
		// The first page to be written over: Contact.
		wp_update_post(
			[
				'ID'           => $pages[2],
				'post_content' => self::paragraph( 'My own words.' ),
			]
		);
		$was = self::contents( $pages );

		$refusal = Publisher::publish( $this->request() );

		$this->assertSame( 'changed', $refusal['refusal']['code'] );
		$this->assertStringContainsString( 'Contact', $refusal['refusal']['message'] );
		$this->assertSame( [], Publisher::undo()['left'] );
		$this->assertSame( $was, self::contents( $pages ) );
	}

	public function test_putting_back_with_the_drafts_binned_never_bins_a_page_that_was_there(): void {
		$pages = $this->versions();
		Publisher::publish( $this->request() );

		Publisher::undo( null, true );

		$this->assertSame( [ 'publish', 'publish', 'publish' ], array_map( 'get_post_status', $pages ) );
	}

	public function test_no_second_new_look_while_the_first_can_still_be_put_back(): void {
		$this->versions();
		Publisher::publish( $this->request() );
		SetupStore::delete();

		$this->assertSame( 'not_put_back', SiteSetup::start_refusal()['code'] );
		$this->assertSame( 'not_put_back', self::call( 'POST', '/read' )[1]['refusal']['code'] );
	}

	public function test_the_screen_shows_a_page_as_it_is_today_and_as_it_would_be(): void {
		$this->versions();

		$new   = (string) wp_json_encode( self::call( 'GET', '/preview/p2' )[1] );
		$today = (string) wp_json_encode( self::call( 'GET', '/preview/p2', [ 'today' => '1' ] )[1] );

		$this->assertStringContainsString( 'We bake every morning.', $new );
		$this->assertStringNotContainsString( 'family bakery in Ely', $new );
		$this->assertStringContainsString( 'family bakery in Ely', $today );
	}

	/**
	 * @return array<string, array{0: int, 1: int}>
	 */
	public static function lengths(): array {
		return [
			'a short page' => [ 1500, 10 ],
			'a longer one' => [ 4000, 12 ],
			'the longest'  => [ 9000, 17 ],
			'longer still' => [ 30000, 17 ],
		];
	}

	#[DataProvider( 'lengths' )]
	public function test_a_longer_page_costs_more_to_write_again( int $bytes, int $high ): void {
		$id = (int) self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => self::paragraph( str_repeat( 'a', $bytes ) ),
			]
		);

		$this->assertSame(
			[
				'low'  => 6,
				'high' => $high,
			],
			PageWriter::version_estimate( $id )
		);
	}

	public function test_a_page_that_can_no_longer_be_written_over_says_so_on_the_check(): void {
		$pages   = $this->versions();
		$request = $this->request();
		update_post_meta( $pages[1], '_elementor_edit_mode', 'builder' );
		update_post_meta( $pages[1], '_elementor_data', '[{"id":"a"}]' );

		$this->assertSame( 'page_builder', Publisher::publish( $request )['refusal']['code'] );

		$state = SetupState::build( SetupStore::read() );
		$this->assertSame( 'This page is made with Elementor, so it was left as it is.', $state['pages'][1]['problem'] );
		$this->assertSame( '', $state['pages'][0]['problem'] );
	}

	public function test_a_page_thrown_away_after_the_check_is_named(): void {
		$pages   = $this->versions();
		$request = $this->request();
		wp_trash_post( $pages[1] );

		$got = Publisher::publish( $request );

		$this->assertSame( 'plume_setup_redraw', $got->get_error_code() );
		$this->assertStringContainsString( 'About us', $got->get_error_message() );
	}

	public function test_unsaved_work_is_said_to_have_stopped_everything(): void {
		$pages   = $this->versions();
		$request = $this->request();
		// An autosave counts only when it is later than the page, and both would fall in one second.
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => '2020-01-01 00:00:00' ], [ 'ID' => $pages[1] ] );
		clean_post_cache( $pages[1] );
		wp_create_post_autosave(
			[
				'post_ID'      => $pages[1],
				'post_type'    => 'page',
				'post_content' => 'Half typed.',
				'post_title'   => 'About us',
			]
		);

		$got = Publisher::publish( $request );

		$this->assertSame( 'About us: This page has changes that are not saved yet, so nothing was published yet.', $got['refusal']['message'] );
	}
}
