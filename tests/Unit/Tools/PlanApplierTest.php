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

	// -------------------------------------------------------------------------
	// Update plan: changes made during the review
	// -------------------------------------------------------------------------

	/** A field the person may not write is left out of both fingerprints, or every approval would be refused. */
	public function test_the_review_and_the_approval_ask_about_fields_for_the_same_person_and_post(): void {
		Functions\when( 'get_post' )->justReturn( $this->post() );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		$writer = $this->createMock( PostWriter::class );
		$writer->method( 'resolve_post_fields' )->willReturn( [] );
		$writer->method( 'update' )->willReturn( [ 'post_id' => 7, 'updated' => true ] );
		$writer->expects( $this->exactly( 2 ) )->method( 'resolve_meta' )
			->with( $this->anything(), 'post', 5, 7 )
			->willReturn( [ 'write' => [], 'skipped' => [] ] );
		$applier = new PlanApplier( $writer );
		$plan    = [ 'plan_type' => 'update', 'post_id' => 7 ];

		$plan['seen_state'] = $applier->preview( $plan, 5 )['seen_state'];
		$result             = $applier->apply( $plan, 5 );

		$this->assertArrayNotHasKey( 'error', $result );
	}

	public function test_apply_refuses_when_the_status_differs_from_the_reviewed_one(): void {
		$post = $this->post();
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_post_status_object' )->justReturn( (object) [ 'label' => 'Draft' ] );
		$writer = $this->make_writer();
		$writer->expects( $this->never() )->method( 'update' );
		$applier = new PlanApplier( $writer );
		$plan    = [ 'plan_type' => 'update', 'post_id' => 7 ];

		$plan['seen_state'] = $applier->preview( $plan, 1 )['seen_state'];
		$post->post_status  = 'draft';
		$result             = $applier->apply( $plan, 1 );

		$this->assertSame( PlanApplier::CODE_STATE_CHANGED, $result['code'] );
		$this->assertStringContainsString( '"Draft"', $result['error'] );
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
