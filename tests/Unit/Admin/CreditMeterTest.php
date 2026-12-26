<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\CreditMeter;

class CreditMeterTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'esc_attr' )->alias( static fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES ) );
		Functions\when( 'esc_html' )->alias( static fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES ) );
		Functions\when( 'esc_attr__' )->alias( static fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function rendered( int $used, int $limit ): string {
		ob_start();
		CreditMeter::render( $used, $limit );
		return (string) ob_get_clean();
	}

	/**
	 * @return array<string, array{int, int, string, bool}>
	 */
	public static function amounts(): array {
		return [
			'nothing used'        => [ 0, 100, '0', false ],
			'most used'           => [ 82, 100, '82', false ],
			'all used'            => [ 100, 100, '100', true ],
			'over the limit'      => [ 120, 100, '100', true ],
			'a limit of nothing'  => [ 0, 0, '100', true ],
		];
	}

	/**
	 * The bar is named, carries its value as a percentage and turns red only at the limit.
	 *
	 * @dataProvider amounts
	 */
	public function test_the_bar_shows_the_share_of_credits_used( int $used, int $limit, string $percent, bool $exhausted ): void {
		$class = $exhausted ? 'plume-progress plume-progress--exhausted' : 'plume-progress';

		$this->assertSame(
			sprintf( '<progress class="%1$s" max="100" value="%2$s" aria-label="Monthly credit usage">%2$s%%</progress>', $class, $percent ),
			$this->rendered( $used, $limit )
		);
	}

	public function test_a_part_percentage_is_read_out_whole_but_is_not_yet_red(): void {
		$this->assertSame(
			'<progress class="plume-progress" max="100" value="99.5" aria-label="Monthly credit usage">100%</progress>',
			$this->rendered( 199, 200 )
		);
	}

	public function test_the_bars_name_is_escaped(): void {
		Functions\when( 'esc_attr__' )->alias( static fn() => htmlspecialchars( '"><script>', ENT_QUOTES ) );

		$this->assertStringNotContainsString( '<script>', $this->rendered( 1, 100 ) );
	}
}
