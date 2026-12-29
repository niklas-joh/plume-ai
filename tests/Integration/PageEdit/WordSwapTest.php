<?php
/**
 * A change of words only, made from chat without a second AI request.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\ChatChange;
use Plume\PageEdit\KeptChange;
use Plume\PageEdit\WordSwap;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Words are swapped on real saved pages. Anything that cannot be placed safely is left to the
 * request that works a change out.
 *
 * @group integration
 */
class WordSwapTest extends IntegrationTestCase {

	/**
	 * How many requests reached the managed service.
	 *
	 * @var int
	 */
	private int $calls = 0;

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->calls = 0;
		add_filter( 'pre_http_request', [ $this, 'service' ], 10, 3 );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'service' ], 10 );
		parent::tearDown();
	}

	/**
	 * Stands in for the managed service, and fails: only the count matters here.
	 */
	public function service( $preempt, array $args, string $url ): array {
		if ( str_ends_with( $url, '/v1/chat' ) ) {
			++$this->calls;
		}

		return [
			'headers'  => [],
			'body'     => '{}',
			'response' => [
				'code'    => 500,
				'message' => 'No',
			],
			'cookies'  => [],
		];
	}

	public function test_words_are_swapped_without_asking_the_model(): void {
		$id = $this->page(
			self::paragraph( 'From Tuesday to Saturday we open at eight.' )
			. self::paragraph( 'On Sundays we open at <strong>ten</strong> and close early.' )
			. self::paragraph( 'We&#8217;re closed on Mondays.' )
		);

		$result = $this->ask(
			$id,
			[
				[ 'we open at eight', 'we open at seven' ],
				[ "We're closed on Mondays", "We're closed on Fridays" ],
			]
		);

		$this->assertTrue( $result['ready'] );
		$this->assertSame( 0, $result['credits'] );
		$this->assertSame( 0, $this->calls );
		$kept = KeptChange::find( $result['change'], get_current_user_id(), $id );
		$this->assertSame(
			[ 'From Tuesday to Saturday we open at seven.', "We're closed on Fridays." ],
			array_column( $kept['changes'], 'after' )
		);
		$this->assertStringContainsString( 'we open at eight', get_post( $id )->post_content, 'Nothing is saved yet.' );
	}

	/**
	 * Words that cannot be placed safely go to the second request instead.
	 */
	public function test_words_that_do_not_match_are_left_to_the_model(): void {
		$id = $this->page( self::paragraph( 'On Sundays we open at ten.' ) );

		$result = $this->ask( $id, [ [ 'open at noon', 'open at nine' ] ] );

		$this->assertSame( 1, $this->calls );
		$this->assertSame( '', $result['change'] );
	}

	/**
	 * @dataProvider unsafe_swaps
	 */
	public function test_nothing_is_swapped_when_it_cannot_be_done_safely( string $content, mixed $words ): void {
		$this->assertNull( WordSwap::operations( $content, $words ) );
	}

	public static function unsafe_swaps(): array {
		$one   = static fn( string $find, string $replace = 'nine' ): array => [
			[
				'find'    => $find,
				'replace' => $replace,
			],
		];
		$page  = self::paragraph( 'We open at ten.' );
		$table = "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody><tr><td>Sunday</td><td>ten</td></tr></tbody></table></figure>\n<!-- /wp:table -->";

		return [
			'the words are not there'          => [ $page, $one( 'noon' ) ],
			'twice in one paragraph'           => [ self::paragraph( 'ten till ten' ), $one( 'ten' ) ],
			'again in a table'                 => [ $page . $table, $one( 'ten' ) ],
			'only in a table'                  => [ $table, $one( 'ten' ) ],
			'only part of a longer word'       => [ self::paragraph( 'We often open.' ), $one( 'ten' ) ],
			'only part of a longer number'     => [ self::paragraph( 'Call after 15.' ), $one( '5', '6' ) ],
			'only part of a decimal'           => [ self::paragraph( 'Version 1.5 is out.' ), $one( '5', '6' ) ],
			'only in a link address'           => [ self::paragraph( 'Visit <a href="/shop">us</a> today.' ), $one( 'shop', 'store' ) ],
			'a new link'                       => [ $page, $one( 'ten', '[ten](https://example.org)' ) ],
			'a new line'                       => [ $page, $one( 'ten', "nine\nsharp" ) ],
			'a character nobody can see'       => [ $page, $one( 'ten', "ni\u{200B}ne" ) ],
			'a line separator'                 => [ $page, $one( 'ten', "ni\u{2028}ne" ) ],
			'far too many words to find'       => [ $page, $one( str_repeat( 'a', 40000 ) ) ],
			'nothing to find'                  => [ $page, $one( ' ' ) ],
			'not a list of pairs'              => [ $page, [ 'ten' ] ],
			'a pair without words'             => [ $page, [ [ 'find' => 'ten' ] ] ],
			'no pairs'                         => [ $page, [] ],
			'the same words twice'             => [ $page, array_merge( $one( 'ten' ), $one( 'ten', 'noon' ) ) ],
			'two that overlap'                 => [ $page, array_merge( $one( 'open at', 'start at' ), $one( 'at ten', 'at nine' ) ) ],
			'one good and one missing'         => [ $page, array_merge( $one( 'ten' ), $one( 'noon' ) ) ],
			'more pairs than one change takes' => [ $page, array_merge( ...array_fill( 0, 11, $one( 'ten' ) ) ) ],
		];
	}

	public function test_words_swapped_in_one_paragraph_become_one_change(): void {
		$content = "<!-- wp:group -->\n<div class=\"wp-block-group\">" . self::paragraph( 'We open at ten &amp; close at five.' ) . "</div>\n<!-- /wp:group -->";

		$operations = WordSwap::operations(
			$content,
			[
				[
					'find'    => 'at five',
					'replace' => 'at six',
				],
				[
					'find'    => 'at ten &amp; close',
					'replace' => 'at nine & close',
				],
			]
		);

		$this->assertSame(
			[
				[
					'op'   => 'text',
					'part' => 2,
					'text' => 'We open at nine & close at six.',
				],
			],
			$operations
		);
	}

	private static function paragraph( string $words ): string {
		return "<!-- wp:paragraph -->\n<p>{$words}</p>\n<!-- /wp:paragraph -->";
	}

	private function page( string $content ): int {
		return self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => wp_slash( $content ),
			]
		);
	}

	/**
	 * @param array<int, array{0: string, 1: string}> $pairs
	 */
	private function ask( int $id, array $pairs ): array {
		$words = array_map(
			static fn( array $pair ): array => [
				'find'    => $pair[0],
				'replace' => $pair[1],
			],
			$pairs
		);

		return ChatChange::prepare(
			$id,
			[
				[
					'role'    => 'user',
					'content' => 'Change the opening times.',
				],
			],
			'turn-1',
			'chat',
			$words
		);
	}
}
