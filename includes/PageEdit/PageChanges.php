<?php
/**
 * Applies a short list of changes to a page's content.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Works out the new content for a list of changes, without saving anything.
 *
 * The changes are a fixed set: `text`, `link`, `picture` and `table` on a part, `move` and
 * `remove` on a section. Only the bytes a change needs are replaced, so every block
 * nobody asked about stays exactly as it was.
 *
 * A change is an array with `op`, `part` (a number from PageParts) and, by operation:
 * `text`; `url`; `image_id` and optionally `alt`; `rows`; `before` or `after` (a section number).
 *
 * @since 2.7.0
 */
final class PageChanges {

	/**
	 * Maximum characters of words shown for a section.
	 *
	 * @since 2.7.0
	 */
	private const WORDS_MAX_LENGTH = 200;

	/**
	 * Most changes taken in one go, so a person can still read through them.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_CHANGES = 10;

	/**
	 * Longest new words and longest address, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_TEXT_LENGTH = 5000;

	/**
	 * Longest new picture description, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_ALT_LENGTH = 300;

	/**
	 * The new content and what each change does.
	 *
	 * `addresses` lists every link and picture address that a change takes away or brings in,
	 * worked out here so nothing is left to the description of the change. `sections` is the
	 * new order of the top-level blocks: where each came from and, only for one that changed,
	 * its new markup.
	 *
	 * @since 2.7.0
	 * @param string $content Page content as stored.
	 * @param array  $changes List of changes. Pictures are looked up as the current user.
	 * @param bool   $locked  Whether the post type locks its whole template.
	 * @return array{content: string, changes: array<int, array<string, mixed>>, addresses: array{added: string[], removed: string[]}, sections: array<int, array{from: int, markup: string|null}>}|\WP_Error
	 */
	public static function apply( string $content, array $changes, bool $locked = false ): array|\WP_Error {
		$tree = BlockTree::parse( $content );
		if ( null === $tree ) {
			return new \WP_Error( 'plume_page_broken', \__( 'This page\'s blocks are not complete, so it cannot be changed safely. Open it in the block editor first.', 'plume' ) );
		}
		if ( [] === $changes ) {
			return self::nothing();
		}
		$too_much = self::too_much( $changes );
		if ( null !== $too_much ) {
			return $too_much;
		}

		$parts      = PageParts::of( $content, $tree, $locked );
		$fields     = [];
		$structural = [];
		foreach ( $changes as $change ) {
			$op   = \is_array( $change ) ? ( $change['op'] ?? '' ) : '';
			$part = \is_array( $change ) ? ( $parts[ (int) ( $change['part'] ?? 0 ) ] ?? null ) : null;
			if ( null === $part || ! \in_array( $op, [ 'text', 'link', 'picture', 'table', 'move', 'remove' ], true ) ) {
				return self::refuse( \__( 'A change does not name a part of this page and something that can be done to it.', 'plume' ) );
			}

			if ( 'move' === $op || 'remove' === $op ) {
				$structural[] = [ $part, $change ];
				continue;
			}
			if ( isset( $fields[ $part['part'] ][ $op ] ) ) {
				return self::refuse( \__( 'The same part is changed twice in one go.', 'plume' ) );
			}
			$fields[ $part['part'] ][ $op ] = $change;
		}

		$done      = [];
		$edits     = [];
		$addresses = [
			'added'   => [],
			'removed' => [],
		];
		foreach ( $fields as $number => $wanted ) {
			$block = self::change_block( $content, $parts[ $number ], $wanted );
			if ( \is_wp_error( $block ) ) {
				return $block;
			}
			array_push( $edits, ...$block['edits'] );
			array_push( $done, ...$block['changes'] );
			self::compare_addresses( $block['before'], $block['after'], $addresses );
		}

		usort( $edits, static fn( array $a, array $b ): int => $b[0] <=> $a[0] );
		$result = $content;
		foreach ( $edits as [ $start, $length, $replacement ] ) {
			$result = substr_replace( $result, $replacement, $start, $length );
		}

		// A change to a block's own HTML or settings never adds or takes away a section.
		$edited = BlockTree::parse( $result );
		if ( null === $edited || \count( $edited ) !== \count( $tree ) ) {
			return self::refuse( \__( 'The changes would leave the page broken.', 'plume' ) );
		}
		$order  = array_keys( $tree );
		$bytes  = static fn( string $from, array $node ): string => substr( $from, $node['start'], $node['end'] - $node['start'] );
		$markup = [];
		foreach ( $tree as $index => $node ) {
			$now              = $bytes( $result, $edited[ $index ] );
			$markup[ $index ] = $now === $bytes( $content, $node ) ? null : $now;
		}

		if ( [] !== $structural ) {
			$arranged = self::arrange( $content, $result, $edited, $parts, $structural, array_keys( $fields ) );
			if ( \is_wp_error( $arranged ) ) {
				return $arranged;
			}
			$result = $arranged['content'];
			$order  = $arranged['order'];
			array_push( $done, ...$arranged['changes'] );
			foreach ( array_diff( array_keys( $tree ), $order ) as $gone ) {
				self::compare_addresses( self::addresses( $bytes( $content, $tree[ $gone ] ) ), [], $addresses );
			}
		}

		if ( $result === $content ) {
			return self::nothing();
		}

		return [
			'content'   => $result,
			'changes'   => $done,
			'addresses' => [
				'added'   => array_values( array_unique( $addresses['added'] ) ),
				'removed' => array_values( array_unique( $addresses['removed'] ) ),
			],
			'sections'  => array_map(
				static fn( int $from ): array => [
					'from'   => $from,
					'markup' => $markup[ $from ],
				],
				$order
			),
		];
	}

