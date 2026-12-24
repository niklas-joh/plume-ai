<?php
/**
 * Editing a designed page in place: only what was asked for changes.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\BeforeCopies;
use Plume\PageEdit\PageEditor;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * Real WordPress, real save filters and real capabilities.
 *
 * @group integration
 */
class PageEditorTest extends IntegrationTestCase {

	/**
	 * A designed page as the block editor saves it.
	 *
	 * The empty object in the first group's settings is there on purpose: rewriting the
	 * whole page would turn it into an empty list.
	 */
	private const PAGE = <<<'HTML'
<!-- wp:group {"style":{},"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:heading -->
<h2 class="wp-block-heading">Our services</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>We fix bikes. <a href="https://example.org/prices" target="_blank" rel="noreferrer noopener">See our <strong>prices</strong></a>.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->

<!-- wp:columns -->
<div class="wp-block-columns"><!-- wp:column -->
<div class="wp-block-column"><!-- wp:image {"id":OLDID,"sizeSlug":"full","linkDestination":"none"} -->
<figure class="wp-block-image size-full"><img src="https://example.org/old.jpg" alt="An old bike" class="wp-image-OLDID"/><figcaption class="wp-element-caption">In the shop</figcaption></figure>
<!-- /wp:image --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:buttons -->
<div class="wp-block-buttons"><!-- wp:button -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/contact">Book now</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:cover {"url":"https://example.org/old.jpg","id":OLDID,"dimRatio":50} -->
<div class="wp-block-cover"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><img class="wp-block-cover__image-background wp-image-OLDID" alt="" src="https://example.org/old.jpg" data-object-fit="cover"/><div class="wp-block-cover__inner-container"><!-- wp:paragraph -->
<p>Open all week</p>
<!-- /wp:paragraph --></div></div>
<!-- /wp:cover -->
HTML;

	private int $editor;

	private int $old_image;

	private int $new_image;

	public function setUp(): void {
		parent::setUp();
		$this->editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $this->editor );
		$this->old_image = $this->image( 'old.jpg' );
		$this->new_image = $this->image( 'new.jpg' );
		update_post_meta( $this->new_image, '_wp_attachment_image_alt', 'A red bike' );
	}

	public function test_a_page_is_read_as_numbered_parts(): void {
		$read  = $this->editor()->read( $this->page() );
		$parts = array_column( $read['parts'], null, 'part' );

		$this->assertSame( 'group', $parts[1]['type'] );
		$this->assertTrue( $parts[1]['section'] );
		$this->assertSame( 'Our services', $parts[2]['text'] );
		$this->assertSame( 'We fix bikes. [See our **prices**](https://example.org/prices).', $parts[3]['text'] );
		$this->assertSame( 'An old bike', $parts[6]['picture']['alt'] );
		$this->assertSame( '/contact', $parts[9]['link'] );
		$this->assertSame( 'Book now', $parts[9]['text'] );
		$this->assertSame( 'cover', $parts[10]['type'] );
		$this->assertSame( 'Open all week', $parts[11]['text'] );
	}

	public function test_changing_one_sentence_leaves_every_other_byte_alone(): void {
		$id     = $this->page();
		$before = get_post( $id )->post_content;

		$this->change(
			$id,
			[
				[
					'op'   => 'text',
					'part' => 3,
					'text' => 'We repair bikes & scooters. [See our **prices**](https://example.org/prices).',
				],
			]
		);

		$this->assertSame(
			str_replace( 'We fix bikes.', 'We repair bikes &amp; scooters.', $before ),
			get_post( $id )->post_content
		);
	}

	public function test_a_link_a_picture_and_a_button_label_change_only_those_parts(): void {
		$id     = $this->page();
		$before = get_post( $id )->post_content;
		$new    = wp_get_attachment_url( $this->new_image );

		$proposal = $this->change(
			$id,
			[
				[
					'op'   => 'link',
					'part' => 9,
					'url'  => 'tel:+35212345',
				],
				[
					'op'   => 'text',
					'part' => 9,
					'text' => 'Ring us',
				],
				[
					'op'       => 'picture',
					'part'     => 6,
					'image_id' => $this->new_image,
				],
			]
		);

		$old = (string) $this->old_image;
		$this->assertSame(
			str_replace(
				[
					'href="/contact">Book now',
					'"id":' . $old . ',"sizeSlug"',
					'<img src="https://example.org/old.jpg" alt="An old bike" class="wp-image-' . $old . '"/>',
				],
				[
					'href="tel:+35212345">Ring us',
					'"id":' . $this->new_image . ',"sizeSlug"',
					'<img src="' . $new . '" alt="A red bike" class="wp-image-' . $this->new_image . '"/>',
				],
				$before
			),
			get_post( $id )->post_content
		);

		$changes = array_column( $proposal['changes'], null, 'op' );
		$this->assertSame( '/contact', $changes['link']['before'] );
		$this->assertSame( 'Book now', $changes['text']['before'] );
		$this->assertSame( 'An old bike', $changes['picture']['before']['alt'] );
		$this->assertSame( 'In the shop', $changes['picture']['caption_kept'] );
	}

