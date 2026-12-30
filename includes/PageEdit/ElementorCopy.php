<?php
/**
 * The unpublished copy of an Elementor page, and publishing it.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageEdit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A change is written to Elementor's own unpublished copy of the page (its autosave), where
 * the person can see it, and reaches the page only when they say so. Elementor keeps one copy
 * per person and page, so Plume notes which copies are its own and never writes over or removes
 * anybody's unsaved work.
 *
 * Elementor's save() is only ever given the elements. Given settings, it deletes every setting
 * left out and other people's unsaved copies. Everything written is read back, because it
 * drops what it cannot keep without saying so.
 *
 * @since NEXT_VERSION
 */
final class ElementorCopy {

	/**
	 * Page meta naming Plume's copy, one row for each person.
	 *
	 * @since NEXT_VERSION
	 */
	public const OWNER_META = '_plume_elementor_copy';

	/**
	 * Page meta holding the elements from before each publish.
	 *
	 * @since NEXT_VERSION
	 */
	public const BEFORE_META = '_plume_elementor_before';

	/**
	 * The event that removes a copy nobody came back to.
	 *
	 * @since NEXT_VERSION
	 */
	public const CLEANUP = 'plume_elementor_copy_cleanup';

	/**
	 * Hook the clean-up and the copy's styles.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( self::CLEANUP, [ self::class, 'remove' ], 10, 2 );
		// Elementor writes a previewed copy's styles into the live page's style file.
		\add_action( 'elementor/css-file/before_enqueue', [ self::class, 'print_styles_in_page' ] );
		\add_action( 'elementor/css-file/after_enqueue', [ self::class, 'stop_printing_styles' ] );
	}

	/**
	 * What stands in the way of writing a copy: unsaved work by this person that is not Plume's.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $page Page.
	 * @return \WP_Error|null `plume_elementor_stale` carries `copy` and `hash`, to be handed to leave().
	 */
	public static function blocking( \WP_Post $page ): ?\WP_Error {
		[ $state, $copy ] = self::state( $page, \get_current_user_id() );
		if ( 'newer' === $state ) {
			return ElementorPage::refuse( 'plume_elementor_unsaved', \__( 'You have unsaved changes to this page in Elementor. Open it in Elementor to save or discard them first.', 'plume' ) );
		}
		if ( 'older' === $state ) {
			return new \WP_Error(
				'plume_elementor_stale',
				/* translators: %s: a date. */
				\sprintf( \__( 'You have unsaved changes to this page in Elementor from %s. Leave them behind?', 'plume' ), \mysql2date( (string) \get_option( 'date_format' ), $copy->post_modified ) ),
				[
					'status' => 409,
					'copy'   => $copy->ID,
					'hash'   => self::hash( $copy->ID ),
				]
			);
		}

		return null;
	}

	/**
	 * Remove unsaved work the person has said to leave behind, if it is still what they saw.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $page Page.
	 * @param int      $copy The copy they were asked about.
	 * @param string   $hash What it held then.
	 * @return void
	 */
	public static function leave( \WP_Post $page, int $copy, string $hash ): void {
		$found = \wp_get_post_autosave( $page->ID, \get_current_user_id() );
		if ( $found && $found->ID === $copy && self::hash( $copy ) === $hash ) {
			\wp_delete_post_revision( $copy );
		}
	}

	/**
	 * Write the elements to the person's copy of the page.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post     $page     Page.
	 * @param array<mixed> $elements Elements to show.
	 * @return string|\WP_Error Address of Elementor's preview of the copy.
	 */
	public static function write( \WP_Post $page, array $elements ): string|\WP_Error {
		$blocked = self::blocking( $page );
		if ( null !== $blocked ) {
			return $blocked;
		}
		$user = \get_current_user_id();
		try {
			$copy = \Elementor\Plugin::$instance->documents->get( $page->ID, false )->get_autosave( 0, true );
			$id   = (int) $copy->get_post()->ID;
			// Noted before and after, so that a save cut short still leaves a copy known to be Plume's.
			self::note( $page->ID, $user, $id );
			$saved = $copy->save( [ 'elements' => $elements ] );
			self::note( $page->ID, $user, $id );
			self::date_after( $id, $page );
			$lost = $saved ? self::lost( $elements, ElementorPage::elements( $id ) ) : '';
			$url  = null === $lost ? (string) $copy->get_wp_preview_url() : '';
		} catch ( \Throwable $e ) {
			$lost = '';
		}
		if ( null !== $lost ) {
			self::remove( $page->ID, $user );

			return ElementorPage::refuse(
				'plume_elementor_would_lose',
				'' === $lost
					? \__( 'Elementor could not prepare a copy of this page. Change it in Elementor.', 'plume' )
					/* translators: %s: the kind of element, such as "html". */
					: \sprintf( \__( 'Elementor would change or drop a part of this page as it saves it (%s), so nothing was changed. Change it in Elementor.', 'plume' ), $lost )
			);
		}
		\wp_clear_scheduled_hook( self::CLEANUP, [ $page->ID, $user ] );
		\wp_schedule_single_event( time() + DAY_IN_SECONDS, self::CLEANUP, [ $page->ID, $user ] );

		return $url;
	}