	/**
	 * The refusal for more changes, or longer words, than one go takes.
	 *
	 * @since NEXT_VERSION
	 * @param array $changes Changes.
	 * @return \WP_Error|null Null when they are within the limits.
	 */
	private static function too_much( array $changes ): ?\WP_Error {
		if ( \count( $changes ) > self::MAX_CHANGES ) {
			/* translators: %d: the most changes taken in one go. */
			return self::refuse( \sprintf( \__( 'That is more than %d changes in one go. Ask for the rest in a second change.', 'plume' ), self::MAX_CHANGES ) );
		}

		$limits = [
			'text' => self::MAX_TEXT_LENGTH,
			'url'  => self::MAX_TEXT_LENGTH,
			'alt'  => self::MAX_ALT_LENGTH,
		];
		foreach ( $changes as $change ) {
			foreach ( $limits as $field => $limit ) {
				if ( \is_string( $change[ $field ] ?? null ) && mb_strlen( $change[ $field ] ) > $limit ) {
					/* translators: %d: a number of characters. */
					return self::refuse( \sprintf( \__( 'That is too long for one change. The most is %d characters.', 'plume' ), $limit ) );
				}
			}
		}

		return null;
	}

	/**
	 * The link and picture addresses of a piece of HTML, in order.
	 *
	 * @since NEXT_VERSION
	 * @param string $html HTML.
	 * @return string[]
	 */
	private static function addresses( string $html ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$addresses = [];
		while ( $processor->next_tag() ) {
			$name    = $processor->get_tag();
			$address = 'A' === $name ? $processor->get_attribute( 'href' ) : ( 'IMG' === $name ? $processor->get_attribute( 'src' ) : null );
			if ( \is_string( $address ) ) {
				$addresses[] = $address;
			}
		}

		return $addresses;
	}

