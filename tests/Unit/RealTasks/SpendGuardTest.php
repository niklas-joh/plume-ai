<?php
/**
 * Unit tests for the spend guard of the connected check.
 *
 * A paid run relies on the guard to hold its budget, so it is proven here first, with no
 * network and no WordPress.
 *
 * @package Plume\Tests\Unit\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\RealTasks;

use PHPUnit\Framework\TestCase;
use Plume\Tests\RealTasks\SpendGuard;

/**
 * @covers \Plume\Tests\RealTasks\SpendGuard
 * @since NEXT_VERSION
 */
class SpendGuardTest extends TestCase {

	private const URL   = 'https://api.anthropic.com/v1/messages';
	private const MODEL = 'claude-sonnet-5-6';

	/**
	 * A guard with a budget.
	 *
	 * @param int $budget Units.
	 * @return SpendGuard
	 */
	private function guard( int $budget = SpendGuard::BUDGET ): SpendGuard {
		return new SpendGuard( [ self::MODEL ], $budget );
	}

	/**
	 * A message request body.
	 *
	 * @param array<string,mixed> $fields Fields to set.
	 * @return string
	 */
	private function body( array $fields = [] ): string {
		return (string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress here.
			array_merge(
				[
					'model'      => self::MODEL,
					'max_tokens' => 100,
				],
				$fields
			)
		);
	}

	/**
	 * An answer body.
	 *
	 * @param array<string,mixed>|null $usage Usage, null for none.
	 * @param string                   $model Model the answer names.
	 * @return string
	 */
	private function answer( ?array $usage, string $model = self::MODEL ): string {
		return (string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress here.
			array_filter(
				[
					'model' => $model,
					'usage' => $usage,
				]
			)
		);
	}

	/**
	 * The most a request with this body can use.
	 *
	 * @param string $body       Body.
	 * @param int    $max_tokens Its max_tokens.
	 * @return float
	 */
	private function worst_case( string $body, int $max_tokens = 100 ): float {
		return ceil( strlen( $body ) / 2 * 1.25 ) + 5 * $max_tokens;
	}

	/**
	 * Only Anthropic may be asked, and the host asked for is noted.
	 */
	public function test_another_host_is_refused_and_noted(): void {
		$guard = $this->guard();

		$this->assertSame( SpendGuard::REFUSED_HOST, $guard->check( 'POST', 'https://plume-proxy.example/v1/chat', '{}' ) );
		$this->assertSame( SpendGuard::REFUSED_HOST, $guard->check( 'GET', 'https://api.anthropic.com.example/v1/models' ) );
		$this->assertSame( [ 'plume-proxy.example', 'api.anthropic.com.example' ], $guard->state()['hosts_refused'] );
	}

	/**
	 * The model list costs nothing, so it is counted apart and holds nothing back.
	 */
	public function test_the_model_list_is_allowed_and_reserves_nothing(): void {
		$guard = $this->guard();

		$this->assertSame( '', $guard->check( 'GET', 'https://api.anthropic.com/v1/models?limit=100' ) );
		$this->assertSame( 1, $guard->state()['lists'] );
		$this->assertSame( 0, $guard->state()['requests'] );
		$this->assertSame( 0.0, $guard->state()['used'] );
	}

	/**
	 * A request the guard cannot count is refused.
	 */
	public function test_another_anthropic_request_is_refused(): void {
		$this->assertSame( SpendGuard::REFUSED_REQUEST, $this->guard()->check( 'POST', 'https://api.anthropic.com/v1/messages/batches', $this->body() ) );
	}

	/**
	 * A model outside the list is refused, and the run stays stopped.
	 */
	public function test_another_model_is_refused_and_stops_the_run(): void {
		$guard = $this->guard();

		$this->assertSame( SpendGuard::REFUSED_MODEL, $guard->check( 'POST', self::URL, $this->body( [ 'model' => 'claude-opus-5-6' ] ) ) );
		$this->assertSame( SpendGuard::REFUSED_MODEL, $guard->check( 'POST', self::URL, $this->body() ) );
		$this->assertSame( SpendGuard::REFUSED_MODEL, $guard->state()['stopped'] );
	}

