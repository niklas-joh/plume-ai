<?php
/**
 * Which drafts are plain enough to show in the site's theme.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Modules\Chat\PlainWriting;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\PostSaver;

/**
 * Ordinary writing passes as the saver stores it, and anything that could keep words off the
 * screen does not.
 *
 * @since NEXT_VERSION
 */
class PlainWritingTest extends IntegrationTestCase {

	public function test_ordinary_markdown_passes_as_it_is_saved(): void {
		$markdown = <<<'MD'
Opening with **bold**, *italic*, ~~struck~~, `code`, a [link](https://example.com/a?x[]=1), a [page](/contact "") and <hello@example.com>.

## A heading

### A smaller one

- one
- two
  - nested [link](mailto:hello@example.com)

1. first

   with a second paragraph
2. second

> A quote.
>
> - with a list

| Left | Right |
|:-----|------:|
| a    | b     |

```js
let a = 1 < 2; // <script>
```

---

Emoji 👨‍👩‍👧 and می‌خواهم, x<sup>2</sup>.
MD;

		$saved = ( new PostSaver() )->content( $markdown );

		$this->assertTrue( PlainWriting::accepts( $saved ), $saved );
	}

	public function test_the_editors_own_block_shapes_pass(): void {
		$blocks = '<!-- wp:list {"ordered":true,"start":3} --><ol start="3" class="wp-block-list"><!-- wp:list-item --><li>one</li><!-- /wp:list-item --></ol><!-- /wp:list -->'
			. "\n\n" . '<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Said.</p><!-- /wp:paragraph --><cite>Them</cite></blockquote><!-- /wp:quote -->'
			. "\n\n" . '<!-- wp:preformatted --><pre class="wp-block-preformatted">as typed</pre><!-- /wp:preformatted -->';

		$this->assertTrue( PlainWriting::accepts( $blocks ) );
	}

	public function test_a_picture_from_the_library_passes_in_any_size(): void {
		$id    = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$full  = wp_get_attachment_url( $id );
		$sized = wp_get_attachment_image_url( $id, 'medium' );
		$this->assertNotSame( $full, $sized );

		foreach ( [ $full, $sized ] as $url ) {
			$saved = ( new PostSaver() )->content( "![A field]({$url})" );
			$this->assertTrue( PlainWriting::accepts( $saved ), $saved );
		}

		$made_up = str_replace( '.jpg', '-9x9.jpg', $full );
		$this->assertFalse( PlainWriting::accepts( "<!-- wp:paragraph -->\n<p><img src=\"{$made_up}\" alt=\"\"></p>\n<!-- /wp:paragraph -->" ) );
		$this->assertFalse( PlainWriting::accepts( "<!-- wp:paragraph -->\n<p><img src=\"{$full}\" srcset=\"{$full} 2x\"></p>\n<!-- /wp:paragraph -->" ) );
	}

	public function test_the_sizes_of_a_very_large_photo_pass_too(): void {
		add_filter( 'big_image_size_threshold', static fn(): int => 400 );
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		// The stored file is now the scaled one, and its sizes keep the uploaded name.
		$this->assertStringContainsString( '-scaled', (string) wp_get_attachment_url( $id ) );
		$sized = (string) wp_get_attachment_image_url( $id, 'medium' );
		$this->assertStringNotContainsString( '-scaled', $sized );

		$saved = ( new PostSaver() )->content( "![A field]({$sized})" );
		$this->assertTrue( PlainWriting::accepts( $saved ), $saved );
	}

	public function test_the_sizes_of_a_turned_photo_pass_too(): void {
		// Copied to a name that does not itself say "rotated".
		$photo = get_temp_dir() . 'turned.jpg';
		copy( DIR_TESTDATA . '/images/test-image-rotated-90ccw.jpg', $photo );
		$id = self::factory()->attachment->create_upload_object( $photo );
		$this->assertStringContainsString( '-rotated', (string) wp_get_attachment_url( $id ) );
		$sized = (string) wp_get_attachment_image_url( $id, 'medium' );
		$this->assertStringNotContainsString( '-rotated', $sized );

		$saved = ( new PostSaver() )->content( "![A field]({$sized})" );
		$this->assertTrue( PlainWriting::accepts( $saved ), $saved );
	}

	/**
	 * @dataProvider refused_html
	 *
	 * @param string $html Inside a paragraph.
	 */
	public function test_refuses_in_a_paragraph( string $html ): void {
		$this->assertFalse( PlainWriting::accepts( "<!-- wp:paragraph -->\n<p>{$html}</p>\n<!-- /wp:paragraph -->" ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function refused_html(): array {
		return [
			'a style'                   => [ '<strong style="display:none">words</strong>' ],
			'a class'                   => [ '<em class="screen-reader-text">words</em>' ],
			'a hidden attribute'        => [ '<em hidden>words</em>' ],
			'hidden from readers'       => [ '<em aria-hidden="true">words</em>' ],
			'a data attribute'          => [ '<em data-wp-bind="x">words</em>' ],
			'a title'                   => [ '<a href="/a" title="more">words</a>' ],
			'a span'                    => [ '<span>words</span>' ],
			'small print'               => [ '<small>words</small>' ],
			'text raised twice'         => [ '<sup><sup>words</sup></sup>' ],
			'raised then lowered'       => [ '<sup><sub>words</sub></sup>' ],
			'raised after stray ends'   => [ '</sup></sup><sup><sup>words</sup></sup>' ],
			'a tag inside itself'       => [ '<kbd><em><kbd>words</kbd></em></kbd>' ],
			'a tag left open'           => [ '<sup>words' ],
			'a link left open'          => [ '<a href="https://example.com">words' ],
			'ends in the wrong order'   => [ '<em><strong>words</em></strong>' ],
			'a script'                  => [ '<script>document.title=1</script>' ],
			'a drawing'                 => [ '<svg><text>words</text></svg>' ],
			'a comment'                 => [ 'a <!-- hidden --> b' ],
			'a script link'             => [ '<a href="java&#9;script:alert(1)">words</a>' ],
			'a link to nowhere'         => [ '<a href="">words</a>' ],
			'an empty link'             => [ '<a href="https://example.com"></a>' ],
			'a link of joiners only'    => [ '<a href="https://example.com">&#8204;&#8205;</a>' ],
			'an empty link left open'   => [ '<a href="https://example.com">' ],
			'zero width characters'     => [ 'a&#8203;b' ],
			'reordered text'            => [ 'a&#8238;b' ],
			'tag characters'            => [ 'a&#917601;' ],
			'a picture from elsewhere'  => [ '<img src="https://example.com/p.png" alt="">' ],
			'an unfinished tag'         => [ 'words <em class="' ],
		];
	}

	/**
	 * @dataProvider refused_blocks
	 *
	 * @param string $content A whole body.
	 */
	public function test_refuses_as_a_body( string $content ): void {
		$this->assertFalse( PlainWriting::accepts( $content ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function refused_blocks(): array {
		$paragraph = "<!-- wp:paragraph -->\n<p>a</p>\n<!-- /wp:paragraph -->";

		return [
			'a tag opened before each part' => [ "<!-- wp:paragraph -->\n<sup><p>a</p>\n<!-- /wp:paragraph -->" ],
			'a tag around an inner block'   => [ '<!-- wp:list --><ul><!-- wp:list-item --><li><sup>a<!-- wp:list --><ul><!-- wp:list-item --><li>b</li><!-- /wp:list-item --></ul><!-- /wp:list --></sup></li><!-- /wp:list-item --></ul><!-- /wp:list -->' ],
			'a tag around a quoted block'   => [ '<!-- wp:quote --><blockquote><sub><!-- wp:paragraph --><p>a</p><!-- /wp:paragraph --></sub></blockquote><!-- /wp:quote -->' ],
			'a block comment that is broken' => [ '<!-- wp:paragraph {not json} --><p>a</p><!-- /wp:paragraph -->' ],
			'a heading inside a heading'  => [ '<!-- wp:quote --><blockquote><h6><blockquote><h5>a</h5></blockquote></h6></blockquote><!-- /wp:quote -->' ],
			'a heading around a block'    => [ '<!-- wp:quote --><blockquote><h6><!-- wp:paragraph --><p>a</p><!-- /wp:paragraph --></h6></blockquote><!-- /wp:quote -->' ],
			'raw HTML'                    => [ "<!-- wp:html -->\n<p>a</p>\n<!-- /wp:html -->" ],
			'a block that fills itself'   => [ '<!-- wp:latest-posts /-->' ],
			'a block inside another'      => [ '<!-- wp:list --><ul><!-- wp:latest-posts /--></ul><!-- /wp:list -->' ],
			'block metadata'              => [ '<!-- wp:paragraph {"metadata":{"blockVisibility":false}} --><p>a</p><!-- /wp:paragraph -->' ],
			'a block style'               => [ '<!-- wp:paragraph {"style":{"color":{"text":"#fff"}}} --><p>a</p><!-- /wp:paragraph -->' ],
			'a block class'               => [ '<!-- wp:paragraph {"className":"x"} --><p>a</p><!-- /wp:paragraph -->' ],
			'a page break'                => [ $paragraph . "\n\n<!--nextpage-->\n\n" . $paragraph ],
			'a read more mark'            => [ $paragraph . "\n\n<!--more-->" ],
			'words between blocks'        => [ $paragraph . "\n\nloose words\n\n" . $paragraph ],
			'a class core does not write' => [ '<!-- wp:heading --><h2 class="has-white-color">a</h2><!-- /wp:heading -->' ],
		];
	}
}
