<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tools\MetaAccess;
use PHPUnit\Framework\TestCase;

class MetaAccessTest extends TestCase {

	/**
	 * Arguments of every user_can() call, with the hooks that were lifted while it ran.
	 *
	 * @var array<int, array{args: array, lifted: string[]}>
	 */
	private array $checks = [];

	/**
	 * What user_can() answers.
	 *
	 * @var bool
	 */
	private bool $allowed = true;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->checks         = [];
		$this->allowed        = true;
		$GLOBALS['wp_filter'] = [];
		Functions\when( 'get_post_type' )->justReturn( 'page' );
		Functions\when( 'is_protected_meta' )->alias( static fn( string $key ) => str_starts_with( $key, '_' ) );
		Functions\when( 'user_can' )->alias(
			function ( ...$args ): bool {
				$this->checks[] = [
					'args'   => $args,
					'lifted' => $this->lifted_hooks( (string) $args[3] ),
				];
				return $this->allowed;
			}
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_filter'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Hooks of a key that currently let everyone through.
	 *
	 * @param string $key Meta key.
	 * @return string[]
	 */
	private function lifted_hooks( string $key ): array {
		$hooks = [ "auth_post_meta_{$key}", "auth_post_meta_{$key}_for_page", "auth_post_page_meta_{$key}" ];
		return array_values(
			array_filter( $hooks, static fn( string $hook ): bool => PHP_INT_MAX === has_filter( $hook, '__return_true' ) )
		);
	}

	/**
	 * Register a callback the way $wp_filter holds it.
	 *
	 * @param string   $hook          Hook name.
	 * @param callable $function      Callback.
	 * @param int      $priority      Priority.
	 * @param int      $accepted_args Accepted arguments.
	 */
	private function rule( string $hook, $function, int $priority = 10, int $accepted_args = 6 ): void {
		if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
			$GLOBALS['wp_filter'][ $hook ] = (object) [ 'callbacks' => [] ];
		}
		$GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][] = [
			'function'      => $function,
			'accepted_args' => $accepted_args,
		];
	}

	/** The rule core adds to a protected key registered without one. */
	private function core_default( string $hook ): void {
		$this->rule( $hook, '__return_false' );
	}

	public function test_an_ordinary_key_is_asked_of_wordpress_as_it_is(): void {
		$this->assertTrue( MetaAccess::may_edit( 4, 9, 'subtitle' ) );
		$this->allowed = false;
		$this->assertFalse( MetaAccess::may_edit( 4, 9, 'subtitle' ) );

		$this->assertSame( [ 4, 'edit_post_meta', 9, 'subtitle' ], $this->checks[0]['args'] );
		$this->assertSame( [], $this->checks[0]['lifted'] );
	}

	public function test_a_protected_key_without_a_rule_has_only_the_default_lifted_for_that_call(): void {
		$this->assertTrue( MetaAccess::may_edit( 4, 9, '_price' ) );

		$this->assertSame( [ 4, 'edit_post_meta', 9, '_price' ], $this->checks[0]['args'] );
		$this->assertSame( [ 'auth_post_meta__price' ], $this->checks[0]['lifted'] );
		$this->assertFalse( has_filter( 'auth_post_meta__price', '__return_true' ), 'Lifted for one call only.' );
	}

	public function test_lifting_the_default_does_not_replace_the_answer_of_wordpress(): void {
		$this->allowed = false;

		$this->assertFalse( MetaAccess::may_edit( 4, 9, '_price' ) );
	}

	public function test_the_default_alone_is_not_a_rule(): void {
		$this->core_default( 'auth_post_meta__price' );

		MetaAccess::may_edit( 4, 9, '_price' );

		$this->assertSame( [ 'auth_post_meta__price' ], $this->checks[0]['lifted'] );
	}

	public function test_the_default_of_one_post_type_is_lifted_on_that_hook(): void {
		$this->core_default( 'auth_post_meta__price_for_page' );

		MetaAccess::may_edit( 4, 9, '_price' );

		$this->assertSame( [ 'auth_post_meta__price_for_page' ], $this->checks[0]['lifted'] );
	}

	/**
	 * @dataProvider rule_hooks
	 * @param string $hook Hook that holds a real rule.
	 */
	public function test_a_rule_on_each_hook_is_left_to_decide( string $hook ): void {
		$this->rule( $hook, static fn() => false );

		MetaAccess::may_edit( 4, 9, '_price' );

		$this->assertSame( [], $this->checks[0]['lifted'] );
	}

	public static function rule_hooks(): array {
		return [
			'any post type'             => [ 'auth_post_meta__price' ],
			'one post type'             => [ 'auth_post_meta__price_for_page' ],
			'deprecated, still in core' => [ 'auth_post_page_meta__price' ],
		];
	}

	public function test_a_rule_for_the_post_type_wins_over_the_default_for_any_type(): void {
		$this->core_default( 'auth_post_meta__price' );
		$this->rule( 'auth_post_meta__price_for_page', static fn() => true );

		MetaAccess::may_edit( 4, 9, '_price' );

		$this->assertSame( [], $this->checks[0]['lifted'] );
	}

	/**
	 * @dataProvider locks
	 * @param int $priority      Priority of the callback.
	 * @param int $accepted_args Accepted arguments of the callback.
	 */
	public function test_a_refusal_that_replaced_the_default_is_a_rule( int $priority, int $accepted_args ): void {
		$this->rule( 'auth_post_meta__price', '__return_false', $priority, $accepted_args );

		MetaAccess::may_edit( 4, 9, '_price' );

		$this->assertSame( [], $this->checks[0]['lifted'] );
	}

	public static function locks(): array {
		return [
			'added with one argument'  => [ 10, 1 ],
			'added at another priority' => [ 20, 6 ],
		];
	}

	public function test_the_default_plus_another_callback_is_a_rule(): void {
		$this->core_default( 'auth_post_meta__price' );
		$this->rule( 'auth_post_meta__price', static fn( $allowed ) => $allowed, 20 );

		MetaAccess::may_edit( 4, 9, '_price' );

		$this->assertSame( [], $this->checks[0]['lifted'] );
	}

	public function test_a_refusal_on_the_deprecated_hook_is_always_a_rule(): void {
		$this->rule( 'auth_post_page_meta__price', '__return_false' );

		MetaAccess::may_edit( 4, 9, '_price' );

		$this->assertSame( [], $this->checks[0]['lifted'] );
	}

	public function test_a_revision_is_never_a_target(): void {
		Functions\when( 'get_post_type' )->justReturn( 'revision' );

		$this->assertFalse( MetaAccess::may_edit( 4, 9, 'subtitle' ) );
		$this->assertFalse( MetaAccess::may_edit( 4, 9, '_price' ) );
		$this->assertSame( [], $this->checks );
	}

	public function test_a_general_rule_still_counts_when_the_post_type_has_only_the_default(): void {
		$this->core_default( 'auth_post_meta__price_for_page' );
		$this->rule( 'auth_post_meta__price', static fn() => false );

		MetaAccess::may_edit( 4, 9, '_price' );

		$this->assertSame( [], $this->checks[0]['lifted'] );
	}

	public function test_the_lift_is_removed_when_the_check_throws(): void {
		Functions\when( 'user_can' )->alias(
			static function (): bool {
				throw new \RuntimeException( 'A capability filter failed.' );
			}
		);

		try {
			MetaAccess::may_edit( 4, 9, '_price' );
			$this->fail( 'The exception should reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertFalse( has_filter( 'auth_post_meta__price', '__return_true' ) );
		}
	}
}
