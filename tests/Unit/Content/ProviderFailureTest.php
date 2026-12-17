<?php
/**
 * Unit tests for the provider failure mapping.
 *
 * @package Plume\Tests\Unit\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Content;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Content\ProviderFailure;
use Plume\Providers\HttpTimeout;
use Plume\Providers\ProviderException;

/**
 * Covers how a failed provider call is described to a person.
 *
 * @since NEXT_VERSION
 */
class ProviderFailureTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_describe_marks_out_of_credits_as_429(): void {
		$e = new ProviderException( 'No credits', 'plume', 429, [], null, 'rate_limit_exceeded' );

		$this->assertSame( [ 'No credits', 'rate_limit_exceeded', 429 ], ProviderFailure::describe( $e ) );
	}

	public function test_describe_marks_a_missing_key_as_422(): void {
		$e = new ProviderException( 'Add a key', 'claude', 0, [], null, 'provider_key_missing' );

		$this->assertSame( [ 'Add a key', 'provider_key_missing', 422 ], ProviderFailure::describe( $e ) );
	}

	public function test_describe_marks_a_timeout_as_502(): void {
		$e = new ProviderException( 'slow', 'claude', 0, [], null, HttpTimeout::ERROR_CODE );

		$out = ProviderFailure::describe( $e );

		$this->assertSame( HttpTimeout::ERROR_CODE, $out[1] );
		$this->assertSame( 502, $out[2] );
	}

	public function test_describe_treats_other_provider_errors_as_502_and_the_rest_as_500(): void {
		$provider = ProviderFailure::describe( new ProviderException( 'Odd', 'claude', 503 ) );
		$other    = ProviderFailure::describe( new \RuntimeException( 'boom' ) );

		$this->assertSame( [ 'Odd', 'provider_error', 502 ], $provider );
		$this->assertSame( 'unexpected_error', $other[1] );
		$this->assertSame( 500, $other[2] );
		$this->assertStringNotContainsString( 'boom', $other[0], 'An unexpected error never shows its text.' );
	}

	/**
	 * @dataProvider lane_codes
	 * @param string $code   The lane's code.
	 * @param int    $status Status the failure is described with.
	 */
	public function test_describe_passes_the_background_lane_codes_on( string $code, int $status ): void {
		$e = new ProviderException( 'Plume text', 'claude', 0, [], null, $code );

		$this->assertSame( [ 'Plume text', $code, $status ], ProviderFailure::describe( $e ) );
	}

	/**
	 * @return array<string, array{string, int}>
	 */
	public static function lane_codes(): array {
		return [
			'allowance used up' => [ 'background_budget_exhausted', 429 ],
			'run limit'         => [ 'background_run_limit', 429 ],
			'runs limit'        => [ 'background_runs_limit', 429 ],
			'busy'              => [ 'background_busy', 503 ],
			'unavailable'       => [ 'background_unavailable', 503 ],
		];
	}
}