	/**
	 * Date a copy after its page. Elementor's preview draws a copy only when it is, counted in
	 * whole seconds, and would otherwise show the page as it was beside a button that publishes.
	 *
	 * @internal Public for its test.
	 *
	 * @since NEXT_VERSION
	 * @param int      $copy_id Copy.
	 * @param \WP_Post $page    Page.
	 * @return void
	 */
	public static function date_after( int $copy_id, \WP_Post $page ): void {
		global $wpdb;

		if ( (string) \get_post_field( 'post_modified_gmt', $copy_id, 'raw' ) > $page->post_modified_gmt ) {
			return;
		}
		$next = \gmdate( 'Y-m-d H:i:s', (int) \strtotime( $page->post_modified_gmt . ' UTC' ) + 1 );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- wp_update_post() always writes the time it is.
			$wpdb->posts,
			[
				'post_modified'     => \get_date_from_gmt( $next ),
				'post_modified_gmt' => $next,
			],
			[ 'ID' => $copy_id ]
		);
		\clean_post_cache( $copy_id );
	}

	/**
	 * Remove a person's copy of a page, when it is still as Plume left it.
	 *
	 * @since NEXT_VERSION
	 * @param int      $page_id Page.
	 * @param int|null $user_id Person. The current one when null.
	 * @return void
	 */
	public static function remove( int $page_id, ?int $user_id = null ): void {
		$user_id ??= \get_current_user_id();
		$mine      = self::noted( $page_id, $user_id );
		$found     = \wp_get_post_autosave( $page_id, $user_id );
		if ( null === $mine || ! $found || $found->ID !== $mine['id'] || self::hash( $found->ID ) !== $mine['hash'] ) {
			return;
		}
		\wp_delete_post_revision( $found->ID );
		\delete_post_meta( $page_id, self::OWNER_META, $mine );
	}

	/**
	 * Remove every copy that is still as Plume left it, for when nothing is left to clean up later.
	 * Elementor would open such a copy by itself.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function remove_all(): void {
		$pages = \get_posts(
			[
				'post_type'   => 'any',
				'post_status' => [ 'any', 'trash' ],
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_key'    => self::OWNER_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Only on deactivation.
			]
		);
		foreach ( $pages as $page_id ) {
			foreach ( (array) \get_post_meta( $page_id, self::OWNER_META, false ) as $row ) {
				self::remove( (int) $page_id, (int) ( $row['user'] ?? 0 ) );
			}
		}
	}

	/**
	 * Publish the elements the person has been shown.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post     $page        Page.
	 * @param string       $change      ID of the kept change.
	 * @param string       $fingerprint The page the change was worked out on.
	 * @param array<mixed> $elements    Elements built from that page and the ticked changes.
	 * @return bool|\WP_Error
	 */
	public static function publish( \WP_Post $page, string $change, string $fingerprint, array $elements ): bool|\WP_Error {
		if ( ! PageWrites::may_publish( $page ) ) {
			return ElementorPage::refuse( 'plume_page_forbidden', \__( 'You may edit this page but not publish it.', 'plume' ), 403 );
		}
		if ( ElementorPage::fingerprint( $page->ID ) !== $fingerprint ) {
			return ElementorPage::refuse( 'plume_page_moved_on', \__( 'The page has changed since this was prepared. Ask for the change again.', 'plume' ) );
		}
		[ $state, $copy ] = self::state( $page, \get_current_user_id() );
		// A second tab may have put something else in the copy, and nothing is published unseen.
		if ( 'ours' !== $state || null !== self::lost( $elements, ElementorPage::elements( $copy->ID ) ) ) {
			return ElementorPage::refuse( 'plume_page_not_shown', \__( 'What is shown has changed. Look at the page again, then publish it.', 'plume' ) );
		}
		// Once more just before the page itself, in case a plugin was switched off meanwhile.
		$rehearsed = self::write( $page, $elements );
		if ( \is_wp_error( $rehearsed ) ) {
			return $rehearsed;
		}

		$record = [
			'post_id' => $page->ID,
			'change'  => $change,
			'data'    => (string) \get_metadata( 'post', $page->ID, '_elementor_data', true ),
			'hash'    => '',
		];
		if ( ! \add_post_meta( $page->ID, self::BEFORE_META, \wp_slash( $record ) ) ) {
			return ElementorPage::refuse( 'plume_page_no_copy', \__( 'The page as it is now could not be kept, so nothing was published.', 'plume' ), 500 );
		}
		$saved = self::save_page( $page, $elements );
		if ( true !== $saved ) {
			\delete_post_meta( $page->ID, self::BEFORE_META, \wp_slash( $record ) );

			return $saved;
		}
		// The value to be replaced is not unslashed by WordPress, unlike the new one.
		\update_post_meta( $page->ID, self::BEFORE_META, \wp_slash( [ 'hash' => ElementorPage::fingerprint( $page->ID ) ] + $record ), $record );
		foreach ( \array_slice( self::records( $page->ID ), 0, -BeforeCopies::KEEP ) as $oldest ) {
			\delete_post_meta( $page->ID, self::BEFORE_META, \wp_slash( $oldest ) );
		}

		return true;
	}

	/**
	 * What Plume last published to a page, if the page is still as it left it.
	 *
	 * @since NEXT_VERSION
	 * @param int $page_id Page.
	 * @return array{change: string, data: string, post_id: int, hash: string}|null
	 */
	public static function published( int $page_id ): ?array {
		$records = self::records( $page_id );
		$last    = end( $records );

		return $last && ElementorPage::fingerprint( $page_id ) === $last['hash'] ? $last : null;
	}

	/**
	 * Put the page back to how it was before the last publish.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Post $page   Page.
	 * @param string   $change The change whose publish is to be undone.
	 * @return bool|\WP_Error
	 */
	public static function put_back( \WP_Post $page, string $change ): bool|\WP_Error {
		if ( ! PageWrites::may_publish( $page ) ) {
			return ElementorPage::refuse( 'plume_page_forbidden', \__( 'You may edit this page but not publish it.', 'plume' ), 403 );
		}
		$record = self::published( $page->ID );
		// An older card must not undo a newer publish.
		if ( null === $record || $record['change'] !== $change ) {
			return ElementorPage::refuse( 'plume_page_moved_on', \__( 'This page has changed since Plume published it. Use the history in Elementor to go back.', 'plume' ) );
		}
		$elements  = (array) \json_decode( $record['data'], true );
		$rehearsed = self::write( $page, $elements );
		if ( \is_wp_error( $rehearsed ) ) {
			return $rehearsed;
		}
		$saved = self::save_page( $page, $elements );
		if ( true === $saved ) {
			\delete_post_meta( $page->ID, self::BEFORE_META, \wp_slash( $record ) );
		}

		return $saved;
	}

	/**
	 * Save elements to the page itself, and put the old back if they did not land as sent.
	 * Status, settings and date are Elementor's and WordPress's to keep.
	 *
	 * @param \WP_Post     $page     Page.
	 * @param array<mixed> $elements Elements.
	 * @return bool|\WP_Error
	 */
	private static function save_page( \WP_Post $page, array $elements ): bool|\WP_Error {
		$before = ElementorPage::elements( $page->ID );
		$save   = static function ( array $data ) use ( $page ): bool {
			try {
				$saved = \Elementor\Plugin::$instance->documents->get( $page->ID, false )->save( [ 'elements' => $data ] );
			} catch ( \Throwable $e ) {
				$saved = false;
			}
			\clean_post_cache( $page->ID );

			return $saved && null === self::lost( $data, ElementorPage::elements( $page->ID ) );
		};
		if ( $save( $elements ) ) {
			self::remove( $page->ID );

			return true;
		}

		return $save( $before )
			? ElementorPage::refuse( 'plume_page_altered', \__( 'Something on this site changes the page as it is saved, so it was left as it was.', 'plume' ) )
			: ElementorPage::refuse( 'plume_page_not_restored', \__( 'Something on this site changed the page as it was saved, and it could not be put back. Please check the page and its history in Elementor.', 'plume' ), 500 );
	}

	/**
	 * Elementor callback: keep the styles of Plume's copy out of the live page's style file.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $file Style file about to be used.
	 * @return void
	 */
	public static function print_styles_in_page( mixed $file ): void {
		if ( ! $file instanceof \Elementor\Core\Files\CSS\Post_Preview ) {
			return;
		}
		$page = \get_post( (int) $file->get_post_id() );
		if ( $page && 'ours' === self::state( $page, \get_current_user_id() )[0] ) {
			\add_filter( 'pre_option_elementor_css_print_method', [ self::class, 'internal' ] );
			// Styles in the page hang on this handle. A block theme draws the content before
			// Elementor registers it, and a part with no style of its own yet would draw bare.
			if ( ! \wp_style_is( 'elementor-frontend', 'registered' ) ) {
				\Elementor\Plugin::$instance->frontend->register_styles();
			}
		}
	}

	/**
	 * Elementor callback: styles are stored as the site has them again.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function stop_printing_styles(): void {
		\remove_filter( 'pre_option_elementor_css_print_method', [ self::class, 'internal' ] );
	}

	/**
	 * Elementor's setting for styles printed in the page.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function internal(): string {
		return 'internal';
	}

	/**
	 * Whose unsaved work a person's copy is.
	 *
	 * `ours` may be written over: Plume left it so, or it holds nothing the page does not.
	 * `newer` is what Elementor opens by itself; `older` it no longer does.
	 *
	 * @param \WP_Post $page    Page.
	 * @param int      $user_id Person.
	 * @return array{0: string, 1: \WP_Post|null}
	 */
	private static function state( \WP_Post $page, int $user_id ): array {
		// Not Elementor's own look-up, which misses a copy older than the page.
		$copy = \wp_get_post_autosave( $page->ID, $user_id );
		if ( ! $copy ) {
			return [ 'none', null ];
		}
		$mine  = self::noted( $page->ID, $user_id );
		$noted = null !== $mine && $copy->ID === $mine['id'] && self::hash( $copy->ID ) === $mine['hash'];
		if ( $noted || ( $page->post_content === $copy->post_content && ElementorPage::fingerprint( $page->ID ) === ElementorPage::fingerprint( $copy->ID ) ) ) {
			return [ 'ours', $copy ];
		}

		return [ $copy->post_modified_gmt > $page->post_modified_gmt ? 'newer' : 'older', $copy ];
	}

	/**
	 * A hash of everything a copy holds.
	 *
	 * @param int $copy_id Copy.
	 * @return string
	 */
	private static function hash( int $copy_id ): string {
		\clean_post_cache( $copy_id );

		return \md5( ElementorPage::fingerprint( $copy_id ) . (string) \get_post_field( 'post_content', $copy_id, 'raw' ) );
	}

	/**
	 * Note a copy as Plume's, as it is now.
	 *
	 * @param int $page_id Page.
	 * @param int $user_id Person.
	 * @param int $copy_id Copy.
	 * @return void
	 */
	private static function note( int $page_id, int $user_id, int $copy_id ): void {
		$row = [
			'user' => $user_id,
			'id'   => $copy_id,
			'hash' => self::hash( $copy_id ),
		];
		$old = self::noted( $page_id, $user_id );
		// A row each, so that two people noting at once cannot write over each other.
		if ( null === $old ) {
			\add_post_meta( $page_id, self::OWNER_META, $row );
		} else {
			\update_post_meta( $page_id, self::OWNER_META, $row, $old );
		}
	}

	/**
	 * The copy Plume noted for a person on a page.
	 *
	 * @param int $page_id Page.
	 * @param int $user_id Person.
	 * @return array{user: int, id: int, hash: string}|null
	 */
	private static function noted( int $page_id, int $user_id ): ?array {
		foreach ( (array) \get_post_meta( $page_id, self::OWNER_META, false ) as $row ) {
			if ( \is_array( $row ) && ( $row['user'] ?? 0 ) === $user_id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * The records of a page, oldest first. A plugin that duplicates a page copies its meta,
	 * so a record counts only for the page it was made from.
	 *
	 * @param int $page_id Page.
	 * @return array<int, array<string, mixed>>
	 */
	private static function records( int $page_id ): array {
		return array_values(
			array_filter(
				(array) \get_post_meta( $page_id, self::BEFORE_META, false ),
				static fn( $record ): bool => \is_array( $record ) && ( $record['post_id'] ?? 0 ) === $page_id
			)
		);
	}

	/**
	 * The first part that was not stored as it was sent.
	 *
	 * @param array<mixed> $sent   Elements sent.
	 * @param array<mixed> $stored Elements read back.
	 * @return string|null Its kind, or null when everything is there.
	 */
	private static function lost( array $sent, array $stored ): ?string {
		$stored = array_values( $stored );
		foreach ( array_values( $sent ) as $index => $element ) {
			$saved = $stored[ $index ] ?? [];
			// `styles` holds a newer element's own looks.
			foreach ( [ 'id', 'elType', 'widgetType', 'settings', 'styles' ] as $key ) {
				if ( self::sorted( $element[ $key ] ?? [] ) !== self::sorted( $saved[ $key ] ?? [] ) ) {
					return (string) ( $element['widgetType'] ?? $element['elType'] ?? 'element' );
				}
			}
			$inside = self::lost( (array) ( $element['elements'] ?? [] ), (array) ( $saved['elements'] ?? [] ) );
			if ( null !== $inside ) {
				return $inside;
			}
		}

		return \count( $sent ) === \count( $stored ) ? null : 'element';
	}

	/**
	 * A value with its keys in one order, so that only what it holds is compared.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function sorted( mixed $value ): mixed {
		if ( \is_array( $value ) ) {
			ksort( $value );
			$value = array_map( [ self::class, 'sorted' ], $value );
		}

		return $value;
	}
}
