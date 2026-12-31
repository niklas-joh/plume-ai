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
			'states of the section itself'  => [ '& p, &:hover, &::before{padding:0}', '& p{padding:0;}&:hover{padding:0;}&::before{padding:0;}' ],
			'room from the theme\'s scale'  => [ 'padding:0 var(--wp--preset--spacing--40)', 'padding:0 var(--wp--preset--spacing--40);' ],
			'faded and overlapping parts'   => [ '& p{opacity:0.6;margin-top:-40px;max-width:1140px}', '& p{opacity:0.6;margin-top:-40px;max-width:1140px;}' ],
			// With no box of its own, a section has nothing to hold its parts inside.
			'no say in how the section shows' => [ 'display:contents;padding:1rem;&.pl-section{display:contents}&:hover{display:var(--pl-zz);padding:0}& .pl-inner{display:grid}', 'padding:1rem;&:hover{padding:0;}& .pl-inner{display:grid;}' ],
			'counted steps'                 => [ '& .pl-items{counter-reset:step}& .pl-item{counter-increment:step}& .pl-item::before{content:counter(step)}', '& .pl-items{counter-reset:step;}& .pl-item{counter-increment:step;}& .pl-item::before{content:counter(step);}' ],
			// Words on a part painted in one of the page's colours have to show on it.
			'a part painted a page colour'  => [ '& .pl-item{background:var(--pl-deep)}', '& .pl-item{--pl-bg:var(--pl-deep);--pl-ink:var(--pl-deep-ink);--pl-button:var(--pl-deep-ink);--pl-button-ink:var(--pl-deep);color:var(--pl-deep-ink);background:var(--pl-deep);}' ],
			'a colour written for it wins'  => [ '& p::before{color:var(--pl-brand);background-color:var(--pl-soft)}', '& p::before{--pl-bg:var(--pl-soft);--pl-ink:var(--pl-soft-ink);--pl-button:var(--pl-brand);--pl-button-ink:var(--pl-brand-ink);color:var(--pl-soft-ink);color:var(--pl-brand);background-color:var(--pl-soft);}' ],
			'a section type named with _'   => [ '&.pl-call_to_action .pl-inner{padding:1rem}', '&.pl-call-to-action .pl-inner{padding:1rem;}' ],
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
			'a section pulled upwards'     => [ 'margin-top:-2rem' ],
			'the same worked out'          => [ 'margin-top:calc(0px - (99vh))' ],
			'and from the theme\'s scale'   => [ 'margin-top:calc(0px - var(--wp--preset--spacing--80))' ],
			'the same through a rule'      => [ '&.pl-section{margin:calc(0px - 40rem) 0}' ],
			'and through a counted one'    => [ '&:nth-child(2n + 1){margin-top:-9rem}' ],
			'a section with no box'        => [ 'display:contents' ],
			'and one through a rule'       => [ '&.pl-section{display:unset}' ],
			'an at-rule'                   => [ '@media (max-width:600px){& p{margin:0}}' ],
			'a broken-out rule'            => [ 'margin:0}body{opacity:0' ],
			'a closing style tag'          => [ 'margin:0</style><script>' ],
			'a custom property'            => [ 'padding:var(--wp--custom--gap)' ],
			'a step past a mark'           => [ '& ::after + div{margin:0}' ],
			'a step past a first line'     => [ '& ::first-line ~ *{opacity:0.5}' ],
			'an open bracket'              => [ 'width:calc(100%' ],
			'an open comment'              => [ 'width:0 /*' ],
			'a new line in a mark'         => [ "& p::before{content:\"\n\"}" ],
			'hidden in capitals'           => [ 'display:NONE' ],
			'faded out'                    => [ 'opacity:0' ],
			'no size'                      => [ 'font-size:0px' ],
			'no colour'                    => [ 'color:transparent' ],
			'shrunk away'                  => [ 'transform:scale(0)' ],
			'moved off the page'           => [ 'left:-9999px' ],
		];
	}

	#[DataProvider( 'refused' )]
	public function test_anything_else_is_dropped( string $written ): void {
		$this->assertSame( '', DesignCss::clean( $written ) );
	}

	public function test_styling_every_screen_gets_fixes_no_number_of_columns(): void {
		$this->assertSame(
			'& .pl-items{display:grid;grid-template-columns:repeat(auto-fit,minmax(16rem,1fr));}& .pl-item{margin:0;}',
			DesignCss::clean(
				'& .pl-items{display:grid;grid-template-columns:repeat(auto-fit,minmax(16rem,1fr));}& .pl-item{grid-column:span 2;margin:0;column-count:3}',
				true
			)
		);
		$this->assertSame( '', DesignCss::clean( 'grid-template-columns:1fr 2fr;flex-wrap:nowrap', true ) );
		$this->assertSame( 'grid-template-columns:1fr 2fr;', DesignCss::clean( 'grid-template-columns:1fr 2fr' ) );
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
