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
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Returns false on a pre-7.0 install where the core wrapper function does not exist.
	 *
	 * Run in a separate process so that `function_exists( 'wp_ai_client_prompt' )`
	 * genuinely returns false: Brain Monkey cannot un-define a global function once
	 * it has been defined in the same PHP process.
	 *
	 * @since NEXT_VERSION
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_returns_false_when_core_function_absent(): void {
		$this->assertFalse( Client::is_available() );
	}

	/**
	 * Availability follows the builder's own support check.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_availability_follows_the_support_check(): void {
		Functions\when( 'wp_ai_client_prompt' )->alias( static fn( $prompt = null ) => new BuilderDouble() );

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
	 * Both an Exception and an Error are covered on purpose. Narrowing the catch to
	 * `\Exception` would still pass the first case, so only the second pins the
	 * `\Throwable` the production code is written against.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider provide_throwables
	 * @param \Throwable $raised What the support check raises.
	 */
	public function test_a_raising_support_check_is_not_available( \Throwable $raised ): void {
		Functions\when( 'wp_ai_client_prompt' )->alias( static fn( $prompt = null ) => new BuilderDouble() );

		BuilderDouble::$supported = $raised;

		$this->assertFalse( Client::is_available() );
	}

	/**
	 * Throwables the support check might raise.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: \Throwable}>
	 */
	public static function provide_throwables(): array {
		return [
			'an exception' => [ new \RuntimeException( 'boom' ) ],
			'an error'     => [ new \TypeError( 'boom' ) ],
		];
	}

}