	public function test_a_cover_picture_changes_in_its_settings_and_its_markup_together(): void {
		$id = $this->page();

		$this->change(
			$id,
			[
				[
					'op'       => 'picture',
					'part'     => 10,
					'image_id' => $this->new_image,
					'alt'      => 'Bikes in a row',
				],
			]
		);

		$content = get_post( $id )->post_content;
		$cover   = parse_blocks( $content )[4];
		$new     = wp_get_attachment_url( $this->new_image );
		$this->assertSame( 'core/cover', $cover['blockName'] );
		$this->assertSame( $this->new_image, $cover['attrs']['id'] );
		$this->assertSame( $new, $cover['attrs']['url'] );
		$this->assertSame( 'Bikes in a row', $cover['attrs']['alt'] );
		$this->assertStringContainsString( 'class="wp-block-cover__image-background wp-image-' . $this->new_image . '" alt="Bikes in a row" src="' . $new . '"', $content );
		$this->assertStringContainsString( '{"style":{},"layout"', $content );
	}

	public function test_media_and_text_with_a_picture_that_links_to_itself_moves_the_link_too(): void {
		$old     = wp_get_attachment_url( $this->old_image );
		$content = '<!-- wp:media-text {"mediaId":' . $this->old_image . ',"mediaLink":"' . get_attachment_link( $this->old_image ) . '","linkDestination":"media","mediaType":"image"} -->' . "\n"
			. '<div class="wp-block-media-text is-stacked-on-mobile"><figure class="wp-block-media-text__media"><a href="' . $old . '"><img src="' . $old . '" alt="" class="wp-image-' . $this->old_image . ' size-full"/></a></figure><div class="wp-block-media-text__content"><!-- wp:paragraph -->' . "\n" . '<p>Beside it</p>' . "\n" . '<!-- /wp:paragraph --></div></div>' . "\n"
			. '<!-- /wp:media-text -->';
		$id      = $this->page( $content );

		$this->change(
			$id,
			[
				[
					'op'       => 'picture',
					'part'     => 1,
					'image_id' => $this->new_image,
				],
			]
		);

		$block = parse_blocks( get_post( $id )->post_content )[0];
		$new   = wp_get_attachment_url( $this->new_image );
		$this->assertSame( $this->new_image, $block['attrs']['mediaId'] );
		$this->assertSame( get_attachment_link( $this->new_image ), $block['attrs']['mediaLink'] );
		$this->assertStringContainsString( '<a href="' . $new . '"><img src="' . $new . '"', $block['innerContent'][0] );
	}

	public function test_sections_move_and_go_and_undo_restores_the_exact_original(): void {
		$id     = $this->page();
		$before = get_post( $id )->post_content;

		$this->change(
			$id,
			[
				[
					'op'     => 'move',
					'part'   => 10,
					'before' => 1,
				],
			]
		);
		$moved = get_post( $id )->post_content;
		$this->assertStringStartsWith( '<!-- wp:cover ', $moved );
		$this->assertSame( strlen( $before ), strlen( $moved ) );

		$read     = $this->editor()->read( $id );
		$columns  = array_values( array_filter( $read['parts'], static fn( array $part ): bool => 'columns' === $part['type'] ) )[0]['part'];
		$proposal = $this->editor()->propose(
			$id,
			[
				[
					'op'   => 'remove',
					'part' => $columns,
				],
			],
			$read['version']
		);
		$applied  = $this->editor()->apply( $proposal['id'] );
		$this->assertStringNotContainsString( 'wp:columns', get_post( $id )->post_content );
		$this->assertStringContainsString( 'Book now', $proposal['changes'][0]['before'] );

		$this->assertIsArray( $this->editor()->undo( $id, $applied['copy_id'] ) );
		$this->assertSame( $moved, get_post( $id )->post_content );

		$first = $this->editor()->copies( $id )[0];
		$this->assertTrue( $first['can_undo'] );
		$this->editor()->undo( $id, $first['id'] );
		$this->assertSame( $before, get_post( $id )->post_content );
	}

