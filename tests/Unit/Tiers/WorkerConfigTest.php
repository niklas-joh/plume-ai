<?php
/**
 * Unit tests for WorkerConfig.
 *
 * @package Plume\Tests\Unit\Tiers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Tiers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Tests\Helpers\WorkerAnswers;
use Plume\Tiers\WorkerConfig;

/**
 * What the plugin takes from GET /v1/config, what it remembers and what it falls back to.
 *
 * @since NEXT_VERSION
 */
class WorkerConfigTest extends TestCase {

	/**
	 * Option store.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	/**
	 * Autoload flag of the last option write.
	 *
	 * @var mixed
	 */
	private $autoload = null;

	/**
	 * What wp_remote_get() returns.
	 *
	 * @var array<string, mixed>|\WP_Error
	 */
	private $reply;

	/**
	 * Requests made.
	 *
	 * @var array<int, array{string, array<string, mixed>}>
	 */
	private array $requests = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		WorkerConfig::reset_memo();
		$this->options  = [ 'plume_site_token' => 'sometoken' ];
		$this->requests = [];
		$this->reply    = new \WP_Error( 'http_request_failed', 'timeout' );

		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => $this->options[ $key ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value, $autoload = null ) {
				$this->options[ $key ] = $value;
				$this->autoload        = $autoload;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $key ) {
				unset( $this->options[ $key ] );
				return true;
			}
		);
		Functions\when( 'wp_remote_get' )->alias(
			function ( $url, $args ) {
				$this->requests[] = [ $url, $args ];
				return $this->reply;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
	}

	protected function tearDown(): void {
		WorkerConfig::reset_memo();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Make the Worker answer.
	 *
	 * @param array<string, mixed>|string $body Decoded body, or raw text.
	 * @param int                         $code HTTP status.
	 */
	private function answers( $body, int $code = 200 ): void {
		$this->reply = [
			'code' => $code,
			'body' => is_string( $body ) ? $body : (string) json_encode( $body ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		];
	}

	/**
	 * The plan's answer with other figures and every switch on, so it cannot be mistaken for the built-in file.
	 *
	 * @return array<string, mixed>
	 */
	private static function different(): array {
		return array_replace_recursive(
			WorkerAnswers::contract( 'pro_managed' ),
			[
				'credit_limit' => 777,
				'prices'       => [ 'generator' => 12 ],
				'background'   => [
					'lane'            => true,
					'batch'           => true,
					'monthly_credits' => 300,
					'poll_seconds'    => 90,
				],
			]
		);
	}

	/**
	 * A new request after the remembered answer has run out.
	 */
	private function expire(): void {
		$this->options[ WorkerConfig::OPTION ]['pro_managed']['expires'] = time() - 1;
		WorkerConfig::reset_memo();
	}

	/**
	 * Which switches a config has on.
	 *
	 * @param array<string, mixed> $config Config.
	 * @return string[]
	 */
	private static function on( array $config ): array {
		return array_keys( array_filter( $config['switches'] ) );
	}

	public function test_a_good_answer_is_asked_for_once_and_remembered_for_an_hour(): void {
		$this->answers( self::different() );

		$config = WorkerConfig::get( 'pro_managed' );
		WorkerConfig::get( 'pro_managed' );
		WorkerConfig::reset_memo();
		$later = WorkerConfig::get( 'pro_managed' );

		$this->assertCount( 1, $this->requests );
		$this->assertStringEndsWith( '/v1/config', $this->requests[0][0] );
		$this->assertSame(
			[
				'headers' => [ 'Authorization' => 'Bearer sometoken' ],
				'timeout' => WorkerConfig::TIMEOUT,
			],
			$this->requests[0][1]
		);
		$this->assertSame( 777, $config['credit_limit'] );
		$this->assertSame( 12, $config['prices']['generator'] );
		$this->assertSame( 300, $config['background']['monthly_credits'] );
		$this->assertSame( [ 'streaming', 'background', 'batch' ], self::on( $config ) );
		$this->assertSame( $config, $later );
		$this->assertEqualsWithDelta( time() + 3600, $this->options[ WorkerConfig::OPTION ]['pro_managed']['expires'], 2 );
		$this->assertFalse( $this->autoload );
	}

	/**
	 * Ways of not getting an answer.
	 *
	 * @return array<string, array{mixed, int}>
	 */
	public static function failures(): array {
		return [
			'timeout'    => [ new \WP_Error( 'http_request_failed', 'timeout' ), 0 ],
			'500'        => [ 'oops', 500 ],
			'bad JSON'   => [ 'not json', 200 ],
			'wrong plan' => [ WorkerAnswers::contract( 'free' ), 200 ],
			'no plan'    => [ [ 'credit_limit' => 1 ], 200 ],
		];
	}

	/**
	 * @dataProvider failures
	 * @param mixed $body Body or error.
	 * @param int   $code HTTP status.
	 */
	public function test_with_nothing_remembered_a_failure_leaves_the_built_in_figures( $body, int $code ): void {
		$this->reply = $body instanceof \WP_Error ? $body : null;
		if ( null === $this->reply ) {
			$this->answers( $body, $code );
		}

		$config = WorkerConfig::get( 'pro_managed' );

		$this->assertSame( 500, $config['credit_limit'] );
		$this->assertSame( WorkerAnswers::contract( 'pro_managed' )['models'], $config['models'] );
		$this->assertSame( [], self::on( $config ) );
		$this->assertEqualsWithDelta( time() + 300, $this->options[ WorkerConfig::OPTION ]['pro_managed']['expires'], 2 );
	}

	/**
	 * @dataProvider failures
	 * @param mixed $body Body or error.
	 * @param int   $code HTTP status.
	 */
	public function test_a_failure_keeps_the_last_good_facts_and_switches_everything_off( $body, int $code ): void {
		$this->answers( self::different() );
		WorkerConfig::get( 'pro_managed' );
		$this->expire();
		if ( $body instanceof \WP_Error ) {
			$this->reply = $body;
		} else {
			$this->answers( $body, $code );
		}

		$failed = WorkerConfig::get( 'pro_managed' );
		WorkerConfig::reset_memo();
		$inside_five_minutes = WorkerConfig::get( 'pro_managed' );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( 777, $failed['credit_limit'] );
		$this->assertSame( 12, $failed['prices']['generator'] );
		$this->assertSame( [], self::on( $failed ) );
		$this->assertSame( $failed, $inside_five_minutes );
	}

	public function test_with_no_token_nothing_is_fetched_or_written_and_registering_gets_the_live_answer(): void {
		$this->options = [];

		$before = WorkerConfig::get( 'pro_managed' );

		$this->assertSame( [], $this->requests );
		$this->assertSame( [], $this->options );
		$this->assertSame( 500, $before['credit_limit'] );
		$this->assertSame( [], self::on( $before ) );

		$this->options['plume_site_token'] = 'sometoken';
		$this->answers( self::different() );
		$this->assertSame( 777, WorkerConfig::get( 'pro_managed' )['credit_limit'] );
	}

	public function test_with_no_token_a_fresh_answer_keeps_its_facts_and_loses_its_switches(): void {
		$this->answers( self::different() );
		WorkerConfig::get( 'pro_managed' );
		unset( $this->options['plume_site_token'] );

		$config = WorkerConfig::get( 'pro_managed' );

		$this->assertSame( 777, $config['credit_limit'] );
		$this->assertSame( [], self::on( $config ) );
	}

	public function test_an_answer_that_runs_out_within_one_request_is_asked_for_again(): void {
		$entry                                 = WorkerAnswers::remembered( 'pro_managed', [ 'streaming' => true ] );
		$entry['pro_managed']['expires']       = time() + 1;
		$this->options[ WorkerConfig::OPTION ] = $entry;
		$this->assertSame( [ 'streaming' ], self::on( WorkerConfig::get( 'pro_managed' ) ) );

		sleep( 2 );

		$this->assertSame( [], self::on( WorkerConfig::get( 'pro_managed' ) ) );
		$this->assertCount( 1, $this->requests );
	}

	public function test_known_never_makes_a_request_and_has_every_switch_off(): void {
		$this->assertSame( 100, WorkerConfig::known( 'free' )['credit_limit'] );

		$this->options[ WorkerConfig::OPTION ] = WorkerAnswers::remembered( 'free', [ 'streaming' => true ], [ 'credit_limit' => 7 ] );
		$config                                = WorkerConfig::known( 'free' );

		$this->assertSame( 7, $config['credit_limit'] );
		$this->assertSame( [], self::on( $config ) );
		$this->assertSame( [], $this->requests );
	}

	public function test_todays_worker_without_the_new_fields_changes_nothing(): void {
		$body = WorkerAnswers::contract( 'pro_managed' );
		unset( $body['prices'], $body['limits'], $body['background']['poll_seconds'] );
		$this->answers( $body );

		$config = WorkerConfig::get( 'pro_managed' );

		$this->assertSame(
			[
				'generator'       => 8,
				'generator_batch' => 4,
				'seo'             => 1,
				'images'          => 1,
				'picture'         => 2,
			],
			$config['prices']
		);
		$this->assertSame( WorkerAnswers::contract( 'pro_managed' )['limits'], $config['limits'] );
		$this->assertSame( 180, $config['background']['poll_seconds'] );
		$this->assertSame( 500, $config['credit_limit'] );
		$this->assertSame( [ 'streaming', 'background', 'batch' ], self::on( $config ) );
	}

	/**
	 * A switch the answer does not say `true` for.
	 *
	 * @return array<string, array{array<string, mixed>, string[]}>
	 */
	public static function switches(): array {
		$on = [
			'streaming'  => true,
			'background' => [
				'lane'  => true,
				'batch' => true,
			],
		];
		return [
			'all true'            => [ $on, [ 'streaming', 'background', 'batch' ] ],
			'all left out'        => [ [], [] ],
			'pictures'            => [ [ 'pictures' => true ], [ 'pictures' ] ],
			'all 1'               => [ [ 'pictures' => 1, 'streaming' => 1, 'background' => [ 'lane' => 1, 'batch' => 1 ] ], [] ],
			'all "true"'          => [ [ 'pictures' => 'true', 'streaming' => 'true', 'background' => [ 'lane' => 'true', 'batch' => 'true' ] ], [] ],
			'block not a map'     => [ [ 'background' => true ], [] ],
			'batch without lane'  => [ [ 'background' => [ 'batch' => true ] ], [] ],
			'batch, lane off'     => [ [ 'background' => [ 'lane' => false, 'batch' => true ] ], [] ],
			'batch 1 with a lane' => [ [ 'background' => [ 'lane' => true, 'batch' => 1 ] ], [ 'background' ] ],
		];
	}

	/**
	 * @dataProvider switches
	 * @param array<string, mixed> $body Answer.
	 * @param string[]             $on   Switches expected on.
	 */
	public function test_a_switch_is_on_only_when_the_answer_says_true( array $body, array $on ): void {
		$this->answers( [ 'tier' => 'free' ] + $body );

		$this->assertSame( $on, self::on( WorkerConfig::get( 'free' ) ) );
	}

	/**
	 * Stored entries that must not switch anything on.
	 *
	 * @return array<string, array{array<string, mixed>, int}>
	 */
	public static function stored_switches(): array {
		return [
			'1'                             => [ [ 'streaming' => 1, 'background' => 1, 'batch' => 1, 'pictures' => 1 ], 60 ],
			'"true"'                        => [ [ 'streaming' => 'true', 'background' => 'true', 'batch' => 'true' ], 60 ],
			'batch without the lane'        => [ [ 'batch' => true ], 60 ],
			'expired, refetch fails'        => [ [ 'streaming' => true, 'background' => true, 'batch' => true, 'pictures' => true ], -1 ],
			'expiry more than an hour away' => [ [ 'streaming' => true, 'background' => true, 'batch' => true, 'pictures' => true ], 7200 ],
		];
	}

	/**
	 * @dataProvider stored_switches
	 * @param array<string, mixed> $switches Stored switches.
	 * @param int                  $ttl      Seconds from now to the stored expiry.
	 */
	public function test_a_stored_entry_switches_nothing_on_unless_it_is_fresh_and_boolean( array $switches, int $ttl ): void {
		$this->options[ WorkerConfig::OPTION ] = [
			'free' => [
				'switches' => $switches,
				'expires'  => time() + $ttl,
			],
		];

		$this->assertSame( [], self::on( WorkerConfig::get( 'free' ) ) );
	}

	/**
	 * Values a Worker or an edited option could hold, and what each must read as.
	 *
	 * @return array<string, array{array<string, mixed>, string, mixed}>
	 */
	public static function facts(): array {
		$models = static fn( $value ): array => [ 'models' => $value ];
		$pool   = static fn( $value ): array => [ 'background' => [ 'monthly_credits' => $value ] ];
		$poll   = static fn( $value ): array => [ 'background' => [ 'poll_seconds' => $value ] ];
		$built  = WorkerAnswers::contract( 'free' )['models'];

		return [
			'limit 0'              => [ [ 'credit_limit' => 0 ], 'credit_limit', 0 ],
			'limit at the top'     => [ [ 'credit_limit' => 10_000_000 ], 'credit_limit', 10_000_000 ],
			'limit too high'       => [ [ 'credit_limit' => 10_000_001 ], 'credit_limit', 100 ],
			'limit negative'       => [ [ 'credit_limit' => -1 ], 'credit_limit', 100 ],
			'limit fraction'       => [ [ 'credit_limit' => 1.5 ], 'credit_limit', 100 ],
			'limit true'           => [ [ 'credit_limit' => true ], 'credit_limit', 100 ],
			'limit text'           => [ [ 'credit_limit' => 'lots' ], 'credit_limit', 100 ],
			'limit null'           => [ [ 'credit_limit' => null ], 'credit_limit', 100 ],
			'price negative'       => [ [ 'prices' => [ 'seo' => -1 ] ], 'prices', WorkerAnswers::contract( 'free' )['prices'] ],
			'prices not a map'     => [ [ 'prices' => 'free' ], 'prices', WorkerAnswers::contract( 'free' )['prices'] ],
			'message size 0'       => [ [ 'limits' => [ 'generator' => [ 'user_bytes' => 0 ] ] ], 'limits', WorkerAnswers::contract( 'free' )['limits'] ],
			'limits not a map'     => [ [ 'limits' => 'none' ], 'limits', WorkerAnswers::contract( 'free' )['limits'] ],
			'pool not a number'    => [ $pool( [ 5 ] ), 'monthly_credits', 0 ],
			'pool given'           => [ $pool( 9 ), 'monthly_credits', 9 ],
			'poll 0'               => [ $poll( 0 ), 'poll_seconds', 180 ],
			'poll 1'               => [ $poll( 1 ), 'poll_seconds', 1 ],
			'poll 3600'            => [ $poll( 3600 ), 'poll_seconds', 3600 ],
			'poll 3601'            => [ $poll( 3601 ), 'poll_seconds', 180 ],
			'providers not a list' => [ [ 'enabled_providers' => [ 'a' => 'openai' ] ], 'enabled_providers', [ 'claude' ] ],
			'providers text'       => [ [ 'enabled_providers' => 'openai' ], 'enabled_providers', [ 'claude' ] ],
			'unknown dropped'      => [ [ 'enabled_providers' => [ 'gemini', 'mistral', 'gemini', [ 'x' ] ] ], 'enabled_providers', [ 'claude', 'gemini' ] ],
			'models empty'         => [ $models( [] ), 'models', [] ],
			'models null'          => [ $models( null ), 'models', $built ],
			'models a list'        => [ $models( [ 'claude-a' ] ), 'models', $built ],
			'models all bad'       => [ $models( [ 'claude' => [ 'bad id', 42, '' ] ] ), 'models', $built ],
			'models some bad'      => [ $models( [ 'claude' => [ 'bad id', 'claude-a', 'claude-a' ], 'openai' => [ 'gpt-a' ] ] ), 'models', [ 'claude' => [ 'claude-a' ] ] ],
		];
	}

	/**
	 * @dataProvider facts
	 * @param array<string, mixed> $raw      Untrusted facts.
	 * @param string               $name     Fact read back.
	 * @param mixed                $expected Its value.
	 */
	public function test_each_fact_is_checked_live_and_again_when_read_from_the_option( array $raw, string $name, $expected ): void {
		$read = static fn( array $config ) => $config[ $name ] ?? $config['background'][ $name ];

		$this->answers( [ 'tier' => 'free' ] + $raw );
		$this->assertSame( $expected, $read( WorkerConfig::get( 'free' ) ), 'live' );

		$this->options[ WorkerConfig::OPTION ] = WorkerAnswers::remembered( 'free', [], $raw );
		$this->assertSame( $expected, $read( WorkerConfig::known( 'free' ) ), 'stored' );
	}

	public function test_at_most_twenty_model_ids_are_kept(): void {
		$ids = array_map( static fn( int $i ): string => 'claude-' . $i, range( 1, 25 ) );
		$this->answers( [ 'tier' => 'free', 'models' => [ 'claude' => $ids ] ] );

		$this->assertSame( array_slice( $ids, 0, 20 ), WorkerConfig::get( 'free' )['models']['claude'] );
	}

	public function test_an_unknown_plan_is_read_as_free(): void {
		$this->answers( WorkerAnswers::contract( 'free' ) );

		$this->assertSame( 100, WorkerConfig::get( 'bogus' )['credit_limit'] );
		$this->assertArrayHasKey( 'free', $this->options[ WorkerConfig::OPTION ] );
	}

	public function test_pro_byok_is_unlimited_offers_every_provider_and_asks_nothing(): void {
		$config = WorkerConfig::get( 'pro_byok' );

		$this->assertNull( $config['credit_limit'] );
		$this->assertSame( [ 'claude', 'openai', 'gemini' ], $config['enabled_providers'] );
		$this->assertSame( [], $config['models'] );
		$this->assertSame( [], self::on( $config ) );
		$this->assertSame( [], $this->requests );
		$this->assertArrayNotHasKey( WorkerConfig::OPTION, $this->options );
	}

	public function test_fetch_current_asks_every_time_and_accepts_any_plan(): void {
		$this->answers( [ 'tier' => 'free' ] );
		$this->assertSame( 'free', WorkerConfig::fetch_current()['tier'] );

		$this->answers( [ 'tier' => 'pro_managed' ] );
		$this->assertSame( 'pro_managed', WorkerConfig::fetch_current()['tier'] );

		unset( $this->options['plume_site_token'] );
		$this->assertNull( WorkerConfig::fetch_current() );
		$this->assertCount( 2, $this->requests );
	}

	public function test_a_refused_token_is_dropped_and_the_site_registers_again_later(): void {
		$this->answers( [ 'error' => 'Unauthorised' ], 401 );

		$this->assertNull( WorkerConfig::fetch_current() );

		$this->assertArrayNotHasKey( 'plume_site_token', $this->options );
		$this->assertNotFalse( has_action( 'shutdown', [ \Plume\Proxy\SiteRegistration::class, 'maybe_register' ] ) );
	}

	public function test_forget_drops_what_was_remembered(): void {
		$this->answers( self::different() );
		WorkerConfig::get( 'pro_managed' );

		WorkerConfig::forget();

		$this->assertArrayNotHasKey( WorkerConfig::OPTION, $this->options );
		WorkerConfig::get( 'pro_managed' );
		$this->assertCount( 2, $this->requests );
	}

	public function test_the_job_credit_ceiling_is_the_known_pro_pool_and_never_zero(): void {
		$this->assertSame( 240, WorkerConfig::job_credit_ceiling() );

		$this->options[ WorkerConfig::OPTION ] = WorkerAnswers::remembered( 'pro_managed', [], [ 'background' => [ 'monthly_credits' => 300 ] ] );
		$this->assertSame( 300, WorkerConfig::job_credit_ceiling() );

		$this->options[ WorkerConfig::OPTION ] = WorkerAnswers::remembered( 'pro_managed', [], [ 'background' => [ 'monthly_credits' => 0 ] ] );
		$this->assertSame( 240, WorkerConfig::job_credit_ceiling() );
		$this->assertSame( [], $this->requests );
	}
}
