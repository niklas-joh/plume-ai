<?php
/**
 * What the tests of the new site set-up share.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Core\Connection;
use Plume\Pro\SiteSetup\Drafts;
use Plume\Pro\SiteSetup\PageWriter;
use Plume\Pro\SiteSetup\SetupStore;
use Plume\Pro\SiteSetup\SitePlan;
use Plume\Pro\SiteSetup\SiteSetup;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\WorkerConfig;

/**
 * An empty site, an editor with a licence, and the managed service's replies faked.
 */
abstract class SetupTestCase extends \WP_UnitTestCase {

	/**
	 * Replies the fake service gives, in order. A number is an HTTP failure, a callable runs first
	 * and returns one of the two. Once they run out, a small page is answered.
	 *
	 * @var array<int, mixed>
	 */
	protected array $replies = [];

	/**
	 * Bodies of the calls made.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	protected array $calls = [];

	protected int $editor = 0;

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = null;
		WorkerConfig::reset_memo();
		// The rewrite object outlives a test's rolled back options.
		$this->set_permalink_structure( '' );
		update_option( Connection::OPTION, Connection::MANAGED );
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		SiteSetup::check_licence_with( static fn(): bool => true );
		$this->editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $this->editor );
		foreach ( get_posts(
			[
				'post_type'   => 'page',
				'post_status' => 'any',
				'numberposts' => -1,
			]
		) as $page ) {
			wp_delete_post( $page->ID, true );
		}
		$this->replies = [];
		$this->calls   = [];
		add_filter( 'pre_http_request', [ $this, 'service' ], 10, 3 );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		PageWriter::cancel();
		SiteSetup::check_licence_with( null );
		parent::tear_down();
	}

	public function service( $preempt, array $args, string $url ): array {
		$reply = [];
		if ( str_ends_with( $url, '/v1/chat' ) ) {
			$this->calls[] = (array) json_decode( (string) $args['body'], true );
			$reply         = array_shift( $this->replies ) ?? self::written();
			if ( $reply instanceof \Closure ) {
				$reply = $reply();
			}
		}

		return [
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode( is_int( $reply ) ? [] : $reply ),
			'response' => [
				'code'    => is_int( $reply ) ? $reply : 200,
				'message' => 'OK',
			],
			'cookies'  => [],
		];
	}

	/**
	 * A reply that calls a tool.
	 */
	protected static function reply( string $tool, array $arguments, int $credits ): array {
		return [
			'tool_calls'      => [
				[
					'id'        => 'call_' . $credits,
					'name'      => $tool,
					'arguments' => $arguments,
				],
			],
			'credits_charged' => $credits,
		];
	}

	/**
	 * The recorded answer for one written page.
	 */
	protected static function written( string $text = 'We bake every morning.', int $credits = 6 ): array {
		return self::reply(
			'plan_page',
			[
				'sections' => [
					[
						'type'  => 'text',
						'tone'  => 'plain',
						'title' => 'Fresh bread',
						'text'  => $text,
					],
				],
				'to_check' => [],
			],
			$credits
		);
	}

	/**
	 * The recorded answer for the plan of a bakery.
	 */
	protected static function planned( int $credits = 2 ): array {
		return self::reply(
			'answer',
			[
				'business'  => 'Bakery',
				'summary'   => 'Bring people into the shop.',
				'questions' => [ 'offer', 'first_step', 'prices' ],
				'pages'     => [
					[
						'kind'    => 'home',
						'title'   => 'Home',
						'purpose' => 'Say hello.',
					],
					[
						'kind'    => 'about',
						'title'   => 'About',
						'purpose' => 'Who bakes.',
					],
					[
						'kind'    => 'contact',
						'title'   => 'Contact',
						'purpose' => 'Find us.',
					],
				],
			],
			$credits
		);
	}

	/**
	 * A stored set-up with the bakery's three pages planned (p1 Home, p2 About, p3 Contact).
	 *
	 * @param array<string, mixed> $change Fields to change.
	 */
	protected function stored( array $change = [] ): array {
		$setup             = SetupStore::blank( $this->editor );
		$setup['sentence'] = 'A bakery in town.';
		foreach ( [ 'home', 'about', 'contact' ] as $kind ) {
			$setup = SitePlan::with_page( $setup, $kind, ucfirst( $kind ), 'For visitors.' );
		}
		$setup = array_replace( $setup, $change );
		SetupStore::save( $setup );

		return $setup;
	}

	/**
	 * A stored set-up whose three pages are written, each with a button to Contact and to About.
	 *
	 * @param array<string, mixed> $change Fields to change.
	 */
	protected function written_setup( array $change = [] ): array {
		$setup = $this->stored();
		foreach ( $setup['pages'] as $name => $page ) {
			$setup['pages'][ $name ]['state']    = 'written';
			$setup['pages'][ $name ]['sections'] = [
				[
					'type'    => 'call_to_action',
					'tone'    => 'soft',
					'title'   => 'Words of ' . $page['title'],
					'text'    => 'We bake every morning.',
					'buttons' => [
						[
							'label' => 'Get in touch',
							'link'  => '/plume-page-p3/',
						],
						[
							'label' => 'About us',
							'link'  => '/plume-page-p2/',
						],
					],
				],
			];
		}
		$setup = array_replace(
			$setup,
			[
				'step'   => 'pages',
				'design' => 'clear',
			],
			$change
		);
		SetupStore::save( $setup );

		return $setup;
	}

	/**
	 * The written set-up with drafts, as the person who has just checked it. An administrator,
	 * because the front page and the menu need one.
	 *
	 * @return array<string, mixed> What a publish request holds.
	 */
	protected function checked_setup( array $change = [] ): array {
		$this->editor = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->editor );
		$this->written_setup( $change );
		Drafts::make( 0 );

		return $this->publish_request();
	}

	protected function publish_request(): array {
		$setup = SetupStore::read();

		return [
			'version'     => $setup['version'],
			'hashes'      => array_map( static fn( array $page ): string => md5( (string) get_post_field( 'post_content', $page['post_id'], 'raw' ) ), $setup['pages'] ),
			'front'       => null,
			'menu'        => null,
			'sample_page' => null,
			'gaps_seen'   => false,
		];
	}

	protected function use_block_theme(): void {
		switch_theme( 'twentytwentyfive' );
		_register_theme_block_patterns();
	}

	/**
	 * @param string[] $locations Menu locations the theme registers.
	 */
	protected function use_classic_theme( array $locations ): void {
		register_theme_directory( dirname( __DIR__, 2 ) . '/fixtures/themes' );
		wp_clean_themes_cache();
		switch_theme( 'plume-classic-test' );
		foreach ( array_keys( get_registered_nav_menus() ) as $registered ) {
			unregister_nav_menu( $registered );
		}
		foreach ( $locations as $location ) {
			register_nav_menu( $location, $location );
		}
	}

	/**
	 * Unsaved changes of a page, as the editor keeps them while somebody types.
	 */
	protected function autosave( int $post_id ): int {
		global $wpdb;
		$revision = (int) _wp_put_post_revision(
			[
				'ID'           => $post_id,
				'post_content' => 'Half typed.',
			],
			true
		);
		$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ], [ 'ID' => $revision ] );
		clean_post_cache( $revision );

		return $revision;
	}
}
