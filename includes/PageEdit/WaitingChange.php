<?php
/**
 * A page change asked for in chat that is still waiting while another is asked for.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A new change is worked out on the saved page, which holds nothing of a waiting one. So the
 * model is given the waiting entries, numbered, gives the whole list again, and a list that
 * leaves one out without saying so is sent back. What the person is shown is then one change
 * of the saved page, applied as any other.
 *
 * @since NEXT_VERSION
 */
final class WaitingChange {

	/**
	 * The tool argument naming the waiting entries the person asked to drop.
	 *
	 * @since NEXT_VERSION
	 */
	public const TAKE_BACK = 'take_back';

	/**
	 * The instruction, added only while a change waits.
	 *
	 * @since NEXT_VERSION
	 * @return string One line.
	 */
	public static function rule(): string {
		return '- waiting_changes holds changes already proposed in this chat and not applied yet. The parts still show the page without them. Your list takes the place of that one, so give every waiting change again with the new ones: keep a waiting addition exactly as it is, and alter other waiting changes only as the person now asks. To drop one, or to reword something that is being added, put its number in take_back and leave it out or give the new version. If you only answer a question, send no changes.';
	}

	/**
	 * The `take_back` property of the tool.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		return [
			'type'        => 'array',
			'description' => 'Numbers of waiting changes to drop or replace. Only when the person asks for that.',
			'items'       => [ 'type' => 'integer' ],
		];
	}

	/**
	 * The reply when a waiting change was dropped without a new one.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function dropped_message(): string {
		return __( 'The waiting change has been dropped. Nothing on your page has changed.', 'plume' );
	}

	/**
	 * Note on a failure that it was worked out beside a waiting change, where the two may
	 * be more than one go takes, so that asking again would fail the same way.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Error $error Why it could not be prepared.
	 */
	public static function mark( \WP_Error $error ): void {
		if ( \in_array( $error->get_error_code(), [ 'plume_page_bad_change', 'plume_page_cut_off', 'plume_page_unfinished' ], true ) ) {
			$error->add_data( (array) $error->get_error_data() + [ 'beside_waiting' => true ] );
		}
	}

	/**
	 * What to add to the reply for a failure that was noted so.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Error $error Why it could not be prepared.
	 * @return string Empty when a waiting change had nothing to do with it.
	 */
	public static function apply_first( \WP_Error $error ): string {
		return empty( $error->get_error_data()['beside_waiting'] )
			? ''
			: __( 'You have a change you have not applied yet. Apply it and save first, then ask again.', 'plume' );
	}

	/**
	 * The waiting entries as the model is shown them.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $entries Waiting entries.
	 * @return array<int, array<string, mixed>>
	 */
	public static function numbered( array $entries ): array {
		$entries = array_values( $entries );

		return array_map(
			static fn( int $number, array $entry ): array => [ 'number' => $number ] + $entry,
			array_keys( $entries ),
			$entries
		);
	}

	/**
	 * Whether a new list stands for the waiting one, or why it cannot be taken: it leaves out
	 * a waiting change without saying so. No entries and nothing taken back is only an answer,
	 * and the waiting change stays.
	 *
	 * A target names what an entry changes, not the words it changes it to. What is added has
	 * nothing there to name, so its target is all it holds (see of_addition()).
	 *
	 * @since NEXT_VERSION
	 * @param string[] $waiting    Target of each waiting entry, in the order numbered() gave them.
	 * @param string[] $given      Target of each new entry.
	 * @param mixed    $taken_back The model's `take_back`.
	 * @return bool|\WP_Error The error is worded for the model.
	 */
	public static function replaces( array $waiting, array $given, mixed $taken_back ): bool|\WP_Error {
		$dropped = array_map( 'intval', (array) $taken_back );
		if ( [] === $given && [] === $dropped ) {
			return false;
		}
		$left    = array_count_values( $given );
		$missing = [];
		foreach ( array_values( $waiting ) as $number => $target ) {
			if ( \in_array( $number, $dropped, true ) ) {
				continue;
			}
			if ( empty( $left[ $target ] ) ) {
				$missing[] = $number;
				continue;
			}
			--$left[ $target ];
		}
		if ( [] !== $missing ) {
			return new \WP_Error(
				'plume_page_bad_change',
				'Your list leaves out waiting change ' . implode( ', ', $missing ) . '. Give it again in the same list as the new changes, or put its number in take_back if the person asked to drop or reword it.',
				[ 'status' => 409 ]
			);
		}

		// With nothing new given, only taking back every waiting change drops them.
		return [] !== $given || [] === array_diff( array_keys( array_values( $waiting ) ), $dropped );
	}

	/**
	 * The target of something added: all it holds, wherever it is put.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $entry The entry.
	 * @return string
	 */
	public static function of_addition( array $entry ): string {
		unset( $entry['before'], $entry['after'], $entry['number'] );

		return (string) \wp_json_encode( self::settled( $entry ) );
	}

	/**
	 * A value with its keys in one order and nothing empty in it, so that the same thing
	 * given twice reads the same.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function settled( mixed $value ): mixed {
		if ( \is_string( $value ) ) {
			return trim( $value );
		}
		if ( ! \is_array( $value ) ) {
			return $value;
		}
		$value = array_filter( array_map( [ self::class, 'settled' ], $value ), static fn( mixed $item ): bool => ! \in_array( $item, [ '', [], null ], true ) );
		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}

		return $value;
	}
}