	/**
	 * Note the addresses one block loses and gains.
	 *
	 * Block by block, so pointing a button at an address already used elsewhere, or swapping
	 * two, still shows. With as many as before, each place that differs counts; otherwise what
	 * is outside the longest run the two have in common, so a new order shows too.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $before    Addresses before.
	 * @param string[] $after     Addresses after.
	 * @param array    $addresses Lists so far, added to.
	 * @return void
	 */
	private static function compare_addresses( array $before, array $after, array &$addresses ): void {
		if ( \count( $before ) === \count( $after ) ) {
			foreach ( $before as $index => $address ) {
				if ( $address !== $after[ $index ] ) {
					$addresses['removed'][] = $address;
					$addresses['added'][]   = $after[ $index ];
				}
			}
			return;
		}

		$old = \count( $before );
		$new = \count( $after );
		// Lengths of the longest common run of every pair of endings.
		$common = array_fill( 0, $old + 1, array_fill( 0, $new + 1, 0 ) );
		for ( $i = $old - 1; $i >= 0; $i-- ) {
			for ( $j = $new - 1; $j >= 0; $j-- ) {
				$common[ $i ][ $j ] = $before[ $i ] === $after[ $j ] ? $common[ $i + 1 ][ $j + 1 ] + 1 : max( $common[ $i + 1 ][ $j ], $common[ $i ][ $j + 1 ] );
			}
		}
		$i = 0;
		$j = 0;
		while ( $i < $old || $j < $new ) {
			if ( $i < $old && $j < $new && $before[ $i ] === $after[ $j ] ) {
				++$i;
				++$j;
			} elseif ( $j >= $new || ( $i < $old && $common[ $i + 1 ][ $j ] >= $common[ $i ][ $j + 1 ] ) ) {
				$addresses['removed'][] = $before[ $i++ ];
			} else {
				$addresses['added'][] = $after[ $j++ ];
			}
		}
	}

	/**
	 * The edits one block needs for the changes to its fields.
	 *
	 * @since 2.7.0
	 * @param string $content Page content.
	 * @param array  $part    Part from PageParts.
	 * @param array  $wanted  Changes keyed by operation.
	 * @return array{edits: array, changes: array, before: string[], after: string[]}|\WP_Error `before` and `after` are the block's addresses.
	 */
	private static function change_block( string $content, array $part, array $wanted ): array|\WP_Error {
		$node     = $part['node'];
		$original = array_map( static fn( array $chunk ): string => substr( $content, $chunk[0], $chunk[1] ), $node['chunks'] );
		$chunks   = $original;
		$settings = BlockTree::settings( $content, $node );
		$before   = \wp_json_encode( $settings );
		$done     = [];

		// Text comes last, because a new picture or link can change the length of what sits around it.
		foreach ( [ 'table', 'picture', 'link', 'text' ] as $op ) {
			if ( ! isset( $wanted[ $op ] ) ) {
				continue;
			}
			if ( ! isset( $part[ $op ] ) ) {
				$reason = $part['locked'] ?? $part[ $op . '_locked' ] ?? null;
				return new \WP_Error(
					'plume_page_locked',
					null === $reason
						/* translators: %d: the number of a part of the page. */
						? \sprintf( \__( 'Part %d has nothing of that kind to change.', 'plume' ), $part['part'] )
						/* translators: 1: the number of a part of the page, 2: why it is locked. */
						: \sprintf( \__( 'Part %1$d cannot be changed. %2$s', 'plume' ), $part['part'], PageParts::reason( $reason ) )
				);
			}

			$result = match ( $op ) {
				'table'   => self::change_table( $chunks, $wanted[ $op ] ),
				'picture' => self::change_picture( $node, $chunks, $settings, $wanted[ $op ] ),
				'link'    => self::change_link( $chunks, (string) $part['link'], $wanted[ $op ] ),
				'text'    => self::change_text( $node, $chunks, $wanted[ $op ] ),
			};
			if ( \is_wp_error( $result ) ) {
				return $result;
			}
			// A table change says which rows differ; the others replace their whole field.
			$done[] = $result + [
				'op'     => $op,
				'part'   => $part['part'],
				'type'   => $part['type'],
				'before' => $part[ $op ],
			];
		}

		$edits = [];
		foreach ( $node['chunks'] as $index => [ $start, $length ] ) {
			if ( $chunks[ $index ] === $original[ $index ] ) {
				continue;
			}
			$chunk = $chunks[ $index ];
			if ( ! \current_user_can( 'unfiltered_html' ) ) {
				// For people who may not post any HTML, WordPress writes a new tag its own way.
				// Anything more than spelling, such as an address cut at a colon, is left to be refused.
				$filtered = \wp_kses_post( $chunk );
				if ( self::meaning( $filtered ) === self::meaning( $chunk ) ) {
					$chunk = $filtered;
				}
			}
			$edits[] = [ $start, $length, $chunk ];
		}
		if ( \wp_json_encode( $settings ) !== $before ) {
			$delimiter = substr( $content, $node['open'][0], $node['open'][1] );
			$edits[]   = [ $node['open'][0], $node['open'][1], BlockTree::with_settings( $delimiter, $settings ) ];
		}

		return [
			'edits'   => $edits,
			'changes' => $done,
			'before'  => self::addresses( implode( '', $original ) ),
			'after'   => self::addresses( implode( '', $chunks ) ),
		];
	}

