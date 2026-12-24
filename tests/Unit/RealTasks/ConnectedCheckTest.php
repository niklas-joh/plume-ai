<?php
/**
 * Unit tests for the early stop, the verdict and the rules of the connected check.
 *
 * @package Plume\Tests\Unit\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\RealTasks;

use PHPUnit\Framework\TestCase;
use Plume\Tests\RealTasks\ConnectedCheck;
use Plume\Tests\RealTasks\OutcomeClassifier;
use Plume\Tests\RealTasks\TaskCatalogue;

/**
 * @covers \Plume\Tests\RealTasks\ConnectedCheck
 * @covers \Plume\Tests\RealTasks\TaskCatalogue
 * @since NEXT_VERSION
 */
class ConnectedCheckTest extends TestCase {

	private const TOOLS = [ 'get_recent_posts', 'search_posts', 'get_pages', 'get_site_info' ];

	/**
	 * A record of a task that went well.
	 *
	 * @param string[] $tools  Tools that ended well.
	 * @param bool     $pass   Whether the answer was right.
	 * @return array<string,mixed>
	 */
	private function record( array $tools = [ 'get_pages' ], bool $pass = true ): array {
		return [
			'pass'     => $pass,
			'outcomes' => [ 'answer' ],
			'results'  => [
				array_map(
					static fn( string $tool ): array => [
						'tool' => $tool,
						'ok'   => true,
					],
					$tools
				),
			],
		];
	}

	/**
	 * A full run in which every required tool ended well.
	 *
	 * @return array<string, array<string,mixed>>
	 */
	private function full_run(): array {
		$records = [];
		foreach ( array_keys( TaskCatalogue::connected_check() ) as $id ) {
			$records[ $id ] = $this->record( [ 'get_recent_posts', 'search_posts', 'get_pages' ] );
		}
		return $records;
	}

	/**
	 * A guard state with nothing wrong.
	 *
	 * @param array<string,mixed> $fields Fields to set.
	 * @return array<string,mixed>
	 */
	private function guard( array $fields = [] ): array {
		return array_merge(
			[
				'stopped'       => '',
				'hosts_refused' => [],
				'models'        => [ 'claude-sonnet-5-6' ],
				'wrong_model'   => false,
			],
			$fields
		);
	}

	/**
	 * The verdict of a run.
	 *
	 * @param array<string, array<string,mixed>> $records Records.
	 * @param array<string,mixed>                $guard   Guard state.
	 * @return array{pass:bool, problems:string[]}
	 */
	private function verdict( array $records, array $guard = [] ): array {
		return ConnectedCheck::verdict( $records, self::TOOLS, $this->guard( $guard ) );
	}

	/**
	 * The check is twelve tasks and thirteen questions, cheapest signs of trouble first.
	 */
	public function test_the_check_runs_twelve_tasks_in_order(): void {
		$tasks = TaskCatalogue::connected_check();

		$this->assertSame( [ 'A1', 'C1', 'E3', 'A4', 'S1', 'E4', 'G1', 'P3', 'F2', 'L2', 'C2', 'C3' ], array_keys( $tasks ) );
		$this->assertSame( 13, array_sum( array_map( static fn( array $t ): int => count( $t['turns'] ), $tasks ) ) );
	}

	/**
	 * A reply with links passes C1, C2 and C3 when it names the facts, and fails without one.
	 */
	public function test_the_new_tasks_need_the_named_posts_and_pages(): void {
		$links = static fn( array $titles ): string => implode( "\n", array_map( static fn( string $t ): string => '- **[' . $t . '](https://example.test/x/)** and why', $titles ) );
		$needs = [
			'C1' => TaskCatalogue::NEWEST_TITLES,
			'C2' => [ TaskCatalogue::NEWEST_TITLES[0] ],
			'C3' => [ 'About', 'Contact', 'Courses' ],
		];
		foreach ( $needs as $id => $titles ) {
			$task  = TaskCatalogue::connected_check()[ $id ];
			$check = static fn( string $content ): bool => OutcomeClassifier::check(
				$task,
				[
					[
						'error'        => '',
						'content'      => $content,
						'pending_plan' => null,
					],
				],
				[ 'changed' => false ]
			)['pass'];

			$this->assertTrue( $check( $links( $titles ) ), $id );
			$this->assertFalse( $check( $links( array_slice( $titles, 0, -1 ) ) ), $id );
		}
	}