	public function test_a_page_with_no_earlier_revision_can_be_undone_but_not_over_a_later_edit(): void {
		$id     = $this->page();
		$before = get_post( $id )->post_content;
		$this->assertSame( [], wp_get_post_revisions( $id ) );
		add_filter( 'wp_revisions_to_keep', '__return_zero' );

		$applied = $this->apply_text( $id, 2, 'What we do' );
		$this->assertIsArray( $this->editor()->undo( $id, $applied['copy_id'] ) );
		$this->assertSame( $before, get_post( $id )->post_content );

		$applied = $this->apply_text( $id, 2, 'What we do' );
		wp_update_post( wp_slash( [ 'ID' => $id, 'post_content' => get_post( $id )->post_content . "\n\n<!-- wp:paragraph -->\n<p>By hand</p>\n<!-- /wp:paragraph -->" ] ) );
		$refused = $this->editor()->undo( $id, $applied['copy_id'] );

		$this->assertSame( 'plume_page_changed', $refused->get_error_code() );
		$this->assertStringContainsString( 'later work', $refused->get_error_message() );
		$this->assertStringContainsString( 'By hand', get_post( $id )->post_content );
	}

	public function test_a_page_edited_between_the_reading_and_the_approval_is_left_alone(): void {
		$id       = $this->page();
		$version  = $this->editor()->read( $id )['version'];
		$change   = [
			[
				'op'   => 'text',
				'part' => 2,
				'text' => 'What we do',
			],
		];
		$proposal = $this->editor()->propose( $id, $change, $version );
		wp_update_post( wp_slash( [ 'ID' => $id, 'post_content' => str_replace( 'all week', 'every day', get_post( $id )->post_content ) ] ) );
		$edited = get_post( $id )->post_content;

		$this->assertSame( 'plume_page_changed', $this->editor()->apply( $proposal['id'] )->get_error_code() );
		$this->assertSame( 'plume_page_changed', $this->editor()->propose( $id, $change, $version )->get_error_code() );
		$this->assertSame( $edited, get_post( $id )->post_content );
	}

	public function test_a_person_who_may_not_edit_the_page_is_refused_at_every_step(): void {
		$id       = $this->page();
		$applied  = $this->apply_text( $id, 2, 'What we do' );
		$read     = $this->editor()->read( $id );
		$proposal = $this->editor()->propose( $id, [ [ 'op' => 'remove', 'part' => 1 ] ], $read['version'] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );

		foreach ( [
			$this->editor()->read( $id ),
			$this->editor()->propose( $id, [ [ 'op' => 'remove', 'part' => 1 ] ], $read['version'] ),
			$this->editor()->copies( $id ),
			$this->editor()->undo( $id, $applied['copy_id'] ),
		] as $result ) {
			$this->assertSame( 'plume_page_forbidden', $result->get_error_code() );
		}
		// A proposal is the property of whoever made it.
		$this->assertSame( 'plume_page_no_proposal', $this->editor()->apply( $proposal['id'] )->get_error_code() );
		$this->assertStringContainsString( 'What we do', get_post( $id )->post_content );
	}

	public function test_page_builder_pages_are_refused(): void {
		$elementor = $this->page();
		update_post_meta( $elementor, '_elementor_edit_mode', 'builder' );
		$divi = $this->page( '[et_pb_section][/et_pb_section]' );

		foreach ( [ $elementor, $divi ] as $id ) {
			$refused = $this->editor()->read( $id );
			$this->assertSame( 'plume_page_builder', $refused->get_error_code() );
			$this->assertStringContainsString( 'Only pages made in the WordPress editor', $refused->get_error_message() );
		}
	}