	/**
	 * Replace the rows of a table.
	 *
	 * @since NEXT_VERSION
	 * @param array $chunks The block's own HTML, changed in place.
	 * @param array $change Change.
	 * @return array|\WP_Error The rows that differ.
	 */
	private static function change_table( array &$chunks, array $change ): array|\WP_Error {
		$written = PageTable::write( $chunks[0], $change['rows'] ?? null );
		if ( \is_wp_error( $written ) ) {
			return $written;
		}
		$chunks[0] = $written['html'];

		return [
			'before' => $written['before'],
			'after'  => $written['after'],
		];
	}

	/**
	 * What a piece of HTML says, whatever order its attributes are in and however its
	 * characters are written.
	 *
	 * @since 2.7.0
	 * @param string $html HTML.
	 * @return array<int, array<int, mixed>>
	 */
	private static function meaning( string $html ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$tokens    = [];
		while ( $processor->next_token() ) {
			$attributes = [];
			foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
				$attributes[ $name ] = $processor->get_attribute( $name );
			}
			ksort( $attributes );
			$tokens[] = [ $processor->get_token_name(), $processor->is_tag_closer(), $attributes, $processor->get_modifiable_text() ];
		}
		// Reading stops at a tag left unfinished, so losing one has to count as a difference.
		$tokens[] = [ $processor->paused_at_incomplete_token() ];

