<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tools\PlanApplier;
use Plume\Tools\PostWriter;
use PHPUnit\Framework\TestCase;

class PlanApplierTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) abs( (int) $v ) );
		Functions\when( 'sanitize_key' )->alias(
			static fn( string $v ): string => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $v ) )
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function make_writer( array $fields = [], array $meta = [] ): PostWriter {
		$writer = $this->createMock( PostWriter::class );
		$writer->method( 'resolve_post_fields' )->willReturn( $fields );
		$writer->method( 'resolve_meta' )->willReturn(
			[ 'write' => $meta, 'skipped' => [] ]
		);
		return $writer;
	}

	private function post( array $overrides = [] ): object {
		return (object) array_merge(
			[
				'ID'           => 7,
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_content' => 'Old body',
			],
			$overrides
		);
	}

	// -------------------------------------------------------------------------
	// SEO plan
	// -------------------------------------------------------------------------

	public function test_preview_returns_error_for_seo_plan_without_touching_post_writer(): void {
		$writer = $this->createMock( PostWriter::class );
		$writer->expects( $this->never() )->method( 'resolve_post_fields' );
		$writer->expects( $this->never() )->method( 'resolve_meta' );
		$applier = new PlanApplier( $writer );

		$result = $applier->preview( [ 'plan_type' => 'seo', 'post_id' => 1 ], 1 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame( PlanApplier::CODE_FAILED, $result['code'] );
	}

	// -------------------------------------------------------------------------
	// Create plan
	// -------------------------------------------------------------------------

	public function test_preview_create_plan_with_no_post_type_returns_no_error(): void {
		// No 'post_type' key — plan_to_tool_args() defaults to 'post'.
		$plan   = [ 'title' => 'Hello', 'content' => 'Body' ];
		$result = ( new PlanApplier( $this->make_writer() ) )->preview( $plan, 1 );

		$this->assertNull( $result['post'] );
		$this->assertSame( [], $result['changes'] );
		$this->assertSame( [], $result['skipped'] );
	}

	// -------------------------------------------------------------------------
	// Update plan — no base_hash
	// -------------------------------------------------------------------------

	public function test_preview_update_with_no_base_hash_still_checks_post_existence(): void {
		// stale_error() returns null immediately when base_hash is absent;
		// preview() must still call get_post() to verify the post exists.
		Functions\when( 'get_post' )->justReturn( $this->post() );
		Functions\when( 'user_can' )->justReturn( true );

		$result = ( new PlanApplier( $this->make_writer() ) )->preview(
			[ 'plan_type' => 'update', 'post_id' => 7 ],
			1
		);

		$this->assertSame( 'post', $result['post']['type'] );
		$this->assertArrayHasKey( 'changes', $result );
	}

	public function test_preview_update_with_no_base_hash_returns_gone_error_when_post_is_missing(): void {
		Functions\when( 'get_post' )->justReturn( null );

		$result = ( new PlanApplier( $this->make_writer() ) )->preview(
			[ 'plan_type' => 'update', 'post_id' => 7 ],
			1
		);

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame( PlanApplier::CODE_POST_GONE, $result['code'] );
	}

	public function test_preview_checks_fields_against_the_person_and_the_post(): void {
		Functions\when( 'get_post' )->justReturn( $this->post() );
		Functions\when( 'user_can' )->justReturn( true );
		$writer = $this->createMock( PostWriter::class );
		$writer->expects( $this->once() )->method( 'resolve_meta' )
			->with( $this->anything(), 'post', 3, 7 )
			->willReturn( [ 'write' => [], 'skipped' => [] ] );

		( new PlanApplier( $writer ) )->preview( [ 'plan_type' => 'update', 'post_id' => 7 ], 3 );
	}

	public function test_preview_of_a_new_post_has_no_post_to_check_fields_against(): void {
		$writer = $this->createMock( PostWriter::class );
		$writer->expects( $this->once() )->method( 'resolve_meta' )
			->with( $this->anything(), 'post', 3, 0 )
			->willReturn( [ 'write' => [], 'skipped' => [] ] );

		( new PlanApplier( $writer ) )->preview( [ 'title' => 'Hello', 'content' => 'Body' ], 3 );
	}

	// -------------------------------------------------------------------------
	// Update plan — user_can check
	// -------------------------------------------------------------------------

	public function test_preview_returns_error_when_user_cannot_edit_post(): void {
		Functions\when( 'get_post' )->justReturn( $this->post() );
		Functions\when( 'user_can' )->justReturn( false );

		$result = ( new PlanApplier( $this->make_writer() ) )->preview(
			[ 'plan_type' => 'update', 'post_id' => 7 ],
			99
		);

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame( PlanApplier::CODE_FAILED, $result['code'] );
	}

	public function test_apply_refuses_seo_details_for_a_post_type_that_is_no_longer_allowed(): void {
		Functions\when( 'get_post' )->justReturn( $this->post( [ 'post_type' => 'product' ] ) );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => $default );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\expect( 'update_post_meta' )->never();
		Functions\expect( 'wp_update_post' )->never();

		$result = ( new PlanApplier( $this->make_writer() ) )->apply( [ 'plan_type' => 'seo', 'post_id' => 7, 'excerpt' => 'E' ], 1 );

		$this->assertSame( PlanApplier::CODE_FAILED, $result['code'] );
		$this->assertSame( 'Post type not permitted. It can be allowed in Plume Settings, under What Plume can work on.', $result['error'] );
	}
}