	public function test_locked_and_unknown_parts_cannot_be_changed_or_removed(): void {
		$content = '<!-- wp:block {"ref":12} /-->' . "\n\n"
			. '<!-- wp:acme/pricing {"rows":3} /-->' . "\n\n"
			. '<!-- wp:paragraph {"lock":{"move":true,"remove":true}} -->' . "\n<p>Locked words</p>\n<!-- /wp:paragraph -->\n\n"
			. '<!-- wp:group {"templateLock":"all"} -->' . "\n" . '<div class="wp-block-group"><!-- wp:paragraph -->' . "\n<p>Inside</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->\n\n"
			. '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"x"}}}}} -->' . "\n<p>Bound</p>\n<!-- /wp:paragraph -->\n\n"
			. '<!-- wp:group -->' . "\n" . '<div class="wp-block-group"><!-- wp:heading -->' . "\n" . '<h2 class="wp-block-heading">A <mark style="background-color:red">bright</mark> idea</h2>' . "\n<!-- /wp:heading -->\n\n" . '<!-- wp:acme/form /--></div>' . "\n<!-- /wp:group -->\n\n"
			. 'Classic words';
		$id      = $this->page( $content );
		$read    = $this->editor()->read( $id );
		$parts   = array_column( $read['parts'], null, 'part' );

		foreach ( [ 1, 2, 3, 5, 6, 10 ] as $number ) {
			$this->assertArrayHasKey( 'locked', $parts[ $number ], "Part {$number}" );
			foreach ( [
				[
					'op'   => 'text',
					'part' => $number,
					'text' => 'New',
				],
				[
					'op'   => 'remove',
					'part' => $number,
				],
			] as $change ) {
				$this->assertWPError( $this->editor()->propose( $id, [ $change ], $read['version'] ), "Part {$number} {$change['op']}" );
			}
		}
		$this->assertArrayHasKey( 'text_locked', $parts[8] );
		$this->assertWPError( $this->editor()->propose( $id, [ [ 'op' => 'text', 'part' => 8, 'text' => 'New' ] ], $read['version'] ) );
		// The last group holds a block nothing is known about, so it may move but not go.
		$this->assertSame( 'plume_page_locked', $this->editor()->propose( $id, [ [ 'op' => 'remove', 'part' => 7 ] ], $read['version'] )->get_error_code() );
		$this->assertIsArray( $this->editor()->propose( $id, [ [ 'op' => 'move', 'part' => 7, 'before' => 1 ] ], $read['version'] ) );
	}

	/**
	 * @dataProvider unsafe_text
	 */
	public function test_new_words_cannot_run_or_embed_anything( string $text ): void {
		$id     = $this->page();
		$before = get_post( $id )->post_content;

		$result = $this->editor()->propose(
			$id,
			[
				[
					'op'   => 'text',
					'part' => 2,
					'text' => $text,
				],
			],
			$this->editor()->read( $id )['version']
		);

		$this->assertWPError( $result );
		$this->assertSame( $before, get_post( $id )->post_content );
	}

	public function unsafe_text(): array {
		return [
			'shortcode'      => [ 'Look [gallery ids="1"]' ],
			'half of one'    => [ 'Look [gallery ids="1"' ],
			'bare address'   => [ 'https://www.youtube.com/watch?v=abc' ],
			'address line'   => [ "Watch this\nhttps://www.youtube.com/watch?v=abc" ],
			'script link'    => [ '[Click](javascript:alert(1))' ],
			'other site'     => [ '[Click](//evil.example)' ],
			'nothing at all' => [ '  ' ],
		];
	}

	public function test_a_picture_description_cannot_run_a_shortcode(): void {
		$id     = $this->page();
		$change = [
			'op'       => 'picture',
			'part'     => 6,
			'image_id' => $this->new_image,
			'alt'      => '[gallery]',
		];
		$this->assertSame( 'plume_page_shortcode', $this->editor()->propose( $id, [ $change ], $this->editor()->read( $id )['version'] )->get_error_code() );

		update_post_meta( $this->new_image, '_wp_attachment_image_alt', '[gallery]' );
		unset( $change['alt'] );
		$this->assertSame( 'plume_page_shortcode', $this->editor()->propose( $id, [ $change ], $this->editor()->read( $id )['version'] )->get_error_code() );
	}

	/**
	 * @dataProvider editor_formatting
	 */
	public function test_words_sent_back_unchanged_look_the_same_or_cannot_be_changed( string $html ): void {
		$id   = $this->page( "<!-- wp:paragraph -->\n<p>{$html}</p>\n<!-- /wp:paragraph -->" );
		$read = $this->editor()->read( $id );
		$part = $read['parts'][0];

		if ( ! isset( $part['text'] ) ) {
			$this->assertArrayHasKey( 'text_locked', $part );
			return;
		}
		$this->apply_text( $id, 1, $part['text'] . ' More.' );

		$saved = get_post( $id )->post_content;
		$this->assertStringNotContainsString( '*', $saved );
		$this->assertStringNotContainsString( '`', $saved );
		$this->assertStringNotContainsString( '](', $saved );
		$this->assertSame( wp_strip_all_tags( $html ) . ' More.', trim( wp_strip_all_tags( $saved ) ) );
		$this->assertSame( substr_count( $html, '<a ' ), substr_count( $saved, '<a ' ) );
	}

