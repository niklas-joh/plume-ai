<?php
/**
 * A tiny stand-in for WordPress options and transients, and for a run's context, for Plume Pro's unit tests.
 *
 * @package Plume\Pro\Tests\Unit\Skills
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Skills;

use Brain\Monkey\Functions;
use Plume\Runs\RunContext;

/**
 * Holds options and transients in arrays, and a RunContext whose three drafting methods, `state()`
 * and `call()` are replaced with answers the test chooses. The real RunContext is final, so its
 * methods are replaced with Patchwork (as the other Plume Pro tests do for the Extension API).
 *
 * @since NEXT_VERSION
 */
final class FakeSite {

	/**
	 * Options by name.
	 *
	 * @var array<string,mixed>
	 */
	public array $options = [];

	/**
	 * Transients by name.
	 *
	 * @var array<string,mixed>
	 */
	public array $transients = [];

	/**
	 * Every call the skill made on the context, as [ method, args ].
	 *
	 * @var array<int,array{0:string,1:array<int,mixed>}>
	 */
	public array $calls = [];

	/**
	 * What state() returns.
	 *
	 * @var array<string,mixed>
	 */
	public array $state = [];

	/**
	 * What free_days() returns.
	 *
	 * @var string[]
	 */
	public array $free_days = [];

	/**
	 * What ideas() returns.
	 *
	 * @var array<string,mixed>
	 */
	public array $ideas = [];

	/**
	 * What draft() returns, one answer per call, the last one repeating.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $drafts = [ [ 'content' => 'Body' ] ];

	/**
	 * Whether the installed Plume AI offers `background.batch`.
	 *
	 * @var bool
	 */
	public bool $batch = true;

	/**
	 * Whether this copy of Plume AI has the batch methods at all.
	 *
	 * @var bool
	 */
	public bool $has_batch_methods = false;

	/**
	 * What submit_ideas() returns, one answer per call, the last one repeating. A real batch job answers with `job`.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $submit_ideas = [ [ 'use_sync' => true ] ];

	/**
	 * What submit_draft() returns, one answer per call, the last one repeating.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $submit_drafts = [ [ 'use_sync' => true ] ];

	/**
	 * What collect_ideas() returns, one answer per call, the last one repeating.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $collect_ideas = [ [ 'pending' => true, 'retry_after' => 180 ] ];

	/**
	 * What collect_draft() returns, one answer per call, the last one repeating.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $collect_drafts = [ [ 'pending' => true, 'retry_after' => 180 ] ];

	/**
	 * What call() returns, one answer per call, the last one repeating.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $writes = [ [ 'proposed' => true, 'proposal_id' => 1 ] ];

	/**
	 * The context to hand to the skill.
	 *
	 * @var RunContext
	 */
	public RunContext $context;

	/**
	 * Skip a test when the copy of Plume AI under test predates the skill contract (the "Pro against released
	 * free" job), because the skill classes cannot load without it.
	 *
	 * @return void
	 */
	public static function skip_unless_contract(): void {
		if ( ! interface_exists( \Plume\Runs\StepHandler::class ) || ! class_exists( RunContext::class ) ) {
			\PHPUnit\Framework\TestCase::markTestSkipped( 'This copy of Plume AI predates the background skill contract.' );
		}
	}

	/**
	 * Skip a test of the batch path when the copy of Plume AI under test predates `background.batch`.
	 *
	 * @return void
	 */
	public static function skip_unless_batch(): void {
		if ( ! class_exists( RunContext::class ) || ! method_exists( RunContext::class, 'submit_ideas' ) ) {
			\PHPUnit\Framework\TestCase::markTestSkipped( 'This copy of Plume AI predates batch jobs.' );
		}
	}

