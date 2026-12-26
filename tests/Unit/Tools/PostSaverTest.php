<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Content\ContentNormaliser;
use Plume\Tools\PostSaver;
use PHPUnit\Framework\TestCase;

/**
 * The one mapping onto wp_insert_post() that chat writes through.
 *
 * @see PostSaver
 */
class PostSaverTest extends TestCase {

	private const BLOCKS = "<!-- wp:paragraph -->\n<p>Body.</p>\n<!-- /wp:paragraph -->";

	/** @var array<int, array<string, mixed>> */
	private array $inserted = [];

	/** @var array<int, array<int, mixed>> */
	private array $insert_args = [];

	/** @var mixed */
	private $insert_result = 42;

	/** @var string[] */
	private array $kses_seen = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'has_blocks' )->alias( static fn( $content ) => str_contains( (string) $content, '<!-- wp:' ) );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'wp_kses_post' )->alias(
			function ( $html ) {
				$this->kses_seen[] = $html;
				return $html;
			}
		);
		Functions\when( 'wp_insert_post' )->alias(
			function ( array $data, $wp_error = false ) {
				$this->inserted[]    = $data;
				$this->insert_args[] = [ $data, $wp_error ];
				return $this->insert_result;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_content_passes_block_markup_through_and_runs_kses_once(): void {
		$this->assertSame( self::BLOCKS, ( new PostSaver() )->content( self::BLOCKS ) );
		$this->assertSame( [ self::BLOCKS ], $this->kses_seen );
	}

	public function test_content_of_blank_text_is_empty(): void {
		$this->assertSame( '', ( new PostSaver() )->content( '  ' ) );
	}

	public function test_content_normalises_first_and_sanitises_last(): void {
		$tagging = new class() extends ContentNormaliser {
			public function normalise( string $content ): string {
				return 'N:' . $content;
			}
		};

		$this->assertSame( 'N:x', ( new PostSaver( $tagging ) )->content( 'x' ) );
		$this->assertSame( [ 'N:x' ], $this->kses_seen, 'kses must see the normalised text, once.' );
	}

	public function test_insert_sends_exactly_five_fields_for_a_draft_and_asks_for_a_wp_error(): void {
		$id = ( new PostSaver() )->insert( 'T', 'C', 'draft', 'post', 3 );

		$this->assertSame( 42, $id );
		$saved = $this->inserted[0];
		ksort( $saved );
		$this->assertSame(
			[
				'post_author'  => 3,
				'post_content' => 'C',
				'post_status'  => 'draft',
				'post_title'   => 'T',
				'post_type'    => 'post',
			],
			$saved
		);
		$this->assertTrue( $this->insert_args[0][1], 'wp_insert_post must be asked to return a WP_Error.' );
	}

	public function test_insert_sends_both_dates_only_for_a_scheduled_post(): void {
		$dates = [
			'post_date'     => '2030-01-01 10:00:00',
			'post_date_gmt' => '2030-01-01 09:00:00',
		];

		( new PostSaver() )->insert( 'T', 'C', 'future', 'post', 3, $dates );
		$this->assertSame( '2030-01-01 10:00:00', $this->inserted[0]['post_date'] );
		$this->assertSame( '2030-01-01 09:00:00', $this->inserted[0]['post_date_gmt'] );

		( new PostSaver() )->insert( 'T', 'C', 'draft', 'post', 3, $dates );
		$this->assertArrayNotHasKey( 'post_date', $this->inserted[1], 'A draft ignores dates it was handed.' );
		$this->assertArrayNotHasKey( 'post_date_gmt', $this->inserted[1] );
	}

	public function test_insert_returns_the_wp_error_it_was_given_unchanged(): void {
		$failure             = new \WP_Error( 'db', 'x' );
		$this->insert_result = $failure;

		$this->assertSame( $failure, ( new PostSaver() )->insert( 'T', 'C', 'draft', 'post', 3 ) );
	}

	public function test_insert_has_no_gate_of_its_own(): void {
		$asked = [];
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( &$asked ) {
				$asked[] = $key;
				return false;
			}
		);
		Functions\when( 'user_can' )->justReturn( false );

		$this->assertSame( 42, ( new PostSaver() )->insert( 'T', 'C', 'draft', 'post', 3 ) );
		$this->assertNotContains( 'plume_enable_write_tools', $asked, 'The callers own the gates, not the saver.' );
	}

	public function test_insert_slashes_the_data_because_core_unslashes_it(): void {
		( new PostSaver() )->insert( 'C:\new', 'C:\new', 'draft', 'post', 3 );

		$this->assertSame( addslashes( 'C:\new' ), $this->inserted[0]['post_title'] );
		$this->assertSame( addslashes( 'C:\new' ), $this->inserted[0]['post_content'] );
		$this->assertSame( 3, $this->inserted[0]['post_author'] );
	}

	public function test_valid_text_is_returned_unchanged(): void {
		$this->assertSame( 'Hello', PostSaver::validate_draft_text( 'Hello' ) );
	}

	public function test_non_string_is_refused(): void {
		$result = PostSaver::validate_draft_text( [ 'a' ] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'plume_invalid_content', $result->get_error_code() );
	}

	public function test_invalid_utf8_bytes_are_refused(): void {
		$result = PostSaver::validate_draft_text( "broken \xC3 bytes" );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'plume_invalid_content', $result->get_error_code() );
	}
}