	/**
	 * A dearer one-off model is allowed for a request without tools, and counts that many times over.
	 */
	public function test_a_one_off_model_counts_its_price_and_never_answers_a_chat_turn(): void {
		$guard = new SpendGuard( [ self::MODEL ], SpendGuard::BUDGET, [ 'claude-sonnet-dear' => 20 ] );
		$body  = $this->body( [ 'model' => 'claude-sonnet-dear' ] );

		$this->assertSame( '', $guard->check( 'POST', self::URL, $body ) );
		$this->assertSame( 20 * $this->worst_case( $body ), $guard->state()['used'] );

		$guard->settle(
			self::URL,
			200,
			$this->answer(
				[
					'input_tokens'                => 10,
					'output_tokens'               => 2,
					'cache_read_input_tokens'     => 0,
					'cache_creation_input_tokens' => 0,
				],
				'claude-sonnet-dear'
			)
		);
		$this->assertSame( 400.0, $guard->state()['used'] );

		$chat = $this->body(
			[
				'model' => 'claude-sonnet-dear',
				'tools' => [ [ 'name' => 'plan_post' ] ],
			]
		);
		$this->assertSame( SpendGuard::REFUSED_MODEL, $guard->check( 'POST', self::URL, $chat ) );
	}

	/**
	 * A request whose worst case passes the budget is refused, and so is every later one.
	 */
	public function test_the_budget_refuses_and_stays_refused(): void {
		$guard = $this->guard( (int) $this->worst_case( $this->body() ) );

		$this->assertSame( SpendGuard::REFUSED_BUDGET, $guard->check( 'POST', self::URL, $this->body( [ 'max_tokens' => 101 ] ) ) );
		$this->assertSame( SpendGuard::REFUSED_BUDGET, $guard->check( 'POST', self::URL, $this->body() ) );
		$this->assertSame( 0, $guard->state()['requests'] );
		$this->assertSame( 2, $guard->seen() );
	}

	/**
	 * A request with no output limit has no worst case, so it is refused.
	 */
	public function test_a_request_without_max_tokens_is_refused(): void {
		$this->assertSame( SpendGuard::REFUSED_BUDGET, $this->guard()->check( 'POST', self::URL, '{"model":"claude-sonnet-5-6"}' ) );
	}

	/**
	 * An allowed request holds its worst case back, and the answer replaces it with the real figure.
	 */
	public function test_usage_replaces_the_reservation(): void {
		$guard = $this->guard();
		$body  = $this->body();

		$this->assertSame( '', $guard->check( 'POST', self::URL, $body ) );
		$this->assertSame( $this->worst_case( $body ), $guard->state()['used'] );

		$guard->settle(
			self::URL,
			200,
			$this->answer(
				[
					'input_tokens'                => 1000,
					'output_tokens'               => 100,
					'cache_read_input_tokens'     => 2000,
					'cache_creation_input_tokens' => 500,
					'cache_creation'              => [
						'ephemeral_5m_input_tokens' => 400,
						'ephemeral_1h_input_tokens' => 100,
					],
				]
			)
		);

		// 1000 + 500 for the output + 200 read + 500 and 200 stored.
		$this->assertSame( 2400.0, $guard->state()['used'] );
	}

	/**
	 * Stored tokens with no split count at the dearer weight.
	 */
	public function test_a_store_without_a_split_counts_double(): void {
		$guard = $this->guard();
		$guard->check( 'POST', self::URL, $this->body() );
		$guard->settle(
			self::URL,
			200,
			$this->answer(
				[
					'input_tokens'                => 0,
					'output_tokens'               => 0,
					'cache_read_input_tokens'     => 0,
					'cache_creation_input_tokens' => 300,
				]
			)
		);

		$this->assertSame( 600.0, $guard->state()['used'] );
	}