	public function editor_formatting(): array {
		return [
			'space inside bold'      => [ '<strong>Opening hours: </strong>Monday.' ],
			'space before italic'    => [ 'Come<em> today</em>.' ],
			'break inside bold'      => [ '<strong>one<br></strong>two' ],
			'break inside italic'    => [ '<em>one<br></em>two' ],
			'neighbouring italics'   => [ '<em>a</em><em>b</em>' ],
			'link inside code'       => [ '<code><a href="https://example.org">docs</a></code>' ],
			'bold inside code'       => [ '<code><strong>npm</strong> i</code>' ],
			'address with a space'   => [ '<a href="/my page.pdf">file</a>' ],
			'empty address'          => [ '<a href="">file</a>' ],
			'two links, one address' => [ '<a href="/x" target="_blank">one</a> and <a href="/x">two</a>' ],
		];
	}

	public function test_bold_with_a_space_inside_can_still_be_reworded(): void {
		$id = $this->page( "<!-- wp:paragraph -->\n<p><strong>Opening hours: </strong>Monday to Friday.</p>\n<!-- /wp:paragraph -->" );

		$this->assertSame( '**Opening hours:** Monday to Friday.', $this->editor()->read( $id )['parts'][0]['text'] );
		$this->apply_text( $id, 1, '**Opening hours:** Monday to Saturday.' );
		$this->assertStringContainsString( '<p><strong>Opening hours:</strong> Monday to Saturday.</p>', get_post( $id )->post_content );
	}

	public function test_a_link_in_a_caption_is_not_taken_for_the_picture_and_stays_as_it_is(): void {
		$old     = wp_get_attachment_url( $this->old_image );
		$caption = '<figcaption class="wp-element-caption">Photo by <a href="https://example.org/credit">Sam</a></figcaption>';
		$content = '<!-- wp:image {"id":' . $this->old_image . ',"linkDestination":"media"} -->' . "\n"
			. '<figure class="wp-block-image"><a href="' . $old . '"><img src="' . $old . '" alt="" class="wp-image-' . $this->old_image . '"/></a>' . $caption . '</figure>' . "\n"
			. '<!-- /wp:image -->' . "\n\n"
			. '<!-- wp:image {"id":' . $this->old_image . ',"linkDestination":"none"} -->' . "\n"
			. '<figure class="wp-block-image"><img src="' . $old . '" alt="" title="Old bike" class="wp-image-' . $this->old_image . '"/>' . $caption . '</figure>' . "\n"
			. '<!-- /wp:image -->';
		$id      = $this->page( $content );
		$this->assertArrayNotHasKey( 'link', $this->editor()->read( $id )['parts'][1] );

		$this->change(
			$id,
			[
				[
					'op'       => 'picture',
					'part'     => 1,
					'image_id' => $this->new_image,
				],
				[
					'op'       => 'picture',
					'part'     => 2,
					'image_id' => $this->new_image,
				],
			]
		);

		$saved = get_post( $id )->post_content;
		$new   = wp_get_attachment_url( $this->new_image );
		$this->assertSame( 2, substr_count( $saved, $caption ) );
		$this->assertStringContainsString( '<a href="' . $new . '"><img', $saved );
		$this->assertStringNotContainsString( 'title="Old bike"', $saved );
	}

	public function test_a_person_whose_saves_are_filtered_can_change_a_link_holding_an_ampersand(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$id = self::factory()->post->create(
			[
				'post_status'  => 'draft',
				'post_author'  => get_current_user_id(),
				'post_content' => wp_slash( "<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n<div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\">Book</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->" ),
			]
		);
		$this->change(
			$id,
			[
				[
					'op'   => 'link',
					'part' => 2,
					'url'  => 'https://example.org/book?day=1&time=2',
				],
			]
		);

		$link = new \WP_HTML_Tag_Processor( get_post( $id )->post_content );
		$this->assertTrue( $link->next_tag( 'a' ) );
		$this->assertSame( 'https://example.org/book?day=1&time=2', $link->get_attribute( 'href' ) );
	}

