<?php
/**
 * The designs a site has saved.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageKit\DesignSettings;
use Plume\PageKit\ThemeColours;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A saved design is a name and a design's settings, kept in one option for everyone on the site
 * who makes pages. Pages keep a copy of the settings they were drawn with, so changing or deleting
 * a design here changes no page.
 *
 * @since NEXT_VERSION
 */
final class PageDesigns {

	/**
	 * Option holding the designs, by ID.
	 *
	 * @since NEXT_VERSION
	 */
	public const OPTION = 'plume_page_designs';

	/**
	 * A safeguard for the option's size.
	 *
	 * @since NEXT_VERSION
	 */
	public const MOST = 50;

	/**
	 * Longest name, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	public const NAME_LENGTH = 40;

	/**
	 * What a saved design's ID looks like.
	 *
	 * @since NEXT_VERSION
	 */
	public const ID_PATTERN = 'd[a-z0-9]{10}';

	private const LOCK = 'plume_page_designs';

	/**
	 * The saved designs, in the order they were first saved.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{name: string, style: string, colour: string, corners: string, spacing: string, headings: string}>
	 */
	public static function all(): array {
		$stored  = \get_option( self::OPTION, [] );
		$designs = [];
		foreach ( \is_array( $stored ) ? $stored : [] as $id => $design ) {
			if ( 1 === preg_match( '/^' . self::ID_PATTERN . '\z/', (string) $id ) && \is_string( $design['name'] ?? null ) ) {
				$designs[ $id ] = [ 'name' => $design['name'] ] + DesignSettings::clean( $design );
			}
		}

		return $designs;
	}

	/**
	 * Save a new design.
	 *
	 * @since NEXT_VERSION
	 * @param string                $name  What to call it.
	 * @param array<string, string> $input Its settings.
	 * @return string|\WP_Error Its ID, or why it was not saved.
	 */
	public static function create( string $name, array $input ): string|\WP_Error {
		return self::locked(
			static function ( array $designs ) use ( $name, $input ): array|\WP_Error {
				if ( count( $designs ) >= self::MOST ) {
					return new \WP_Error(
						'plume_design_limit',
						/* translators: %d: the number of designs a site can keep. */
						sprintf( \__( 'This site already has %d saved designs. Delete one to save another.', 'plume' ), self::MOST ),
						[ 'status' => 409 ]
					);
				}
				$id     = 'd' . \strtolower( \wp_generate_password( 10, false ) );
				$design = self::checked( $designs, '', $name, $input );
				if ( \is_wp_error( $design ) ) {
					return $design;
				}
				$designs[ $id ] = $design;

				return [ $designs, $id ];
			}
		);
	}

	/**
	 * Change a saved design's name and settings.
	 *
	 * @since NEXT_VERSION
	 * @param string                $id    The design.
	 * @param string                $name  What to call it.
	 * @param array<string, string> $input Its settings.
	 * @return string|\WP_Error Its ID, or why it was not changed.
	 */
	public static function update( string $id, string $name, array $input ): string|\WP_Error {
		return self::locked(
			static function ( array $designs ) use ( $id, $name, $input ): array|\WP_Error {
				if ( ! isset( $designs[ $id ] ) ) {
					return self::gone();
				}
				$design = self::checked( $designs, $id, $name, $input );
				if ( \is_wp_error( $design ) ) {
					return $design;
				}
				$designs[ $id ] = $design;

				return [ $designs, $id ];
			}
		);
	}

	/**
	 * Delete a saved design. Deleting one already gone is not an error.
	 *
	 * @since NEXT_VERSION
	 * @param string $id The design.
	 * @return string|\WP_Error Its ID, or why it was not deleted.
	 */
	public static function delete( string $id ): string|\WP_Error {
		return self::locked(
			static function ( array $designs ) use ( $id ): array {
				unset( $designs[ $id ] );

				return [ $designs, $id ];
			}
		);
	}

	/**
	 * The answer for a design that is no longer there.
	 *
	 * @since NEXT_VERSION
	 * @return \WP_Error
	 */
	public static function gone(): \WP_Error {
		return new \WP_Error( 'plume_design_gone', \__( 'That design is no longer there. Choose another.', 'plume' ), [ 'status' => 404 ] );
	}

	/**
	 * A design ready to store, or why its name cannot be used.
	 *
	 * @param array<string, array<string, string>> $designs The designs saved now.
	 * @param string                               $id      The one being changed, or '' for a new one.
	 * @param string                               $name    Name asked for.
	 * @param array<string, string>                $input   Settings asked for.
	 * @return array<string, string>|\WP_Error
	 */
	private static function checked( array $designs, string $id, string $name, array $input ): array|\WP_Error {
		$name = trim( \sanitize_text_field( $name ) );
		if ( '' === $name || mb_strlen( $name ) > self::NAME_LENGTH ) {
			return new \WP_Error(
				'plume_design_name',
				/* translators: %d: the longest a design's name can be. */
				sprintf( \__( 'Give the design a name of up to %d characters.', 'plume' ), self::NAME_LENGTH ),
				[ 'status' => 400 ]
			);
		}
		$taken = array_merge( PageLooks::built_in_names(), array_column( array_diff_key( $designs, [ $id => true ] ), 'name' ) );
		if ( \in_array( mb_strtolower( $name ), array_map( 'mb_strtolower', $taken ), true ) ) {
			return new \WP_Error( 'plume_design_name', \__( 'There is already a design with that name.', 'plume' ), [ 'status' => 409 ] );
		}

		$design = DesignSettings::clean( $input );
		// A light background is asked for one page at a time, never saved with a design.
		unset( $design['background'] );
		// A new colour has to be one the theme offers today. A design keeps the one it has, as a theme switched back brings it again.
		if ( '' !== $design['colour']
			&& ( $designs[ $id ]['colour'] ?? '' ) !== $design['colour']
			&& ! \in_array( $design['colour'], array_column( ThemeColours::choices()['colours'], 'slug' ), true )
		) {
			$design['colour'] = '';
		}

		return [ 'name' => $name ] + $design;
	}

	/**
	 * Change the option while no one else is changing it.
	 *
	 * @param callable $change Given the designs, returns the new designs and an ID, or an error.
	 * @return string|\WP_Error
	 */
	private static function locked( callable $change ): string|\WP_Error {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! \WP_Upgrader::create_lock( self::LOCK, MINUTE_IN_SECONDS ) ) {
			return new \WP_Error( 'plume_design_busy', \__( 'The designs are being changed. Give it a moment, then try again.', 'plume' ), [ 'status' => 409 ] );
		}
		try {
			\wp_cache_delete( self::OPTION, 'options' );
			$changed = $change( self::all() );
			if ( \is_wp_error( $changed ) ) {
				return $changed;
			}
			[ $designs, $id ] = $changed;
			// Not autoloaded: only the screens that show or draw designs need it.
			\update_option( self::OPTION, $designs, false );

			return $id;
		} finally {
			\WP_Upgrader::release_lock( self::LOCK );
		}
	}
}
