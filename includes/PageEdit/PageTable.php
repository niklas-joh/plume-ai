<?php
/**
 * The rows of a table block, to read and to rewrite.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the body of a table block as rows of words, and writes new rows into it.
 *
 * Opening hours, addresses and price lists are tables. Only a plain table is read: one body,
 * every row the same number of cells, no merged cells and words the marks can carry. A cell
 * that does not change keeps its bytes, and the head, foot and caption are never touched.
 *
 * @since NEXT_VERSION
 */
final class PageTable {

	/**
	 * Most rows a table may have.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_ROWS = 30;

	/**
	 * The attributes of one tag, with any ">" inside a quoted value left alone.
	 *
	 * @since NEXT_VERSION
	 */
	private const ATTRIBUTES = '(?:\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*)?';

	/**
	 * The words of every cell, row by row.
	 *
	 * @since NEXT_VERSION
	 * @param string $html The table block's own HTML.
	 * @return string[][]|null Null when the table cannot be rewritten safely.
	 */
	public static function rows( string $html ): ?array {
		$table = self::read( $html );

		return null === $table ? null : array_map( [ self::class, 'words' ], $table['rows'] );
	}

	/**
	 * The HTML with new rows, and the rows that differ.
	 *
	 * @since NEXT_VERSION
	 * @param string $html The table block's own HTML.
	 * @param mixed  $rows New rows, each a list of cell words in the marks.
	 * @return array{html: string, before: string[][], after: string[][]}|\WP_Error `before` and `after` hold only the rows that differ.
	 */
	public static function write( string $html, mixed $rows ): array|\WP_Error {
		$table = self::read( $html );
		if ( null === $table ) {
			return self::refuse( \__( 'This table cannot be changed here.', 'plume' ) );
		}

		$old     = array_map( [ self::class, 'words' ], $table['rows'] );
		$columns = \count( $old[0] );
		$invalid = self::invalid( $rows, $columns );
		if ( null !== $invalid ) {
			return $invalid;
		}
		$rows = array_values( array_map( 'array_values', $rows ) );

		$pairs   = self::pair( $old, $rows );
		$written = [];
		$changed = [];
		foreach ( $rows as $index => $row ) {
			$from = $pairs[ $index ];
			if ( null !== $from && $old[ $from ] === $row ) {
				$written[] = $table['rows'][ $from ]['html'];
				continue;
			}

			$like  = $table['rows'][ $from ?? \count( $old ) - 1 ];
			$cells = '';
			foreach ( $row as $column => $words ) {
				$cell = $like['cells'][ $column ];
				if ( null !== $from && $cell['words'] === $words ) {
					$cells .= $cell['open'] . $cell['inner'] . $cell['close'];
					continue;
				}
				$inner = self::inner( $words, null === $from ? '' : $cell['inner'] );
				if ( \is_wp_error( $inner ) ) {
					return $inner;
				}
				$cells .= $cell['open'] . $inner . $cell['close'];
			}
			$written[] = $like['open'] . $cells . '</tr>';
			$changed[] = $index;
		}

		$kept = array_filter(
			$pairs,
			static fn( ?int $from, int $index ): bool => null !== $from && $old[ $from ] === $rows[ $index ],
			ARRAY_FILTER_USE_BOTH
		);
		$gone = array_values( array_diff( array_keys( $old ), $kept ) );
		$body = implode( $table['gap'], $written );
		// Rows that only change places are all kept, so the whole table is what differs.
		if ( [] === $gone && [] === $changed && substr( $html, $table['at'], $table['length'] ) !== $body ) {
			$gone    = array_keys( $old );
			$changed = array_keys( $rows );
		}

		return [
			'html'   => substr_replace( $html, $body, $table['at'], $table['length'] ),
			'before' => array_map( static fn( int $index ): array => $old[ $index ], $gone ),
			'after'  => array_map( static fn( int $index ): array => $rows[ $index ], $changed ),
		];
	}

