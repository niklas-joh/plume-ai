<?php
/**
 * Unit tests for the questions about a new site.
 *
 * @package Plume\Pro\Tests\Unit\SiteSetup
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\SiteSetup;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plume\Pro\SiteSetup\SetupQuestions;

/**
 * What each answer does, and what is remembered as typed.
 */
class SetupQuestionsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\when( 'wp_check_invalid_utf8' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( string $text ): string => trim( $text ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_every_question_has_words_and_leads_to_a_known_kind_of_page(): void {
		$all = SetupQuestions::all();

		$this->assertCount( 18, $all );
		$this->assertNotContains( SetupQuestions::REACH, SetupQuestions::ids() );
		foreach ( $all as $id => $question ) {
			$this->assertNotSame( '', $question['fits'], $id );
			$this->assertNotSame( '', $question['ask'], $id );
			$kinds = array_column( $question['rules'] ?? [], 1 );
			if ( ! empty( $question['adds'] ) ) {
				$kinds[] = $question['adds'];
			}
			foreach ( $kinds as $kind ) {
				$this->assertArrayHasKey( $kind, SetupQuestions::kinds(), $id );
			}
		}
		foreach ( SetupQuestions::STANDARD as $id ) {
			$this->assertArrayHasKey( $id, $all );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string[], 3: string[]}>
	 */
	public static function rules(): array {
		return [
			'prices filled in'   => [ 'prices', 'fill', [ 'prices' ], [] ],
			'prices depend'      => [ 'prices', 'depends', [], [ 'prices' ] ],
			'no prices'          => [ 'prices', 'none', [], [ 'prices' ] ],
			'story'              => [ 'story', 'Long ago.', [ 'about' ], [] ],
			'people'             => [ 'people', 'Sam.', [ 'about' ], [] ],
			'menu shown'         => [ 'food_menu', 'yes', [ 'menu' ], [] ],
			'menu not shown'     => [ 'food_menu', 'no', [], [ 'menu' ] ],
			'work shown'         => [ 'work', 'yes', [ 'work' ], [] ],
			'work not shown'     => [ 'work', 'no', [], [ 'work' ] ],
			'courses'            => [ 'courses', 'Piano.', [ 'courses' ], [] ],
			'rooms'              => [ 'rooms', 'Two.', [ 'rooms' ], [] ],
			'events'             => [ 'events', 'Tuesdays.', [ 'events' ], [] ],
			'join'               => [ 'join', 'Turn up.', [ 'join' ], [] ],
			'support'            => [ 'support', 'Give.', [ 'support' ], [] ],
			'common questions'   => [ 'common', 'Parking?', [ 'questions' ], [] ],
			'offer does nothing' => [ 'offer', 'Bread.', [], [] ],
			'choice does nothing' => [ 'first_step', 'call', [], [] ],
			'area does nothing'  => [ 'area', 'Bristol.', [], [] ],
			'customers'          => [ 'customers', 'both', [], [] ],
			'booking'            => [ 'booking', 'page', [], [] ],
			'table'              => [ 'table', 'online', [], [] ],
			'delivery'           => [ 'delivery', 'deliver', [], [] ],
		];
	}

	#[DataProvider( 'rules' )]
	public function test_each_answer_adds_or_drops_its_page( string $id, string $value, array $add, array $drop ): void {
		$answers = SetupQuestions::answer( [ $id ], [], [ $id => $value ] );

		$this->assertSame(
			[
				'add'  => $add,
				'drop' => $drop,
			],
			SetupQuestions::effects( $answers )
		);
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: string[]}>
	 */
	public static function contact_answers(): array {
		$all = [ 'Email', 'Phone', 'Address', 'Opening hours' ];

		return [
			'question skipped' => [ [], $all ],
			'none given'       => [ [ 'reach' => [ 'email' => ' ' ] ], $all ],
			'some given'       => [ [ 'reach' => [ 'email' => 'a@example.net' ] ], [ 'Phone', 'Address', 'Opening hours' ] ],
			'all given'        => [
				[
					'reach' => [
						'email'   => 'a@example.net',
						'phone'   => '0123',
						'address' => 'High Street',
						'hours'   => 'Monday',
					],
				],
				[],
			],
		];
	}

	#[DataProvider( 'contact_answers' )]
	public function test_contact_details_not_given_are_named_as_left_out( array $sent, array $left_out ): void {
		$this->assertSame( $left_out, SetupQuestions::left_out( SetupQuestions::answer( [], [], $sent ) ) );
	}

	public function test_a_changed_or_emptied_answer_replaces_the_old_one(): void {
		$asked   = [ 'prices', 'story' ];
		$answers = SetupQuestions::answer(
			$asked,
			[],
			[
				'prices' => 'fill',
				'story'  => ' Long ago. ',
			]
		);
		$answers = SetupQuestions::answer(
			$asked,
			$answers,
			[
				'prices' => 'none',
				'story'  => '',
			]
		);

		$this->assertSame( [ 'prices' ], array_keys( $answers ) );
		$this->assertSame(
			[
				'add'  => [],
				'drop' => [ 'prices' ],
			],
			SetupQuestions::effects( $answers )
		);
		$this->assertSame( [], SetupQuestions::answer( $asked, $answers, [ 'prices' => 'no-such-choice' ] ) );
	}

	public function test_a_question_that_was_not_asked_is_ignored(): void {
		$this->assertSame(
			[],
			SetupQuestions::answer(
				[ 'offer' ],
				[],
				[
					'story'   => 'Long ago.',
					'invented' => 'x',
				]
			)
		);
	}

	public function test_only_what_was_typed_is_known_and_the_writer_gets_each_answer_with_its_question(): void {
		$answers = SetupQuestions::answer(
			[ 'offer', 'first_step' ],
			[],
			[
				'offer'      => str_repeat( 'a', 700 ),
				'first_step' => 'call',
				'reach'      => [
					'email' => 'we@example.org',
					'phone' => '',
					'fax'   => '1',
				],
			]
		);

		$this->assertSame( [ str_repeat( 'a', 600 ), 'we@example.org' ], SetupQuestions::typed( $answers ) );
		$said = SetupQuestions::said( $answers );
		$this->assertSame( [ 'Call or write to us', 'we@example.org' ], array_column( array_slice( $said, 1 ), 'answer' ) );
		$this->assertSame( 'What should visitors do first?', $said[1]['question'] );
	}

	public function test_the_screen_gets_the_picked_questions_and_how_to_reach_them_last(): void {
		$shown = SetupQuestions::for_screen( [ 'first_step', 'nonsense', 'offer' ] );

		$this->assertSame( [ 'first_step', 'offer', 'reach' ], array_column( $shown, 'id' ) );
		$this->assertSame( [ 'choice', 'box', 'boxes' ], array_column( $shown, 'type' ) );
		$this->assertSame( [ 'email', 'phone', 'address', 'hours' ], array_column( $shown[2]['fields'], 'id' ) );
		$this->assertSame( [ 'call', 'book', 'buy', 'visit' ], array_column( $shown[0]['choices'], 'id' ) );
	}
}
