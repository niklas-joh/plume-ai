<?php
/**
 * Reading block markup by position, so a change can be spliced in without rewriting the page.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\BlockTree;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Real WordPress, because the parser is built on its block processor.
 *
 * @group integration
 */
class BlockTreeTest extends IntegrationTestCase {

	/**
	 * @dataProvider broken_markup
	 */
	public function test_markup_that_is_broken_is_never_spliced_into( string $content ): void {
		$this->assertNull( BlockTree::parse( $content ) );
	}

	public static function broken_markup(): array {
		return [
			'a block never closed'    => [ '<!-- wp:group --><div></div>' ],
			'a closer with no opener' => [ '<p>a</p><!-- /wp:paragraph -->' ],
			'blocks closed crosswise' => [ '<!-- wp:group --><!-- wp:column --><!-- /wp:group --><!-- /wp:column -->' ],
			'unreadable settings'     => [ '<!-- wp:spacer {"height":} /-->' ],
		];
	}

	public function test_each_block_and_loose_text_is_found_where_it_stands(): void {
		$content = "<p>Loose</p>\n<!-- wp:group --><div><!-- wp:spacer /--></div><!-- /wp:group -->";

		$nodes = BlockTree::parse( $content );

		$this->assertSame( [ null, 'core/group' ], array_column( $nodes, 'name' ) );
		$this->assertSame( "<p>Loose</p>\n", substr( $content, $nodes[0]['start'], $nodes[0]['end'] - $nodes[0]['start'] ) );
		$this->assertSame( '<!-- wp:spacer /-->', substr( $content, $nodes[1]['children'][0]['start'], $nodes[1]['children'][0]['end'] - $nodes[1]['children'][0]['start'] ) );
	}

	public function test_writing_settings_back_keeps_an_empty_object_an_object(): void {
		$content = '<!-- wp:group {"style":{},"align":"wide"} --><!-- /wp:group -->';
		$node    = BlockTree::parse( $content )[0];

		$settings        = BlockTree::settings( $content, $node );
		$settings->align = 'full';

		$this->assertSame(
			'<!-- wp:group {"style":{},"align":"full"} -->',
			BlockTree::with_settings( substr( $content, ...$node['open'] ), $settings )
		);
	}

	public function test_settings_can_be_added_to_a_block_that_had_none(): void {
		$settings = (object) [ 'height' => '8px' ];

		$this->assertSame( '<!-- wp:spacer {"height":"8px"} /-->', BlockTree::with_settings( '<!-- wp:spacer /-->', $settings ) );
		$this->assertSame( '<!-- wp:group {"height":"8px"} -->', BlockTree::with_settings( '<!-- wp:group -->', $settings ) );
	}
}