	/**
	 * @dataProvider addresses_wordpress_cuts_short
	 */
	public function test_a_person_whose_saves_are_filtered_is_never_given_another_address( string $url ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$content = "<!-- wp:paragraph -->\n<p>Read more</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n<div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\" href=\"/old\">Book</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->";
		$id      = self::factory()->post->create(
			[
				'post_status'  => 'draft',
				'post_author'  => get_current_user_id(),
				'post_content' => wp_slash( $content ),
			]
		);
		$version = $this->editor()->read( $id )['version'];

		foreach ( [
			[
				'op'   => 'link',
				'part' => 3,
				'url'  => $url,
			],
			[
				'op'   => 'text',
				'part' => 1,
				'text' => "[Read more]({$url})",
			],
		] as $change ) {
			$result = $this->editor()->propose( $id, [ $change ], $version );
			$this->assertWPError( $result, $change['op'] );
		}
		$this->assertSame( $content, get_post( $id )->post_content );
	}

	public function addresses_wordpress_cuts_short(): array {
		return [
			'a colon in the path'       => [ '/wiki/Help:Contents' ],
			'a time in the query'       => [ '/events?time=10:00' ],
			'an address in the query'   => [ '/go?to=https://example.org' ],
			'a colon after the hash'    => [ '/map#12:30' ],
			'what looks like a protocol' => [ '/a://example.org' ],
		];
	}

	public function test_a_shop_cart_checkout_or_account_keeps_what_is_inside(): void {
		$id = $this->page( "<!-- wp:woocommerce/empty-cart-block -->\n<div class=\"wp-block-woocommerce-empty-cart-block\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Your cart is empty</h2>\n<!-- /wp:heading --></div>\n<!-- /wp:woocommerce/empty-cart-block -->" );

		$this->assertArrayHasKey( 'locked', $this->editor()->read( $id )['parts'][1] );
	}

	public function test_a_change_the_site_refuses_costs_no_earlier_copy(): void {
		$id = $this->page();
		for ( $i = 1; $i <= BeforeCopies::KEEP; $i++ ) {
			$this->apply_text( $id, 2, "Heading {$i}" );
		}
		$kept = array_column( $this->editor()->copies( $id ), 'id' );
		add_filter(
			'wp_insert_post_data',
			static function ( array $data ): array {
				if ( str_contains( $data['post_content'], 'Refused' ) ) {
					$data['post_content'] .= 'added';
				}
				return $data;
			}
		);

		$this->assertSame( 'plume_page_altered', $this->apply_text_result( $id, 2, 'Refused' )->get_error_code() );
		$this->assertSame( $kept, array_column( $this->editor()->copies( $id ), 'id' ) );
	}

	public function test_html_in_new_words_is_shown_as_typed(): void {
		$id = $this->page();

		$this->apply_text( $id, 2, '<script>alert(1)</script> <!-- wp:html -->' );

		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt; &lt;!-- wp:html --&gt;', get_post( $id )->post_content );
		$this->assertCount( 1, array_keys( array_column( parse_blocks( get_post( $id )->post_content ), 'blockName' ), 'core/group', true ) );
	}

	public function test_a_dropped_link_is_listed_for_the_person(): void {
		$id = $this->page();

		$proposal = $this->change( $id, [ [ 'op' => 'text', 'part' => 3, 'text' => 'We fix bikes.' ] ] );

		$this->assertSame( [ 'https://example.org/prices', 'bold' ], $proposal['changes'][0]['dropped'] );
	}

	public function test_a_person_whose_saves_are_filtered_cannot_change_a_page_that_would_lose_code(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$id = $this->page( "<!-- wp:paragraph -->\n<p>Hello</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:html -->\n<iframe src=\"https://example.org/map\"></iframe>\n<!-- /wp:html -->" );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		$before = get_post( $id )->post_content;
		$this->assertStringContainsString( '<iframe', $before );
		$editor = new \WP_User( $this->editor );
		$editor->add_cap( 'unfiltered_html', false );
		wp_set_current_user( $this->editor );

		$result = $this->editor()->propose( $id, [ [ 'op' => 'text', 'part' => 1, 'text' => 'Hi' ] ], $this->editor()->read( $id )['version'] );

		$this->assertSame( 'plume_page_would_alter', $result->get_error_code() );
		$this->assertSame( $before, get_post( $id )->post_content );
	}