		return $tokens;
	}

	/**
	 * Replace the words of a part.
	 *
	 * @since 2.7.0
	 * @param array $node   Block.
	 * @param array $chunks The block's own HTML, changed in place.
	 * @param array $change Change.
	 * @return array|\WP_Error What is new, for the list of changes.
	 */
	private static function change_text( array $node, array &$chunks, array $change ): array|\WP_Error {
		$is_alone = 1 === count( $chunks );
		$region   = PageParts::text_region( $node['name'], $chunks[0], $is_alone );
		if ( null === $region || ! \is_string( $change['text'] ?? null ) ) {
			return self::refuse( \__( 'The new text is missing.', 'plume' ) );
		}

		$old  = substr( $chunks[0], $region[0], $region[1] );
		$html = InlineText::to_html( $change['text'], $old );
		if ( \is_wp_error( $html ) ) {
			return $html;
		}
		// A link inside a question would be followed by the click that opens the answer.
		if ( 'core/details' === $node['name'] && false !== stripos( $html, '<a ' ) ) {
			return self::refuse( \__( 'A question cannot hold a link. Put it in the answer instead.', 'plume' ) );
		}
		$chunks[0] = substr_replace( $chunks[0], $html, $region[0], $region[1] );

		$result  = [ 'after' => InlineText::to_marks( $html ) ?? $change['text'] ];
		$dropped = InlineText::dropped( $old, $html );
		if ( [] !== $dropped ) {
			$result['dropped'] = $dropped;
		}

		return $result;
	}

	/**
	 * Replace the address a button or picture links to.
	 *
	 * @since 2.7.0
	 * @param array  $chunks  The block's own HTML, changed in place.
	 * @param string $current The address it links to now.
	 * @param array  $change  Change.
	 * @return array|\WP_Error
	 */
	private static function change_link( array &$chunks, string $current, array $change ): array|\WP_Error {
		$url = \is_string( $change['url'] ?? null ) ? trim( $change['url'] ) : '';
		if ( '' === $url || ( $url !== $current && ! InlineText::is_allowed_link( $url ) ) ) {
			return new \WP_Error(
				'plume_page_link',
				/* translators: %s: a link address. */
				\sprintf( \__( 'This link address cannot be used: %s', 'plume' ), $url )
			);
		}

		foreach ( $chunks as $index => $chunk ) {
			$processor = new \WP_HTML_Tag_Processor( $chunk );
			if ( ! $processor->next_tag( [ 'tag_name' => 'a' ] ) ) {
				continue;
			}
			// WordPress escapes the address and can drop characters from it, so read it back.
			if ( ! $processor->set_attribute( 'href', $url ) ) {
				break;
			}
			$written = $processor->get_updated_html();
			$check   = new \WP_HTML_Tag_Processor( $written );
			if ( ! $check->next_tag( [ 'tag_name' => 'a' ] ) || $check->get_attribute( 'href' ) !== $url ) {
				break;
			}
			$chunks[ $index ] = $written;

			return [ 'after' => $url ];
		}

		return new \WP_Error(
			'plume_page_link',
			/* translators: %s: a link address. */
			\sprintf( \__( 'This link address cannot be used: %s', 'plume' ), $url )
		);
	}

	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- The editor names block settings.

	/**
	 * Replace a picture, in the block's settings and its HTML together.
	 *
	 * @since 2.7.0
	 * @param array     $node     Block.
	 * @param array     $chunks   The block's own HTML, changed in place.
	 * @param \stdClass $settings The block's settings, changed in place.
	 * @param array     $change   Change.
	 * @return array|\WP_Error
	 */
	private static function change_picture( array $node, array &$chunks, \stdClass $settings, array $change ): array|\WP_Error {
		$id = \absint( $change['image_id'] ?? 0 );
		if ( 0 === $id || ! \wp_attachment_is_image( $id ) || ! \current_user_can( 'read_post', $id ) ) {
			return self::refuse( \__( 'That picture is not in the media library, or you may not use it.', 'plume' ) );
		}

		$is_media = 'core/media-text' === $node['name'];
		$size     = $is_media ? $settings->mediaSizeSlug ?? null : $settings->sizeSlug ?? null;
		$image    = \wp_get_attachment_image_src( $id, \is_string( $size ) ? $size : 'full' );
		if ( ! $image ) {
			return self::refuse( \__( 'That picture has no file to show.', 'plume' ) );
		}
		$url = (string) $image[0];
		$alt = \is_string( $change['alt'] ?? null )
			? \sanitize_text_field( $change['alt'] )
			: (string) \get_post_meta( $id, '_wp_attachment_image_alt', true );
		// WordPress runs a shortcode in a picture's description too.
		if ( InlineText::opens_shortcode( $alt ) ) {
			return new \WP_Error( 'plume_page_shortcode', \__( 'The picture\'s description holds a shortcode, which would run on the page. Please give it another one.', 'plume' ) );
		}

		// A picture that links to its own file or page has to link to the new one.
		$destination = $settings->linkDestination ?? '';
		$href        = match ( $destination ) {
			'media'      => (string) \wp_get_attachment_url( $id ),
			'attachment' => (string) \get_attachment_link( $id ),
			default      => null,
		};

		$old_url = '';
		foreach ( $chunks as $index => $chunk ) {
			$processor = new \WP_HTML_Tag_Processor( $chunk );
			if ( ! $processor->next_tag( [ 'tag_name' => 'img' ] ) ) {
				continue;
			}
			$old_url = (string) $processor->get_attribute( 'src' );
			if ( ! $processor->set_attribute( 'src', $url ) ) {
				return self::refuse( \__( 'That picture has no file to show.', 'plume' ) );
			}
			$processor->set_attribute( 'alt', $alt );
			foreach ( preg_split( '/\s+/', (string) $processor->get_attribute( 'class' ), -1, PREG_SPLIT_NO_EMPTY ) as $class_name ) {
				if ( preg_match( '/^wp-image-\d+$/', $class_name ) ) {
					$processor->remove_class( $class_name );
				}
			}
			$processor->add_class( 'wp-image-' . $id );
			if ( null !== $processor->get_attribute( 'data-id' ) ) {
				$processor->set_attribute( 'data-id', (string) $id );
			}
			$processor->remove_attribute( 'srcset' );
			$processor->remove_attribute( 'sizes' );
			// A tooltip written for the old picture does not describe the new one.
			$processor->remove_attribute( 'title' );
			$chunk = $processor->get_updated_html();

			$around = new \WP_HTML_Tag_Processor( $chunk );
			$passed = false;
			while ( $around->next_tag() ) {
				$passed = $passed || 'IMG' === $around->get_tag();
				// Only the link around the picture follows it. A link after it belongs to the caption.
				if ( ! $passed && 'A' === $around->get_tag() && null !== $href ) {
					$around->set_attribute( 'href', $href );
				}
				// Media and text can show its picture as the background of the figure too.
				$style = $around->get_attribute( 'style' );
				if ( $is_media && \is_string( $style ) && '' !== $old_url && str_contains( $style, $old_url ) ) {
					$around->set_attribute( 'style', str_replace( $old_url, $url, $style ) );
				}
			}
			$chunks[ $index ] = $around->get_updated_html();
			break;
		}

		if ( $is_media ) {
			$settings->mediaId   = $id;
			$settings->mediaType = 'image';
			if ( isset( $settings->mediaLink ) ) {
				$settings->mediaLink = (string) \get_attachment_link( $id );
			}
		} else {
			$settings->id = $id;
		}
		if ( 'core/cover' === $node['name'] ) {
			$settings->url = $url;
			if ( '' === $alt ) {
				unset( $settings->alt );
			} else {
				$settings->alt = $alt;
			}
		}

		$result = [
			'after' => [
				'id'  => $id,
				'alt' => $alt,
				'url' => $url,
			],
		];
		if ( preg_match( '/<figcaption[^>]*>(.+?)<\/figcaption>/s', implode( '', $chunks ), $caption ) ) {
			$result['caption_kept'] = trim( \wp_strip_all_tags( $caption[1] ) );
		}

		return $result;
	}

	// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

	/**
	 * Move and remove sections of the content that already has the field changes.
	 *
	 * The space between sections stays where it was, so only the sections change places.
	 *
	 * @since 2.7.0
	 * @param string $original Content before any change, for the words to show.
	 * @param string $content  Content with the field changes made.
	 * @param array  $tree     BlockTree::parse() of that content.
	 * @param array  $parts    Parts of the original.
	 * @param array  $wanted   Pairs of part and change, in order.
	 * @param int[]  $changed  Numbers of the parts whose fields changed.
	 * @return array{content: string, changes: array, order: int[]}|\WP_Error `order` is the sections that stay, by their first position.
	 */
	private static function arrange( string $original, string $content, array $tree, array $parts, array $wanted, array $changed ): array|\WP_Error {
		$order   = array_keys( $tree );
		$removed = [];
		$done    = [];
		foreach ( $wanted as [ $part, $change ] ) {
			$section = $part['section'];
			$op      = $change['op'];
			if ( null === $section ) {
				return self::refuse( \__( 'Only a whole section can be moved or removed.', 'plume' ) );
			}
			$locked = 'remove' === $op ? $part['holds_locked'] : isset( $part['locked'] );
			if ( $locked ) {
				return new \WP_Error(
					'plume_page_locked',
					/* translators: %d: the number of a part of the page. */
					\sprintf( \__( 'Section %d is locked, or holds something that is, so it stays where it is.', 'plume' ), $part['part'] )
				);
			}
			$from = array_search( $section, $order, true );
			if ( false === $from ) {
				return self::refuse( \__( 'A section cannot be changed after it has been removed.', 'plume' ) );
			}

			$entry = [
				'op'     => $op,
				'part'   => $part['part'],
				'type'   => $part['type'],
				'before' => self::words( $original, $part['node'] ),
			];
			array_splice( $order, $from, 1 );

			if ( 'remove' === $op ) {
				$removed[] = $section;
				$done[]    = $entry;
				continue;
			}

			$side   = isset( $change['before'] ) ? 'before' : 'after';
			$target = $parts[ (int) ( $change[ $side ] ?? 0 ) ] ?? null;
			$to     = null === $target || null === $target['section'] ? false : array_search( $target['section'], $order, true );
			if ( false === $to ) {
				return self::refuse( \__( 'A section can only be moved before or after another section.', 'plume' ) );
			}
			array_splice( $order, 'before' === $side ? $to : $to + 1, 0, [ $section ] );
			// Kept apart from `before`, which holds the words of the section that moves.
			$done[] = $entry + [
				'side'         => $side,
				'target'       => $target['part'],
				'target_words' => self::words( $original, $target['node'] ),
			];
		}

		if ( [] === $order ) {
			return self::refuse( \__( 'That would leave the page empty.', 'plume' ) );
		}

		// A change inside a section that goes away would be shown and then lost.
		$section = null;
		foreach ( $parts as $number => $part ) {
			$section = $part['section'] ?? $section;
			if ( \in_array( $number, $changed, true ) && \in_array( $section, $removed, true ) ) {
				return self::refuse( \__( 'One change is inside a section that is being removed.', 'plume' ) );
			}
		}

		$sections = [];
		$gaps     = [];
		foreach ( $tree as $index => $node ) {
			$sections[ $index ] = substr( $content, $node['start'], $node['end'] - $node['start'] );
			if ( isset( $tree[ $index + 1 ] ) ) {
				$gaps[] = substr( $content, $node['end'], $tree[ $index + 1 ]['start'] - $node['end'] );
			}
		}

		$result = substr( $content, 0, $tree[0]['start'] );
		foreach ( $order as $position => $index ) {
			$result .= ( 0 === $position ? '' : $gaps[ $position - 1 ] ) . $sections[ $index ];
		}
		$result .= substr( $content, $tree[ count( $tree ) - 1 ]['end'] );

		return [
			'content' => $result,
			'changes' => $done,
			'order'   => $order,
		];
	}

	/**
	 * The words of a whole section, to show which one is meant.
	 *
	 * @since 2.7.0
	 * @param string $content Page content.
	 * @param array  $node    Block.
	 * @return string
	 */
	private static function words( string $content, array $node ): string {
		$html = substr( $content, $node['start'], $node['end'] - $node['start'] );

		return mb_substr( trim( preg_replace( '/\s+/', ' ', \wp_strip_all_tags( $html ) ) ), 0, self::WORDS_MAX_LENGTH );
	}

	/**
	 * The refusal for a change that does not fit.
	 *
	 * @since 2.7.0
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	private static function refuse( string $message ): \WP_Error {
		return new \WP_Error( 'plume_page_bad_change', $message );
	}

	/**
	 * The refusal for a list that changes nothing.
	 *
	 * @since 2.7.0
	 * @return \WP_Error
	 */
	private static function nothing(): \WP_Error {
		return new \WP_Error( 'plume_page_no_change', \__( 'Nothing on the page would change.', 'plume' ) );
	}
}
