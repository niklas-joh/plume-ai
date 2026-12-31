<?php
/**
 * Unit tests for the safety check on the styling an AI writes.
 *
 * @package Plume\Tests\Unit\PageMake
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\PageMake;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plume\PageMake\DesignCss;

/**
 * Only styling of the section itself gets through, and nothing that loads, hides or writes words.
 */
class DesignCssTest extends TestCase {

	/**
	 * @return array<string, array{string, string}> Written, and what is kept of it.
	 */
	public static function kept(): array {
		return [
			'the section itself'            => [ 'padding:2rem;color:var(--pl-ink)', 'padding:2rem;color:var(--pl-ink);' ],
			'a part of it'                  => [ '& .pl-title{font-size:clamp(2rem, 6vw, 5rem)}', '& .pl-title{font-size:clamp(2rem, 6vw, 5rem);}' ],
			'a list of parts, one rule each' => [ '& h2, & .pl-text{margin:0}', '& h2{margin:0;}& .pl-text{margin:0;}' ],
			'a mark before a heading'       => [ '& .pl-title::before{content:"";display:block}', '& .pl-title::before{content:"";display:block;}' ],
			'a theme font'                  => [ 'font-family:var(--wp--preset--font-family--manrope)', 'font-family:var(--wp--preset--font-family--manrope);' ],
			'its own rules after its own'   => [ '& p{margin:0}padding:1rem', 'padding:1rem;& p{margin:0;}' ],
		];
	}

	#[DataProvider( 'kept' )]
	public function test_allowed_styling_is_kept( string $written, string $kept ): void {
		$this->assertSame( $kept, DesignCss::clean( $written ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function refused(): array {
		return [
			'a colour outside the palette' => [ 'color:red' ],
			'a written colour'             => [ 'color:#ff0000' ],
			'a font the theme lacks'       => [ 'font-family:Georgia' ],
			'something loaded'             => [ 'background-image:url(https://example.com/x.png)' ],
			'words of its own'             => [ '& p::after{content:"Buy now"}' ],
			'something hidden'             => [ '& p{display:none}' ],
			'something over the site'      => [ 'position:fixed' ],
			'a neighbour of the section'   => [ '& ~ .wp-block-group{opacity:0.5}' ],
			'a parent of a part'           => [ '& body:has(.pl-title){opacity:0.5}' ],
			'an at-rule'                   => [ '@media (max-width:600px){& p{margin:0}}' ],
			'a broken-out rule'            => [ 'margin:0}body{opacity:0' ],
			'a closing style tag'          => [ 'margin:0</style><script>' ],
			'a custom property'            => [ 'margin:var(--wp--custom--gap)' ],
		];
	}

	#[DataProvider( 'refused' )]
	public function test_anything_else_is_dropped( string $written ): void {
		$this->assertSame( '', DesignCss::clean( $written ) );
	}

	public function test_nothing_that_is_not_text_is_read(): void {
		$this->assertSame( '', DesignCss::clean( [ 'margin:0' ] ) );
	}

	public function test_pieces_joined_keep_every_piece_of_the_section_before_any_rule(): void {
		$this->assertSame(
			'margin:0;padding:1rem;& p{margin:0;}& h2{margin:0;}',
			DesignCss::join( 'margin:0;& p{margin:0;}', '', 'padding:1rem;& h2{margin:0;}' )
		);
	}
}