	public function test_a_change_that_could_not_be_undone_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$old = wp_get_attachment_url( $this->old_image );
		$id  = $this->page( '<!-- wp:image {"id":' . $this->old_image . '} -->' . "\n" . '<figure class="wp-block-image"><img src="' . $old . '" alt="" class="wp-image-' . $this->old_image . '" onload="x()"/></figure>' . "\n" . '<!-- /wp:image -->' );
		( new \WP_User( $this->editor ) )->add_cap( 'unfiltered_html', false );
		wp_set_current_user( $this->editor );

		$result = $this->editor()->propose(
			$id,
			[
				[
					'op'       => 'picture',
					'part'     => 1,
					'image_id' => $this->new_image,
				],
			],
			$this->editor()->read( $id )['version']
		);

		$this->assertSame( 'plume_page_would_alter', $result->get_error_code() );
	}

	public function test_a_page_the_site_alters_on_saving_is_put_back(): void {
		$id     = $this->page();
		$before = get_post( $id )->post_content;
		add_filter(
			'wp_insert_post_data',
			static function ( array $data ): array {
				if ( str_contains( $data['post_content'], 'What we do' ) ) {
					$data['post_content'] .= 'added';
				}
				return $data;
			}
		);

		$result = $this->editor()->apply( $this->editor()->propose( $id, [ [ 'op' => 'text', 'part' => 2, 'text' => 'What we do' ] ], $this->editor()->read( $id )['version'] )['id'] );

		$this->assertSame( 'plume_page_altered', $result->get_error_code() );
		$this->assertSame( $before, get_post( $id )->post_content );
		$this->assertSame( [], $this->editor()->copies( $id ) );
	}

	public function test_a_line_break_in_the_stored_markup_is_not_shown_as_a_break(): void {
		$id = $this->page( "<!-- wp:paragraph -->\n<p>One\ntwo</p>\n<!-- /wp:paragraph -->" );

		$this->assertSame( 'One two', $this->editor()->read( $id )['parts'][0]['text'] );
	}

	public function test_a_page_left_altered_by_the_site_can_still_be_undone(): void {
		$id     = $this->page();
		$before = get_post( $id )->post_content;
		$add    = static function ( array $data ): array {
			$data['post_content'] .= 'added';
			return $data;
		};
		$proposal = $this->editor()->propose( $id, [ [ 'op' => 'text', 'part' => 2, 'text' => 'What we do' ] ], $this->editor()->read( $id )['version'] );
		add_filter( 'wp_insert_post_data', $add );

		$this->assertSame( 'plume_page_not_restored', $this->editor()->apply( $proposal['id'] )->get_error_code() );
		remove_filter( 'wp_insert_post_data', $add );

		$this->editor()->undo( $id, $this->editor()->copies( $id )[0]['id'] );
		$this->assertSame( $before, get_post( $id )->post_content );
	}

	public function test_a_template_the_theme_no_longer_has_does_not_stop_the_save(): void {
		$id = $this->page();
		update_post_meta( $id, '_wp_page_template', 'gone.php' );

		$applied = $this->apply_text( $id, 2, 'What we do' );

		$this->assertIsArray( $applied );
		$this->assertSame( 'gone.php', get_post_meta( $id, '_wp_page_template', true ) );
	}

	public function test_switching_updates_off_stops_page_changes_and_switching_publishing_off_does_not(): void {
		$live   = $this->page();
		$change = [ [ 'op' => 'text', 'part' => 2, 'text' => 'What we do' ] ];

		// Editing a live page is an edit, not publishing, as for a rewrite from chat.
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );
		$this->assertIsArray( $this->editor()->propose( $live, $change, $this->editor()->read( $live )['version'] ) );

		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_NEVER );
		$this->assertSame( 'plume_page_change_off', $this->editor()->propose( $live, $change, $this->editor()->read( $live )['version'] )->get_error_code() );
		$this->assertFalse( $this->editor()->covers( $live ) );
	}

	public function test_a_page_someone_else_has_open_is_not_saved_over(): void {
		$id       = $this->page();
		$proposal = $this->editor()->propose( $id, [ [ 'op' => 'text', 'part' => 2, 'text' => 'What we do' ] ], $this->editor()->read( $id )['version'] );
		update_post_meta( $id, '_edit_lock', time() . ':' . self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame( 'plume_page_locked', $this->editor()->apply( $proposal['id'] )->get_error_code() );
		$this->assertStringContainsString( 'Our services', get_post( $id )->post_content );
	}

	public function test_a_home_page_built_by_the_theme_template_is_refused(): void {
		$id = $this->page();
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );
		add_theme_support( 'block-templates' );
		$template = self::factory()->post->create(
			[
				'post_type'    => 'wp_template',
				'post_name'    => 'front-page',
				'post_content' => '<!-- wp:paragraph --><p>From the theme</p><!-- /wp:paragraph -->',
			]
		);
		wp_set_object_terms( $template, get_stylesheet(), 'wp_theme' );

		$this->assertSame( 'plume_page_template', $this->editor()->read( $id )->get_error_code() );

		wp_update_post( [ 'ID' => $template, 'post_content' => '<!-- wp:post-content /-->' ] );
		$this->assertIsArray( $this->editor()->read( $id ) );
		remove_theme_support( 'block-templates' );
	}

	public function test_only_the_newest_copies_are_kept_privately_and_go_with_the_page(): void {
		$id = $this->page();
		for ( $i = 1; $i <= BeforeCopies::KEEP + 2; $i++ ) {
			$this->apply_text( $id, 2, "Heading {$i}" );
		}

		$this->assertCount( BeforeCopies::KEEP, $this->editor()->copies( $id ) );
		$this->assertTrue( is_protected_meta( BeforeCopies::META_KEY, 'post' ) );
		$this->assertTrue( apply_filters( 'wxr_export_skip_postmeta', false, BeforeCopies::META_KEY, null ) );
		// Another plugin's filter may hand on nothing at all, which must not stop the export.
		$this->assertFalse( BeforeCopies::skip_export( null, '_edit_lock' ) );
		$rest = $this->rest_do( 'GET', "/wp/v2/pages/{$id}", [ 'context' => 'edit' ] );
		$this->assertArrayNotHasKey( BeforeCopies::META_KEY, (array) $rest->get_data()['meta'] );

		wp_delete_post( $id, true );
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", BeforeCopies::META_KEY ) ) );
	}

	private function editor(): PageEditor {
		return new PageEditor( new ToolRegistry() );
	}

	public function test_one_go_has_a_limit_on_how_much_it_changes(): void {
		$id      = $this->page();
		$version = $this->editor()->read( $id )['version'];
		$word    = [
			'op'   => 'text',
			'part' => 2,
			'text' => 'What we do',
		];

		$this->assertStringContainsString( '10 changes', $this->editor()->propose( $id, array_fill( 0, 11, $word ), $version )->get_error_message() );
		$this->assertStringContainsString( '5000 characters', $this->editor()->propose( $id, [ [ 'text' => str_repeat( 'a', 5001 ) ] + $word ], $version )->get_error_message() );
		$this->assertStringContainsString(
			'300 characters',
			$this->editor()->propose(
				$id,
				[
					[
						'op'   => 'picture',
						'part' => 6,
						'id'   => $this->new_image,
						'alt'  => str_repeat( 'a', 301 ),
					],
				],
				$version
			)->get_error_message()
		);
	}

	/**
	 * Propose changes and approve them.
	 */
	private function change( int $id, array $changes ): array {
		$proposal = $this->editor()->propose( $id, $changes, $this->editor()->read( $id )['version'] );
		$this->assertNotWPError( $proposal );
		$this->assertNotWPError( $this->editor()->apply( $proposal['id'] ) );
		$this->assertSame( $proposal['content'], get_post( $id )->post_content );

		return $proposal;
	}

	private function apply_text( int $id, int $part, string $text ): array {
		return $this->apply_text_result( $id, $part, $text );
	}

	private function apply_text_result( int $id, int $part, string $text ): array|\WP_Error {
		$proposal = $this->editor()->propose( $id, [ [ 'op' => 'text', 'part' => $part, 'text' => $text ] ], $this->editor()->read( $id )['version'] );

		return $this->editor()->apply( $proposal['id'] );
	}

	private function page( string $content = self::PAGE, string $status = 'publish' ): int {
		$user = get_current_user_id();
		// Stored as an administrator would, so the fixture is saved byte for byte.
		kses_remove_filters();
		$id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => $status,
				'post_content' => wp_slash( str_replace( 'OLDID', (string) $this->old_image, $content ) ),
				'post_author'  => $user,
			]
		);
		kses_init();

		return $id;
	}

	private function image( string $file ): int {
		$id = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			]
		);
		update_post_meta( $id, '_wp_attached_file', $file );

		return $id;
	}
}
