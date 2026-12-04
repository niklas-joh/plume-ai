<?php
/**
 * Tests for Plume's one point of contact with the WordPress AI Client.
 *
 * @package Plume\Tests\Unit\Providers\WordPressAi
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers\WordPressAi;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\WordPressAi\Client;

/**
 * The builder core's `wp_ai_client_prompt()` hands back.
 *
 * Static state rather than instance state, because the production code asks for a
 * fresh builder each time and the test still needs to steer the one it gets.
 *
 * phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
 * phpcs:disable Squiz.Commenting.FunctionComment.Missing
 *
 * @since NEXT_VERSION
 */
final class BuilderDouble {

	/** @var mixed True, false, or a Throwable the support check should raise. */
	public static $supported = true;

	public static function reset(): void {
		self::$supported = true;
	}

	public function is_supported_for_image_generation(): bool {
		if ( self::$supported instanceof \Throwable ) {
			throw self::$supported;
		}
		return (bool) self::$supported;
	}

}

// phpcs:enable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
// phpcs:enable Squiz.Commenting.FunctionComment.Missing

/**
 * The Client decides whether Plume talks to core's AI Client at all, so what makes
 * it say yes, and what must never make it raise, are pinned here.
 *
 * @since NEXT_VERSION
 */
class ClientTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		BuilderDouble::reset();

		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_ai_client_prompt' )->alias( static fn( $prompt = null ) => new BuilderDouble() );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Availability follows the builder's own support check.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_availability_follows_the_support_check(): void {
		$this->assertTrue( Client::is_available() );

		BuilderDouble::$supported = false;

		$this->assertFalse( Client::is_available() );
	}

	/**
	 * A support check that raises answers false rather than propagating.
	 *
	 * The SDK's own check catches only InvalidArgumentException, so anything else
	 * escapes it. An availability check that can throw is not an availability check.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_raising_support_check_is_not_available(): void {
		BuilderDouble::$supported = new \RuntimeException( 'boom' );

		$this->assertFalse( Client::is_available() );
	}

}
