<?php
/**
 * Moving, removing and copying what is already on an Elementor page.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Works on the page's elements by their IDs, and on the lines of a list, tabs or accordion by
 * their place. Nothing is ever built from scratch: what is new is a copy of something that is
 * already there.
 *
 * @since NEXT_VERSION
 */
final class ElementorStructure {

	/**
	 * Every element by its ID, with the ID of the one it sits in and how freely it may be
	 * handled, which is as freely as the least free thing it holds. See ElementorFields::fixed().
	 *
	 * @since NEXT_VERSION
	 * @param array<mixed> $elements The page's elements.
	 * @param string       $inside_of ID of the element they sit in.
	 * @return array<string, array{element: array<string, mixed>, parent: string, fixed: int, section: int}>
	 */
	public static function map( array $elements, string $inside_of = '' ): array {
		$map     = [];
		$section = -1;
		foreach ( $elements as $element ) {
			++$section;
			$id     = (string) ( $element['id'] ?? '' );
			$inside = self::map( (array) ( $element['elements'] ?? [] ), $id );
			$map   += [
				$id => [
					'element' => $element,
					'parent'  => $inside_of,
					'fixed'   => max( ElementorFields::fixed( $element ), 0, ...array_column( $inside, 'fixed' ) ),
					'section' => $section,
				],
			];
			foreach ( $inside as $child => $row ) {
				$map += [ $child => [ 'section' => $section ] + $row ];
			}
		}

		return $map;
	}

	/**
	 * The parts of a page with its boxes after them, so that both can be named by number.
	 *
	 * @since NEXT_VERSION
	 * @param array $parts Parts, as ElementorFields::parts() gives them.
	 * @param array $map   As map() gives it.
	 * @return array<int, array<string, mixed>> A box has `holds`, the numbers of what is in it.
	 */
	public static function with_boxes( array $parts, array $map ): array {
		$numbers = array_column( $parts, 'number', 'id' );
		$boxes   = array_keys( array_filter( $map, static fn( array $row ): bool => empty( $row['element']['widgetType'] ) ) );
		foreach ( $boxes as $id ) {
			$numbers[ $id ] = \count( $numbers );
		}
		foreach ( $boxes as $id ) {
			$holds = [];
			foreach ( (array) ( $map[ $id ]['element']['elements'] ?? [] ) as $child ) {
				$holds[] = $numbers[ $child['id'] ?? '' ] ?? null;
			}
			$parts[] = [
				'number'  => $numbers[ $id ],
				'id'      => (string) $id,
				'widget'  => '' === $map[ $id ]['parent'] ? 'section' : (string) ( $map[ $id ]['element']['elType'] ?? '' ),
				// Dividers and the like have no number.
				'holds'   => array_values( array_filter( $holds, 'is_int' ) ),
				'fields'  => [],
				'left'    => [],
				'section' => $map[ $id ]['section'],
			];
		}

		return array_map( static fn( array $part ): array => $part + [ 'fixed' => $map[ $part['id'] ]['fixed'] ?? 2 ], $parts );
	}

	/**
	 * Whether one element may be put next to another. The page keeps its shape: what sits at
	 * the top stays at the top, and a column stays among its own.
	 *
	 * @since NEXT_VERSION
	 * @param array  $map  As map() gives it.
	 * @param string $id   Element to move.
	 * @param string $next Element to put it next to.
	 * @return bool
	 */
	public static function fits( array $map, string $id, string $next ): bool {
		for ( $above = $next; '' !== $above; $above = $map[ $above ]['parent'] ) {
			if ( $above === $id ) {
				return false;
			}
		}
		$column = static fn( string $of ): bool => 'column' === ( $map[ $of ]['element']['elType'] ?? '' );
		if ( $column( $id ) || $column( $next ) ) {
			return $column( $id ) && $column( $next ) && $map[ $id ]['parent'] === $map[ $next ]['parent'];
		}

		return ( '' === $map[ $id ]['parent'] ) === ( '' === $map[ $next ]['parent'] );
	}

	/**
	 * A copy of an element with IDs of its own, for itself, its list lines and its styles.
	 *
	 * @since NEXT_VERSION
	 * @param array $element Element.
	 * @return array<string, mixed>
	 */
	public static function copy( array $element ): array {
		$element['id'] = \Elementor\Utils::generate_random_string();
		// An anchor or a CSS ID names one element on a page.
		unset( $element['settings']['_element_id'], $element['settings']['_cssid'] );
		foreach ( (array) ( $element['settings'] ?? [] ) as $name => $value ) {
			if ( \is_array( $value ) && array_is_list( $value ) ) {
				$element['settings'][ $name ] = array_map(
					static fn( $line ) => isset( $line['_id'] ) ? [ '_id' => \Elementor\Utils::generate_random_string() ] + $line : $line,
					$value
				);
			}
		}
		if ( ! empty( $element['styles'] ) ) {
			// A newer element's own styles are named after it. Elementor renames them the same way on import.
			$element = \Elementor\Modules\AtomicWidgets\ImportExport\Modifiers\Styles_Ids_Modifier::make()->run( $element );
		}
		if ( ! empty( $element['elements'] ) ) {
			$element['elements'] = array_map( [ self::class, 'copy' ], $element['elements'] );
		}

		return $element;
	}

