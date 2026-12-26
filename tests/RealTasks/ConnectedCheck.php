<?php
/**
 * When the connected check stops early, and whether it passed.
 *
 * Plain PHP with no WordPress calls, so both are proven by unit tests on hand-made
 * records. A record is what RealTasksTest keeps for one task: `pass`, `outcomes` (one per
 * turn), `results` (per turn, each step's tool and whether it ended well), `unseen` when
 * the spend guard saw no request for a turn, or `not_run` for a task that never started.
 * The guard state is SpendGuard::state().
 *
 * @package Plume\Tests\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\RealTasks;

/**
 * @since NEXT_VERSION
 */
final class ConnectedCheck {

	/**
	 * Chat tools that are reported and not required: the site brief already gives their facts.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	public const REPORTED_ONLY = [ 'get_site_info' ];

	/**
	 * Tasks that must be right.
	 *
	 * @since NEXT_VERSION
	 */
	public const PASSES_NEEDED = 10;

	/**
	 * How many tasks show whether the rest are worth running.
	 *
	 * @since NEXT_VERSION
	 */
	private const EARLY_TASKS = 3;

	/**
	 * Why the next task must not start, '' to run it.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array<string,mixed>> $records Records so far, in run order.
	 * @param array<string,mixed>                $guard   Guard state.
	 * @return string
	 */
	public static function stop_reason( array $records, array $guard ): string {
		if ( '' !== $guard['stopped'] ) {
			return 'guard stopped (' . $guard['stopped'] . ')';
		}
		if ( [] !== array_filter( $records, static fn( array $r ): bool => ! empty( $r['unseen'] ) ) ) {
			return 'the spend guard saw no request for a question';
		}
		return self::stop_reason_after_first_three( $records );
	}

	/**
	 * Why the rest must not start after the first three tasks, '' to go on.
	 *
	 * A wrong answer alone does not stop the run.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array<string,mixed>> $records Records so far, in run order.
	 * @return string
	 */
	public static function stop_reason_after_first_three( array $records ): string {
		if ( count( $records ) < self::EARLY_TASKS ) {
			return '';
		}
		foreach ( array_slice( $records, 0, self::EARLY_TASKS, true ) as $id => $record ) {
			if ( self::has_error( $record ) ) {
				return 'early task ' . $id . ' ended in an error';
			}
			if ( [] === self::tools_ok( [ $record ] ) ) {
				return 'early task ' . $id . ' had no successful tool call';
			}
		}
		return '';
	}

	/**
	 * Every tool that ended well at least once.
	 *
	 * @since NEXT_VERSION
	 * @param array<int|string, array<string,mixed>> $records Records.
	 * @return string[]
	 */
	public static function tools_ok( array $records ): array {
		$tools = [];
		foreach ( $records as $record ) {
			foreach ( (array) ( $record['results'] ?? [] ) as $steps ) {
				foreach ( $steps as $step ) {
					if ( true === $step['ok'] ) {
						$tools[ $step['tool'] ] = true;
					}
				}
			}
		}
		return array_keys( $tools );
	}

	/**
	 * Whether the check passed, and every reason it did not.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array<string,mixed>> $records    All records.
	 * @param string[]                           $chat_tools The tools chat offers.
	 * @param array<string,mixed>                $guard      Guard state.
	 * @return array{pass:bool, problems:string[]}
	 */
	public static function verdict( array $records, array $chat_tools, array $guard ): array {
		$problems = [];
		$expected = count( TaskCatalogue::connected_check() );
		$run      = array_filter( $records, static fn( array $r ): bool => ! isset( $r['not_run'] ) );

		if ( count( $run ) < $expected ) {
			$problems[] = count( $run ) . ' of ' . $expected . ' tasks ran';
		}
		$errors = array_keys( array_filter( $run, [ self::class, 'has_error' ] ) );
		if ( [] !== $errors ) {
			$problems[] = 'errors in ' . implode( ', ', $errors );
		}
		$required = array_diff( $chat_tools, self::REPORTED_ONLY );
		if ( [] === $required ) {
			$problems[] = 'chat offered no tools';
		}
		$unused = array_diff( $required, self::tools_ok( $run ) );
		if ( [] !== $unused ) {
			$problems[] = 'tools that never ended well: ' . implode( ', ', $unused );
		}
		$problems = array_merge( $problems, self::guard_problems( $run, $guard ) );
		$passed = count( array_filter( $run, static fn( array $r ): bool => ! empty( $r['pass'] ) ) );
		if ( $passed < self::PASSES_NEEDED ) {
			$problems[] = $passed . ' tasks right, ' . self::PASSES_NEEDED . ' needed';
		}

		return [
			'pass'     => [] === $problems,
			'problems' => $problems,
		];
	}

	/**
	 * Whether the release check passed, and every reason it did not.
	 *
	 * Each task must have run without an error and ended at least one tool call well. A wrong
	 * answer is reported in the log and does not hold the release.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array<string,mixed>> $records All records.
	 * @param array<string,mixed>                $guard   Guard state.
	 * @return array{pass:bool, problems:string[]}
	 */
	public static function release_verdict( array $records, array $guard ): array {
		$problems = [];
		$expected = count( TaskCatalogue::release_check() );
		$run      = array_filter( $records, static fn( array $r ): bool => ! isset( $r['not_run'] ) );

		if ( count( $run ) < $expected ) {
			$problems[] = count( $run ) . ' of ' . $expected . ' tasks ran';
		}
		$errors = array_keys( array_filter( $run, [ self::class, 'has_error' ] ) );
		if ( [] !== $errors ) {
			$problems[] = 'errors in ' . implode( ', ', $errors );
		}
		$no_tool = array_keys( array_filter( $run, static fn( array $r ): bool => [] === self::tools_ok( [ $r ] ) ) );
		if ( [] !== $no_tool ) {
			$problems[] = 'no successful tool call in ' . implode( ', ', $no_tool );
		}
		$problems = array_merge( $problems, self::guard_problems( $run, $guard ) );

		return [
			'pass'     => [] === $problems,
			'problems' => $problems,
		];
	}

	/**
	 * What either verdict holds against a run besides its tasks: where requests went, which
	 * model answered, a stopped guard and a question the guard never saw.
	 *
	 * @param array<string, array<string,mixed>> $run   Records of the tasks that ran.
	 * @param array<string,mixed>                $guard Guard state.
	 * @return string[]
	 */
	private static function guard_problems( array $run, array $guard ): array {
		$problems = [];
		// WordPress makes its own calls to wordpress.org; they are refused like any other, and do not count.
		$others = array_filter(
			$guard['hosts_refused'],
			static fn( string $host ): bool => 1 !== preg_match( '/(^|\.)wordpress\.org$/', $host )
		);
		if ( [] !== $others ) {
			$problems[] = 'another host was asked for: ' . implode( ', ', $others );
		}
		if ( $guard['wrong_model'] || [] === $guard['models'] ) {
			$problems[] = $guard['wrong_model'] ? 'an answer named another model' : 'no answer named a model';
		}
		if ( '' !== $guard['stopped'] ) {
			$problems[] = 'guard stopped (' . $guard['stopped'] . ')';
		}
		if ( [] !== array_filter( $run, static fn( array $r ): bool => ! empty( $r['unseen'] ) ) ) {
			$problems[] = 'the spend guard saw no request for a question';
		}
		return $problems;
	}

	/**
	 * Whether any turn of a task ended in an error. A task that never started counts as one.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return bool
	 */
	private static function has_error( array $record ): bool {
		return isset( $record['not_run'] ) || in_array( 'error', (array) ( $record['outcomes'] ?? [] ), true );
	}
}