	/**
	 * The body of a table, cell by cell.
	 *
	 * @since NEXT_VERSION
	 * @param string $html The table block's own HTML.
	 * @return array{at: int, length: int, gap: string, rows: array<int, array<string, mixed>>}|null
	 */
	private static function read( string $html ): ?array {
		if ( 1 !== preg_match_all( '/<tbody[\s>]/i', $html ) || ! preg_match( '/<tbody' . self::ATTRIBUTES . '>(.*?)<\/tbody>/s', $html, $found, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		[ $body, $at ] = $found[1];

		$row_pattern  = '/\G(\s*)(<tr' . self::ATTRIBUTES . '>)(.*?)<\/tr>/s';
		$cell_pattern = '/\G\s*(<(td|th)' . self::ATTRIBUTES . '>)(.*?)(<\/\2>)/s';
		$rows         = [];
		$gap          = '';
		$position     = 0;
		while ( preg_match( $row_pattern, $body, $row, 0, $position ) ) {
			[ $whole, $before, $open, $inside ] = $row;

			$cells = [];
			$from  = 0;
			while ( preg_match( $cell_pattern, $inside, $cell, 0, $from ) ) {
				[ $all, $cell_open, , $inner, $close ] = $cell;

				$tag   = new \WP_HTML_Tag_Processor( $cell_open );
				$words = InlineText::to_marks( $inner );
				$tag->next_tag();
				if ( null !== $tag->get_attribute( 'rowspan' ) || null !== $tag->get_attribute( 'colspan' ) || null === $words || InlineText::opens_shortcode( $inner ) ) {
					return null;
				}
				$cells[] = [
					'open'  => $cell_open,
					'inner' => $inner,
					'close' => $close,
					'words' => $words,
				];
				$from   += \strlen( $all );
			}
			if ( [] === $cells || '' !== trim( substr( $inside, $from ) ) ) {
				return null;
			}

			if ( 1 === \count( $rows ) ) {
				$gap = $before;
			}
			$rows[]    = [
				'open'  => $open,
				'cells' => $cells,
				'html'  => substr( $whole, \strlen( $before ) ),
			];
			$position += \strlen( $whole );
		}

		if ( [] === $rows || \count( $rows ) > self::MAX_ROWS || '' !== trim( substr( $body, $position ) ) || 1 !== \count( array_unique( array_map( static fn( array $row ): int => \count( $row['cells'] ), $rows ) ) ) ) {
			return null;
		}

		$lead = \strlen( $body ) - \strlen( ltrim( $body ) );

		return [
			'at'     => $at + $lead,
			'length' => $position - $lead,
			'gap'    => $gap,
			'rows'   => $rows,
		];
	}

	/**
	 * The words of one row.
	 *
	 * @since NEXT_VERSION
	 * @param array $row One row from read().
	 * @return string[]
	 */
	private static function words( array $row ): array {
		return array_column( $row['cells'], 'words' );
	}

	/**
	 * Which old row each new row is made from.
	 *
	 * A row that is the same is kept as it is. A changed row is paired with one that starts
	 * the same, such as the same day, and then with the next one left over.
	 *
	 * @since NEXT_VERSION
	 * @param string[][] $old Old rows.
	 * @param string[][] $rows New rows.
	 * @return array<int, int|null> By the number of the new row; null for a new row with nothing to follow.
	 */
	private static function pair( array $old, array $rows ): array {
		$pairs = array_fill( 0, \count( $rows ), null );
		$free  = $old;
		$rules = [
			static fn( array $was, array $is ): bool => $was === $is,
			static fn( array $was, array $is ): bool => $was[0] === $is[0],
			static fn(): bool => true,
		];
		foreach ( $rules as $matches ) {
			foreach ( $rows as $index => $row ) {
				if ( null !== $pairs[ $index ] ) {
					continue;
				}
				foreach ( $free as $from => $was ) {
					if ( $matches( $was, $row ) ) {
						$pairs[ $index ] = $from;
						unset( $free[ $from ] );
						break;
					}
				}
			}
		}

		return $pairs;
	}

	/**
	 * The refusal for rows this table cannot take.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $rows    New rows.
	 * @param int   $columns Cells in each row of the table.
	 * @return \WP_Error|null
	 */
	private static function invalid( mixed $rows, int $columns ): ?\WP_Error {
		if ( ! \is_array( $rows ) || [] === $rows || \count( $rows ) > self::MAX_ROWS ) {
			/* translators: %d: the most rows a table may have. */
			return self::refuse( \sprintf( \__( 'A table needs between 1 and %d rows. To take the whole table away, remove its section.', 'plume' ), self::MAX_ROWS ) );
		}
		foreach ( $rows as $row ) {
			if ( ! \is_array( $row ) || \count( $row ) !== $columns || \count( array_filter( $row, 'is_string' ) ) !== $columns ) {
				/* translators: %d: the number of columns of a table. */
				return self::refuse( \sprintf( \__( 'Every row of this table needs %d cells.', 'plume' ), $columns ) );
			}
			foreach ( $row as $words ) {
				if ( mb_strlen( $words ) > PageChanges::MAX_TEXT_LENGTH ) {
					/* translators: %d: a number of characters. */
					return self::refuse( \sprintf( \__( 'That is too long for one change. The most is %d characters.', 'plume' ), PageChanges::MAX_TEXT_LENGTH ) );
				}
			}
		}

		return null;
	}

	/**
	 * The HTML of a cell's new words.
	 *
	 * @since NEXT_VERSION
	 * @param string $words     New words in the marks.
	 * @param string $old_inner What the cell held, whose links keep their own tag.
	 * @return string|\WP_Error
	 */
	private static function inner( string $words, string $old_inner ): string|\WP_Error {
		// A cell may be empty, which to_html() refuses for a paragraph.
		if ( '' === trim( str_replace( "\xC2\xA0", ' ', $words ) ) ) {
			return '';
		}

		return InlineText::to_html( $words, $old_inner );
	}

	/**
	 * A refusal of a change.
	 *
	 * @since NEXT_VERSION
	 * @param string $message Message for the person.
	 * @return \WP_Error
	 */
	private static function refuse( string $message ): \WP_Error {
		return new \WP_Error( 'plume_page_bad_change', $message, [ 'status' => 409 ] );
	}
}
