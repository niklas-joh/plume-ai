<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Runs\RunErrors;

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
				'unknown_skill'               => 'unknown_skill',
				'runs_off'                    => 'runs_off',
				'user_gone'                   => 'user_gone',
				'capability_lost'             => 'capability_lost',
				'apply_interrupted'           => 'apply_interrupted',
				'apply_exception'             => 'apply_exception',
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
}