	/**
	 * Stub the WordPress functions and replace the context's methods.
	 */
	public function __construct() {
		$self = $this;

		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $self->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			static function ( $name, $value ) use ( $self ) {
				$self->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'add_option' )->alias(
			static function ( $name, $value ) use ( $self ) {
				if ( array_key_exists( $name, $self->options ) ) {
					return false;
				}
				$self->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			static function ( $name ) use ( $self ) {
				unset( $self->options[ $name ] );
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( static fn( $name ) => $self->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			static function ( $name, $value ) use ( $self ) {
				$self->transients[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			static function ( $name ) use ( $self ) {
				unset( $self->transients[ $name ] );
				return true;
			}
		);
		Functions\when( 'wp_generate_password' )->justReturn( 'token123' );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $value ) => trim( strip_tags( (string) $value ) ) );
		Functions\when( 'is_wp_error' )->alias( static fn( $value ) => $value instanceof \WP_Error );

		if ( ! class_exists( RunContext::class ) ) {
			// Only the options and transients are needed by tests that never run a step.
			return;
		}

		$this->context = ( new \ReflectionClass( RunContext::class ) )->newInstanceWithoutConstructor();

		\Patchwork\redefine( RunContext::class . '::state', fn() => $self->state );
		\Patchwork\redefine(
			RunContext::class . '::free_days',
			function ( int $max ) use ( $self ) {
				$self->calls[] = [ 'free_days', [ $max ] ];
				return $self->free_days;
			}
		);
		\Patchwork\redefine(
			RunContext::class . '::ideas',
			function ( array $days ) use ( $self ) {
				$self->calls[] = [ 'ideas', [ $days ] ];
				return $self->ideas;
			}
		);
		\Patchwork\redefine(
			RunContext::class . '::draft',
			function ( string $title, string $angle = '' ) use ( $self ) {
				$self->calls[] = [ 'draft', [ $title, $angle ] ];
				return $self->next_answer( $self->drafts, 'draft' );
			}
		);
		$self->has_batch_methods = method_exists( RunContext::class, 'submit_ideas' );
		$self->batch             = $self->has_batch_methods;
		if ( $self->has_batch_methods ) {
			\Patchwork\redefine(
				RunContext::class . '::submit_ideas',
				function ( array $days ) use ( $self ) {
					$self->calls[] = [ 'submit_ideas', [ $days ] ];
					return $self->next_answer( $self->submit_ideas, 'submit_ideas' );
				}
			);
			\Patchwork\redefine(
				RunContext::class . '::submit_draft',
				function ( string $title, string $angle = '' ) use ( $self ) {
					$self->calls[] = [ 'submit_draft', [ $title, $angle ] ];
					return $self->next_answer( $self->submit_drafts, 'submit_draft' );
				}
			);
			\Patchwork\redefine(
				RunContext::class . '::collect_ideas',
				function ( string $job, array $days ) use ( $self ) {
					$self->calls[] = [ 'collect_ideas', [ $job, $days ] ];
					return $self->next_answer( $self->collect_ideas, 'collect_ideas' );
				}
			);
			\Patchwork\redefine(
				RunContext::class . '::collect_draft',
				function ( string $job ) use ( $self ) {
					$self->calls[] = [ 'collect_draft', [ $job ] ];
					return $self->next_answer( $self->collect_drafts, 'collect_draft' );
				}
			);
		}
		\Patchwork\redefine(
			\Plume\Extension\Api::class . '::supports',
			static fn( string $capability ): bool => 'background.batch' === $capability ? $self->batch : true
		);
		\Patchwork\redefine(
			RunContext::class . '::call',
			function ( string $tool, array $args, string $summary = '', array $facts = [] ) use ( $self ) {
				$self->calls[] = [ 'call', [ $tool, $args, $summary, $facts ] ];
				return $self->next_answer( $self->writes, 'call' );
			}
		);
	}

	/**
	 * How many times a method was called.
	 *
	 * @param string $method Method name.
	 * @return int
	 */
	public function count( string $method ): int {
		return count( array_filter( $this->calls, static fn( array $call ): bool => $call[0] === $method ) );
	}

	/**
	 * The arguments of the nth call of a method, counting from 0.
	 *
	 * @param string $method Method name.
	 * @param int    $nth    Which call.
	 * @return array<int,mixed>
	 */
	public function args( string $method, int $nth = 0 ): array {
		$matching = array_values( array_filter( $this->calls, static fn( array $call ): bool => $call[0] === $method ) );
		return $matching[ $nth ][1] ?? [];
	}

	/**
	 * Take the next answer from a list, repeating the last.
	 *
	 * @param array<int,array<string,mixed>> $answers Answers.
	 * @param string                         $method  Method name, for counting.
	 * @return array<string,mixed>
	 */
	public function next_answer( array $answers, string $method ): array {
		$index = max( 0, $this->count( $method ) - 1 );
		return $answers[ min( $index, count( $answers ) - 1 ) ];
	}
}