	/**
	 * Usage with a field missing cannot be counted, so the worst case stays.
	 */
	public function test_usage_without_the_store_fields_keeps_the_reservation(): void {
		$guard = $this->guard();
		$body  = $this->body();
		$guard->check( 'POST', self::URL, $body );
		$guard->settle(
			self::URL,
			200,
			$this->answer(
				[
					'input_tokens'  => 10,
					'output_tokens' => 10,
				]
			)
		);

		$this->assertSame( $this->worst_case( $body ), $guard->state()['used'] );
	}

	/**
	 * A tool the provider runs itself is billed per use, so it is refused and stops the run.
	 */
	public function test_a_tool_the_provider_runs_is_refused(): void {
		$guard = $this->guard();
		$tool  = [
			'type' => 'web_search_20260318',
			'name' => 'web_search',
		];

		$this->assertSame( SpendGuard::REFUSED_REQUEST, $guard->check( 'POST', self::URL, $this->body( [ 'tools' => [ $tool ] ] ) ) );
		$this->assertSame( SpendGuard::REFUSED_REQUEST, $guard->check( 'POST', self::URL, $this->body() ) );
	}

	/**
	 * Without usage, and after an error, the worst case stays counted.
	 */
	public function test_an_answer_without_usage_keeps_the_reservation(): void {
		$guard = $this->guard();
		$body  = $this->body();

		$guard->check( 'POST', self::URL, $body );
		$guard->settle( self::URL, 200, $this->answer( null ) );
		$guard->check( 'POST', self::URL, $body );
		$guard->settle( self::URL, 529, '{"type":"error"}' );
		// A request that failed in transit is never settled.
		$guard->check( 'POST', self::URL, $body );

		$this->assertSame( 3 * $this->worst_case( $body ), $guard->state()['used'] );
	}

	/**
	 * The dated form of the asked model is the same model.
	 */
	public function test_a_dated_model_name_is_accepted(): void {
		$guard = $this->guard();
		$guard->check( 'POST', self::URL, $this->body() );
		$guard->settle( self::URL, 200, $this->answer( null, self::MODEL . '-20260901' ) );

		$this->assertFalse( $guard->state()['wrong_model'] );
		$this->assertSame( '', $guard->state()['stopped'] );
	}

	/**
	 * An answer from another model stops the run.
	 */
	public function test_an_answer_from_another_model_stops_the_run(): void {
		$guard = $this->guard();
		$guard->check( 'POST', self::URL, $this->body() );
		$guard->settle( self::URL, 200, $this->answer( null, self::MODEL . '-fast' ) );

		$this->assertTrue( $guard->state()['wrong_model'] );
		$this->assertSame( SpendGuard::REFUSED_MODEL, $guard->check( 'POST', self::URL, $this->body() ) );
	}

	/**
	 * A refusal by the provider is kept in one line for the log, with nothing shaped like a key.
	 */
	public function test_a_provider_refusal_is_noted_without_a_key(): void {
		$guard = $this->guard();
		$guard->check( 'POST', self::URL, $this->body() );
		$guard->settle(
			self::URL,
			400,
			(string) json_encode(
				[
					'type'  => 'error',
					'error' => [
						'type'    => 'invalid_request_error',
						'message' => "tools.3: bad schema\nfor sk-ant-abc_123",
					],
				]
			)
		);

		$this->assertSame( [ '400 invalid_request_error: tools.3: bad schema for [key]' ], $guard->state()['errors'] );
	}

	/**
	 * An allowed request is left for WordPress to send.
	 */
	public function test_an_allowed_request_passes_through_unchanged(): void {
		$args = [
			'method' => 'POST',
			'body'   => $this->body(),
		];

		$this->assertFalse( $this->guard()->on_request( false, $args, self::URL ) );
	}
}