	/**
	 * The page's elements with lines added and removed, then copies put in, moves made and
	 * elements taken out. Each names what it works on by ID, so one does not shift another.
	 *
	 * @since NEXT_VERSION
	 * @param array<mixed>                     $elements The page's elements.
	 * @param array<int, array<string, mixed>> $steps    Each with `op` and `id`. `add` has `node`,
	 *                                                   `move` has `to` and `before`. For a line of
	 *                                                   a list, `list` and `line`.
	 * @return array<mixed>
	 */
	public static function apply( array $elements, array $steps ): array {
		$lines = [];
		$rest  = [
			'add'    => [],
			'move'   => [],
			'remove' => [],
		];
		foreach ( $steps as $step ) {
			if ( isset( $step['list'] ) ) {
				$lines[ $step['id'] ][ $step['list'] ][ $step['line'] ][ $step['op'] ][] = $step['node'] ?? null;
			} else {
				$rest[ $step['op'] ][] = $step;
			}
		}
		foreach ( $lines as $id => $lists ) {
			$elements = self::at(
				$elements,
				(string) $id,
				static function ( array $element ) use ( $lists ): array {
					foreach ( $lists as $list => $changes ) {
						$new = [];
						foreach ( array_values( (array) ( $element['settings'][ $list ] ?? [] ) ) as $line => $item ) {
							if ( ! isset( $changes[ $line ]['remove'] ) ) {
								$new[] = $item;
							}
							array_push( $new, ...( $changes[ $line ]['add'] ?? [] ) );
						}
						$element['settings'][ $list ] = $new;
					}

					return [ $element ];
				}
			);
		}
		$columns = self::columns( $elements );
		// Last first, so that several copies of one stay in the order they were asked for.
		foreach ( array_reverse( $rest['add'] ) as $step ) {
			$elements = self::at( $elements, $step['id'], static fn( array $element ): array => [ $element, $step['node'] ] );
		}
		foreach ( $rest['move'] as $step ) {
			$map  = self::map( $elements );
			$node = $map[ $step['id'] ]['element'] ?? null;
			if ( null === $node || ! isset( $map[ $step['to'] ] ) ) {
				continue;
			}
			$elements = self::at( $elements, $step['id'], static fn(): array => [] );
			$elements = self::at( $elements, $step['to'], static fn( array $element ): array => $step['before'] ? [ $node, $element ] : [ $element, $node ] );
		}
		foreach ( $rest['remove'] as $step ) {
			$elements = self::at( $elements, $step['id'], static fn(): array => [] );
		}

		return self::evened( $elements, $columns );
	}

	/**
	 * The elements with one of them swapped for what `$put` gives for it.
	 *
	 * @param array<mixed> $elements Elements.
	 * @param string       $id       The one.
	 * @param callable     $put      Given it, gives the list to put in its place.
	 * @return array<mixed>
	 */
	private static function at( array $elements, string $id, callable $put ): array {
		$new = [];
		foreach ( $elements as $element ) {
			if ( ( $element['id'] ?? '' ) === $id ) {
				array_push( $new, ...$put( $element ) );
				continue;
			}
			if ( ! empty( $element['elements'] ) ) {
				$element['elements'] = self::at( $element['elements'], $id, $put );
			}
			$new[] = $element;
		}

		return $new;
	}

	/**
	 * How many columns each old style section has.
	 *
	 * @param array<mixed> $elements Elements.
	 * @return array<string, int>
	 */
	private static function columns( array $elements ): array {
		$count = [];
		foreach ( self::map( $elements ) as $id => $row ) {
			if ( 'section' === ( $row['element']['elType'] ?? '' ) ) {
				$count[ $id ] = \count( (array) ( $row['element']['elements'] ?? [] ) );
			}
		}

		return $count;
	}

	/**
	 * Share the width evenly where a section gained or lost a column, as Elementor's editor does.
	 *
	 * @param array<mixed>       $elements Elements.
	 * @param array<string, int> $before   As columns() gave it.
	 * @return array<mixed>
	 */
	private static function evened( array $elements, array $before ): array {
		foreach ( self::columns( $elements ) as $id => $count ) {
			if ( $count && isset( $before[ $id ] ) && $before[ $id ] !== $count ) {
				$elements = self::at(
					$elements,
					(string) $id,
					static function ( array $section ) use ( $count ): array {
						foreach ( $section['elements'] as &$column ) {
							$column['settings']['_column_size'] = intdiv( 100, $count );
							$column['settings']['_inline_size'] = null;
						}

						return [ $section ];
					}
				);
			}
		}

		return $elements;
	}
}
