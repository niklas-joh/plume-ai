<?php
/**
 * Integration tests: what the screen, the card and the personal data tools are told once there are
 * drafts and a published site.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\PageKit\SectionKit;
use Plume\Pro\SiteSetup\SetupState;
use Plume\Pro\SiteSetup\Publisher;
use Plume\Pro\Core\Plugin;
use Plume\Pro\SiteSetup\SetupPrivacy;
use Plume\Pro\SiteSetup\SetupStore;
use Plume\Pro\SiteSetup\SiteSetup;

/**
 * Through the routes, in Twenty Twenty-Five.
 *
 * @group integration
 */
class SetupStateTest extends SetupTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->use_block_theme();
	}

	private static function call( string $method, string $path = '', array $params = [] ): array {
		$request = new \WP_REST_Request( $method, '/plume-pro/v1/site-setup' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		$response = rest_get_server()->dispatch( $request );

		return [ $response->get_status(), (array) json_decode( (string) wp_json_encode( rest_get_server()->response_to_data( $response, false ) ), true ) ];
	}

	public function test_from_drafts_to_live_and_back_through_the_routes(): void {
		$administrator = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $administrator );
		$this->editor = $administrator;
		$this->written_setup();

		$state = self::call( 'GET' )[1];
		$this->assertSame( SectionKit::LOOKS, array_keys( $state['previews'] ) );
		$this->assertStringContainsString( 'plume_look=', $state['designs'][0]['preview'] );
		$this->assertStringContainsString( '?plume_pro_site_setup=p1&', $state['pages'][0]['frame_url'] );
		$this->assertNull( $state['menu'] );
		$this->assertStringContainsString( 'plume_sample=clear', $state['sample'] );
		$this->assertStringContainsString( 'Words of Home', self::call( 'GET', '/preview/p1', [ 'look' => 'mosaic' ] )[1]['html'] );

		$state = self::call( 'POST', '/drafts', [ 'version' => 0 ] )[1];
		$this->assertSame( 'check', $state['step'] );
		$this->assertFalse( $state['drafts_stale'] );
		$this->assertTrue( $state['footer_examples'] );
		$this->assertTrue( $state['front']['ticked'] );
		$this->assertSame( 'none', $state['menu']['status'] );
		$this->assertSame( [ 'Get in touch', 'About us' ], array_column( $state['pages'][0]['links'], 'words' ) );

		$publish        = [
			'version' => $state['version'],
			'hashes'  => array_column( $state['pages'], 'hash', 'name' ),
		];
		[ $status, $state ] = self::call( 'POST', '/publish', $publish );
		$this->assertSame( 200, $status );
		$this->assertSame( 'live', $state['step'] );
		$this->assertSame( [ true, true, true ], array_column( $state['record']['pages'], 'live' ) );
		$this->assertTrue( $state['can']['undo'] );
		// What the screen says putting back changes. This menu is a list of pages, so it has no links to take out.
		$this->assertSame( [ true, false, false ], [ $state['record']['front'], $state['record']['menu'], $state['record']['sample'] ] );
		$this->assertSame( 'Your new site is live', SiteSetup::card()['title'] );

		self::call( 'POST', '/hide' );
		$this->assertNull( SiteSetup::card() );

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$other = self::call( 'GET' )[1];
		$this->assertFalse( $other['mine'] );
		$this->assertFalse( $other['can']['undo'] );
		$this->assertSame( 403, self::call( 'POST', '/undo' )[0] );

		wp_set_current_user( $administrator );
		[ $status, $state ] = self::call( 'POST', '/undo', [ 'version' => $state['version'] ] );
		$this->assertSame( 200, $status );
		$this->assertSame( [], $state['left'] );
		$this->assertNull( $state['record'] );
		$this->assertSame( 'business', $state['step'] );
	}

	public function test_the_published_record_is_exported_kept_without_the_person_and_removed_with_the_plugin(): void {
		$request = $this->checked_setup();
		\Plume\Pro\SiteSetup\Publisher::publish( $request );
		$email = get_userdata( $this->editor )->user_email;

		$this->assertContains( 'plume-pro-site-setup-published', array_column( SetupPrivacy::export( $email )['data'], 'item_id' ) );

		SetupPrivacy::erase( $email );
		$this->assertNull( SetupStore::read() );
		$this->assertSame( 0, SetupStore::read_record()['user'] );

		Plugin::uninstall();
		wp_cache_flush();
		$this->assertNull( SetupStore::read_record() );
	}

	public function test_the_screen_is_told_while_another_request_is_publishing(): void {
		$this->use_block_theme();
		$request = $this->checked_setup();
		$seen    = null;
		add_action(
			'transition_post_status',
			static function ( string $to, string $from ) use ( &$seen ): void {
				if ( 'publish' === $to && 'publish' !== $from ) {
					$seen ??= SetupState::build( SetupStore::read() );
				}
			},
			10,
			2
		);

		Publisher::publish( $request );

		$this->assertTrue( $seen['publishing'] );
		$this->assertFalse( $seen['record']['done'] );
		$this->assertFalse( SetupState::build( SetupStore::read() )['publishing'] );
	}

	public function test_the_state_names_its_set_up_so_that_an_old_screen_can_tell_a_new_one(): void {
		$this->assertSame( '', SetupState::build( null )['id'] );
		$setup = $this->stored();
		$this->assertSame( $setup['id'], SetupState::build( $setup )['id'] );
	}

}