	/**
	 * A full run with every required tool passes, whether or not get_site_info was used.
	 */
	public function test_a_full_run_passes_without_get_site_info(): void {
		$this->assertSame( [], $this->verdict( $this->full_run() )['problems'] );
	}

	/**
	 * Ten right tasks pass, nine do not.
	 */
	public function test_ten_tasks_must_be_right(): void {
		$records = $this->full_run();
		foreach ( [ 'A1', 'C1' ] as $id ) {
			$records[ $id ]['pass'] = false;
		}
		$this->assertTrue( $this->verdict( $records )['pass'] );

		$records['E3']['pass'] = false;
		$this->assertFalse( $this->verdict( $records )['pass'] );
	}

	/**
	 * A task that did not run, an error, an unused tool or an unseen request fails the check.
	 */
	public function test_an_incomplete_run_fails(): void {
		$not_run       = $this->full_run();
		$not_run['C3'] = [ 'not_run' => 'time' ];
		$this->assertFalse( $this->verdict( $not_run )['pass'] );

		$error                   = $this->full_run();
		$error['C3']['outcomes'] = [ 'error' ];
		$this->assertFalse( $this->verdict( $error )['pass'] );

		$unused = array_map( fn(): array => $this->record( [ 'get_pages', 'get_recent_posts' ] ), $this->full_run() );
		$this->assertFalse( $this->verdict( $unused )['pass'] );

		$unseen                 = $this->full_run();
		$unseen['C3']['unseen'] = true;
		$this->assertFalse( $this->verdict( $unseen )['pass'] );
	}

	/**
	 * Another host fails the check, WordPress's own calls do not.
	 */
	public function test_only_a_host_outside_wordpress_org_fails_the_check(): void {
		$this->assertTrue( $this->verdict( $this->full_run(), [ 'hosts_refused' => [ 'api.wordpress.org', 'downloads.wordpress.org' ] ] )['pass'] );
		$this->assertFalse( $this->verdict( $this->full_run(), [ 'hosts_refused' => [ 'evilwordpress.org' ] ] )['pass'] );
	}

	/**
	 * Another model, or a stopped guard, fails the check.
	 */
	public function test_the_wrong_model_or_a_stop_fails_the_check(): void {
		$this->assertFalse( $this->verdict( $this->full_run(), [ 'wrong_model' => true ] )['pass'] );
		$this->assertFalse( $this->verdict( $this->full_run(), [ 'stopped' => 'plume_guard_budget' ] )['pass'] );
	}

	/**
	 * The rest do not start when one of the first three failed to work, but a wrong answer goes on.
	 */
	public function test_an_early_error_or_missing_tool_call_stops_the_run(): void {
		$records = [
			'A1' => $this->record( [ 'get_pages' ], false ),
			'C1' => $this->record(),
		];
		$this->assertSame( '', ConnectedCheck::stop_reason_after_first_three( $records ) );

		$records['E3'] = $this->record();
		$this->assertSame( '', ConnectedCheck::stop_reason_after_first_three( $records ) );

		$error                   = $records;
		$error['C1']['outcomes'] = [ 'error' ];
		$this->assertNotSame( '', ConnectedCheck::stop_reason_after_first_three( $error ) );

		$no_tool                           = $records;
		$no_tool['E3']['results'][0][0]['ok'] = false;
		$this->assertNotSame( '', ConnectedCheck::stop_reason_after_first_three( $no_tool ) );
	}

	/**
	 * A guard that stopped, or saw nothing for a question, ends the run at once.
	 */
	public function test_the_guard_ends_the_run_at_once(): void {
		$this->assertNotSame( '', ConnectedCheck::stop_reason( [], $this->guard( [ 'stopped' => 'plume_guard_budget' ] ) ) );
		$this->assertNotSame( '', ConnectedCheck::stop_reason( [ 'A1' => [ 'unseen' => true ] + $this->record() ], $this->guard() ) );
		$this->assertSame( '', ConnectedCheck::stop_reason( [ 'A1' => $this->record() ], $this->guard() ) );
	}
}
