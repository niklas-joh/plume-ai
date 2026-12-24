<?php
declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\RunErrors;

class RunErrorsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Every code the engine or the proposal applier writes.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function known_codes(): array {
		return array_map(
			static fn( string $code ): array => [ $code ],
			[
				'queue_unavailable'           => 'queue_unavailable',
				'state_not_saved'             => 'state_not_saved',
				'budget_reached'              => 'budget_reached',
				'step_limit'                  => 'step_limit',
				'step_exception'              => 'step_exception',
				'step_died'                   => 'step_died',
				'run_interrupted'             => 'run_interrupted',
				'unknown_skill'               => 'unknown_skill',
				'runs_off'                    => 'runs_off',
				'user_gone'                   => 'user_gone',
				'capability_lost'             => 'capability_lost',
				'apply_interrupted'           => 'apply_interrupted',
				'apply_exception'             => 'apply_exception',
				'connection_not_chosen'       => 'connection_not_chosen',
				'provider_key_missing'        => 'provider_key_missing',
				'rate_limit_exceeded'         => 'rate_limit_exceeded',
				'request_timeout'             => 'request_timeout',
				'provider_error'              => 'provider_error',
				'idea_unreadable'             => 'idea_unreadable',
				'post_empty'                  => 'post_empty',
				'unexpected_charge'           => 'unexpected_charge',
				'proposal_refused'            => 'proposal_refused',
				'background_budget_exhausted' => 'background_budget_exhausted',
				'background_run_limit'        => 'background_run_limit',
				'background_runs_limit'       => 'background_runs_limit',
				'background_busy'             => 'background_busy',
				'background_unavailable'      => 'background_unavailable',
				'background_jobs_limit'       => 'background_jobs_limit',
				'background_unbilled_limit'   => 'background_unbilled_limit',
				'background_batch_unavailable' => 'background_batch_unavailable',
				'background_job_pending'      => 'background_job_pending',
				'background_job_not_found'    => 'background_job_not_found',
				'background_job_refused'      => 'background_job_refused',
				'background_job_failed'       => 'background_job_failed',
				'background_job_expired'      => 'background_job_expired',
				'results_timeout'             => 'results_timeout',
			]
		);
	}

	/**
	 * @dataProvider known_codes
	 */
	public function test_every_known_code_has_its_own_message_and_next_step( string $code ): void {
		$text    = RunErrors::describe( $code );
		$general = RunErrors::describe( 'no_such_code' );

		$this->assertNotSame( '', $text['message'] );
		$this->assertNotSame( '', $text['next'] );
		$this->assertNotSame( $general['message'], $text['message'] );
	}

	public function test_an_unknown_code_gets_the_general_text_and_the_code_is_never_echoed(): void {
		$text = RunErrors::describe( 'my_skill_exploded_<b>' );

		$this->assertSame( 'Something went wrong while this ran.', $text['message'] );
		$this->assertStringNotContainsString( 'my_skill', $text['message'] . $text['next'] );
		$this->assertSame( [ 'message', 'next' ], array_keys( $text ) );
	}

	public function test_an_empty_code_also_gets_the_general_text(): void {
		$this->assertSame( RunErrors::describe( 'x' ), RunErrors::describe( '' ) );
	}

	public function test_the_texts_are_strings_with_no_markup(): void {
		foreach ( array_keys( self::known_codes() ) as $code ) {
			foreach ( RunErrors::describe( $code ) as $part ) {
				$this->assertIsString( $part );
				$this->assertSame( $part, strip_tags( $part ) );
			}
		}
	}

	public function test_a_full_stop_ends_every_sentence_and_no_en_or_em_dash_is_used(): void {
		foreach ( array_keys( self::known_codes() ) as $code ) {
			foreach ( RunErrors::describe( $code ) as $part ) {
				$this->assertStringEndsWith( '.', $part );
				$this->assertStringNotContainsString( "\u{2013}", $part );
				$this->assertStringNotContainsString( "\u{2014}", $part );
			}
		}
	}

	public function test_the_background_sentences_name_no_amount_and_unexpected_charge_is_unchanged(): void {
		foreach ( [ 'background_budget_exhausted', 'background_run_limit', 'background_runs_limit', 'background_busy', 'background_unavailable' ] as $code ) {
			foreach ( RunErrors::describe( $code ) as $part ) {
				$this->assertSame( 0, preg_match( '/\d/', $part ), $code . ' must not name a figure' );
			}
		}
		$this->assertSame(
			'The request was charged, which a background run should never be.',
			RunErrors::describe( 'unexpected_charge' )['message']
		);
	}

	/**
	 * The agreed copy for the batch codes, word for word.
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public static function batch_copy(): array {
		return [
			'jobs limit'          => [ 'background_jobs_limit', 'Too many background requests were waiting at once.', 'Try again a little later.' ],
			'unbilled limit'      => [ 'background_unbilled_limit', 'Plume has reached this month\'s limit for requests of this kind.', 'Try again next month.' ],
			'batch unavailable'   => [ 'background_batch_unavailable', 'Plume\'s background service is not available for this request right now.', 'Try again later.' ],
			'job pending'         => [ 'background_job_pending', 'A request from this run was still waiting for its result.', 'Nothing new was sent.' ],
			'job not found'       => [ 'background_job_not_found', 'Plume could not find the result it was waiting for.', 'Try again later.' ],
			'job refused'         => [ 'background_job_refused', 'The AI model declined this request.', 'Try a different topic.' ],
			'job failed'          => [ 'background_job_failed', 'The request could not be completed.', 'Try again later.' ],
			'job expired'         => [ 'background_job_expired', 'The result did not arrive in time.', 'Try again later.' ],
			'results timeout'     => [ 'results_timeout', 'The results did not arrive within about a day, so the run stopped.', 'Check Needs your review for anything it had already prepared.' ],
		];
	}

	/**
	 * @dataProvider batch_copy
	 */
	public function test_the_batch_sentences_are_the_agreed_copy( string $code, string $message, string $next ): void {
		$this->assertSame( [ 'message' => $message, 'next' => $next ], RunErrors::describe( $code ) );
	}

	/**
	 * Nothing about a charge is promised or denied, and no figure or retry is promised.
	 */
	public function test_the_batch_sentences_make_no_claim_about_charges_or_retries(): void {
		foreach ( self::batch_copy() as [ $code ] ) {
			$text = implode( ' ', RunErrors::describe( $code ) );
			$this->assertDoesNotMatchRegularExpression( '/charge|credit|refund|cost|paid/i', $text, $code );
			$this->assertDoesNotMatchRegularExpression( '/\d/', $text, $code );
		}
	}

	public function test_a_site_with_nowhere_to_send_background_work_is_told_why(): void {
		$this->assertStringContainsString( 'no AI provider it can use', RunErrors::describe( 'background_no_provider' )['message'] );
		$this->assertStringContainsString( 'included service is not available', RunErrors::describe( 'background_service_unavailable' )['message'] );
	}

	/**
	 * Every refusal the managed service can answer a background request with is worded, apart from those only a
	 * bug in the plugin can cause.
	 */
	public function test_every_code_the_service_answers_with_has_its_own_sentence(): void {
		$codes = [];
		foreach ( (array) glob( dirname( __DIR__, 4 ) . '/plume-proxy/src/*.ts' ) as $file ) {
			if ( ! str_ends_with( (string) $file, '.test.ts' ) ) {
				preg_match_all( "/'(background_[a-z_]+)'/", (string) file_get_contents( (string) $file ), $found );
				$codes = array_merge( $codes, $found[1] );
			}
		}
		// The first three are names in the Worker's code, not refusals. The rest only a malformed request gets.
		$codes = array_diff(
			array_unique( $codes ),
			[ 'background_counter_missing', 'background_job', 'background_batch' ],
			[ 'background_run_required', 'background_feature_unsupported', 'background_bad_request' ]
		);

		$this->assertContains( 'background_jobs_limit', $codes, 'The scan found nothing, so it would pass for the wrong reason.' );
		$general = RunErrors::describe( 'a_code_nobody_wrote_a_sentence_for' );
		foreach ( $codes as $code ) {
			$this->assertNotSame( $general, RunErrors::describe( $code ), "{$code} reads as the general sentence." );
		}
	}
}
