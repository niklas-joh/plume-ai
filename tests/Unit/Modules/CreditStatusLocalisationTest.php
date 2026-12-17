<?php
/**
 * Every screen that can show a credit message localises the credit status.
 *
 * @package Plume\Tests\Unit\Modules
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\GeneratorPage;
use Plume\Modules\Editor\EditorModule;
use Plume\Modules\Generator\GeneratorModule;
use Plume\Modules\Images\ImagesModule;
use Plume\Modules\Seo\SeoModule;
use Plume\Tiers\WorkerConfig;

if ( ! defined( 'PLUME_DIR' ) ) {
	define( 'PLUME_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'PLUME_URL' ) ) {
	define( 'PLUME_URL', 'http://example.test/wp-content/plugins/plume/' );
}
if ( ! defined( 'PLUME_VERSION' ) ) {
	define( 'PLUME_VERSION', '0.0.0-test' );
}

/**
 * Chat is covered by ChatPageTest, the dashboard by DashboardPageTest and the Usage
 * screen (which must not carry it) by UsageModuleTest.
 *
 * @since NEXT_VERSION
 */
class CreditStatusLocalisationTest extends TestCase {

	/** @var array<string, mixed>|null Captured plumeData payload. */
	private ?array $localised = null;

	/** @var string|false Original CLAUDE_API_KEY environment value. */
	private string|false $original_env;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		WorkerConfig::reset_memo();
		// No own Claude key, so the default provider is metered and 85% is low.
		$this->original_env = getenv( 'CLAUDE_API_KEY' );
		putenv( 'CLAUDE_API_KEY' );

		Functions\stubs(
			[
				'wp_enqueue_script'          => null,
				'wp_enqueue_style'           => null,
				'wp_set_script_translations' => true,
				'wp_create_nonce'            => 'nonce',
				'rest_url'                   => 'http://example.test/wp-json/plume/v1',
				'esc_url_raw'                => null,
				'get_bloginfo'               => 'Test site',
				'current_user_can'           => true,
				'wp_unslash'                 => null,
				'__'                         => null,
				'get_current_user_id'        => 1,
				'get_user_meta'              => '85',
				'get_transient'              => false,
				'set_transient'              => true,
				'wp_get_global_settings'     => [],
				'wp_get_registered_image_subsizes' => [],
				'wp_timezone_string'         => 'UTC',
			]
		);
		$post_type = new \WP_Post_Type();
		$post_type->cap          = (object) [
			'create_posts'  => 'edit_posts',
			'publish_posts' => 'publish_posts',
		];
		$post_type->labels       = (object) [ 'singular_name' => 'Page' ];
		$post_type->show_in_rest = true;
		$post_type->rest_base    = '';
		Functions\when( 'get_post_type_object' )->justReturn( $post_type );
		// The Generator's content type list reads this for each allowed type besides post.
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => strtolower( (string) $v ) );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'http://example.test/wp-admin/' . $path );
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => $default );
		Functions\when( 'wp_localize_script' )->alias(
			function ( string $handle, string $name, array $data ): void {
				$this->localised = $data;
			}
		);
	}

	protected function tearDown(): void {
		unset( $_GET['page'] );
		if ( false === $this->original_env ) {
			putenv( 'CLAUDE_API_KEY' );
		} else {
			putenv( 'CLAUDE_API_KEY=' . $this->original_env );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: callable, 1: string}>
	 */
	public static function screens(): array {
		return [
			'editor sidebar'         => [ [ EditorModule::class, 'enqueue_assets' ], '' ],
			'SEO'                    => [ [ SeoModule::class, 'enqueue_assets' ], 'plume-seo' ],
			'Images'                 => [ [ ImagesModule::class, 'enqueue_assets' ], 'plume-images' ],
			'Generator (module)'     => [ [ GeneratorModule::class, 'enqueue_assets' ], 'plume-generator' ],
			'Generator (admin page)' => [ [ GeneratorPage::class, 'enqueue_assets' ], '' ],
		];
	}

	/**
	 * @dataProvider screens
	 * @param callable $enqueue Enqueue callback.
	 * @param string   $page    `page` query argument the callback checks for.
	 */
	public function test_screen_localises_the_credit_status( callable $enqueue, string $page ): void {
		if ( '' !== $page ) {
			$_GET['page'] = $page;
		}

		$enqueue( 'hook' );

		$this->assertIsArray( $this->localised );
		$this->assertArrayHasKey( 'creditStatus', $this->localised );
		$this->assertSame( [ 'percent_used', 'is_low', 'reset_at' ], array_keys( $this->localised['creditStatus'] ) );
		$this->assertSame( 85, $this->localised['creditStatus']['percent_used'] );
		$this->assertTrue( $this->localised['creditStatus']['is_low'] );
	}

	/**
	 * Both Generator localisations carry the schedule flag, because the admin page's
	 * is printed last and wins: leaving it out there would hide the schedule choice.
	 */
	public function test_generator_screens_localise_whether_the_user_may_schedule(): void {
		$_GET['page'] = 'plume-generator';

		GeneratorModule::enqueue_assets( 'hook' );
		$this->assertTrue( $this->localised['canSchedule'] );
		$this->assertSame( 'UTC', $this->localised['siteTimezone'] );

		$this->localised = null;
		GeneratorPage::enqueue_assets( 'hook' );
		$this->assertTrue( $this->localised['canSchedule'] );
		$this->assertSame( 'UTC', $this->localised['siteTimezone'] );
	}

	public function test_images_screen_localises_the_look_and_sizes(): void {
		$_GET['page'] = 'plume-images';

		ImagesModule::enqueue_assets( 'hook' );

		$this->assertIsArray( $this->localised );
		$look = $this->localised['imageLook'];
		$this->assertSame( [ 'look', 'presets', 'palette', 'canChange' ], array_keys( $look ) );
		$this->assertSame(
			[
				'preset'      => '',
				'use_palette' => true,
			],
			$look['look']
		);
		$this->assertCount( 8, $look['presets'] );
		$this->assertSame( [], $look['palette'] );
		$this->assertTrue( $look['canChange'] );
		$this->assertSame( [], $this->localised['imageSizes'] );
		$this->assertSame( ImagesModule::PROMPT_MAX_LENGTH, $this->localised['promptMaxLength'] );
	}
}
