<?php
/**
 * Adds the fonts a page's design asks for, through WordPress's Font Library.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Takes a family from core's Google Fonts collection, keeps its files on this site and switches it
 * on, as the Font Library screen does. The fonts are WordPress's own from then on, so a page keeps
 * them without Plume, and visitors never contact Google.
 *
 * @since NEXT_VERSION
 */
final class DesignFonts {

	/**
	 * The only place a font file is fetched from.
	 */
	private const HOST = 'fonts.gstatic.com';

	/**
	 * Largest font file taken. The collection's largest Latin files are well under this.
	 */
	private const LARGEST = 3 * MB_IN_BYTES;

	/**
	 * The faces a page uses, as weight and style.
	 */
	private const FACES = [ '400 normal', '700 normal', '400 italic' ];

	/**
	 * Whether this person can have fonts added. The Font Library asks the same right.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person.
	 * @return bool
	 */
	public static function available( int $user_id ): bool {
		return \user_can( $user_id, 'edit_theme_options' ) && null !== self::collection();
	}

	/**
	 * Whether a font could be added now: the list can be read and the fonts folder written to.
	 * Asked before any credit is used.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function ready(): bool {
		$folder = \wp_get_font_dir();

		return [] !== self::listed_families() && \wp_mkdir_p( $folder['path'] ) && \wp_is_writable( $folder['path'] );
	}

	/**
	 * Add the named families, or find them where the site already has them.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $names Role => family name, as the AI sent it.
	 * @return array<string, string> Role => preset slug, for those the site now has.
	 */
	public static function add( array $names ): array {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		// One at a time for the whole site: they all write to the same global styles.
		if ( ! \WP_Upgrader::create_lock( 'plume_fonts', 5 * MINUTE_IN_SECONDS ) ) {
			return [];
		}

		try {
			$slugs = [];
			$done  = [];
			foreach ( $names as $role => $name ) {
				if ( ! is_string( $name ) || '' === trim( $name ) ) {
					continue;
				}
				$key = strtolower( trim( $name ) );
				if ( ! array_key_exists( $key, $done ) ) {
					$done[ $key ] = self::active( $key ) ?? self::install( $key );
				}
				if ( null !== $done[ $key ] ) {
					$slugs[ $role ] = \_wp_to_kebab_case( $done[ $key ] );
				}
			}

			return $slugs;
		} finally {
			\WP_Upgrader::release_lock( 'plume_fonts' );
		}
	}

	/**
	 * Core's Google Fonts collection, or null where a site has removed it.
	 *
	 * @return \WP_Font_Collection|null
	 */
	private static function collection(): ?\WP_Font_Collection {
		return class_exists( '\WP_Font_Library' ) ? \WP_Font_Library::get_instance()->get_font_collection( 'google-fonts' ) : null;
	}

	/**
	 * The collection's families. WordPress fetches the list from WordPress.org and keeps it a day.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function listed_families(): array {
		$data = self::collection()?->get_data();

		return is_array( $data ) ? (array) ( $data['font_families'] ?? [] ) : [];
	}

	/**
	 * The slug of a font the site already uses by this name, from its theme or its library.
	 *
	 * @param string $name Family name in lower case.
	 * @return string|null
	 */
	private static function active( string $name ): ?string {
		foreach ( (array) \wp_get_global_settings( [ 'typography', 'fontFamilies' ] ) as $origin ) {
			foreach ( (array) $origin as $font ) {
				if ( isset( $font['name'], $font['slug'] ) && strtolower( (string) $font['name'] ) === $name ) {
					return (string) $font['slug'];
				}
			}
		}

		return null;
	}

	/**
	 * Put a family in the Font Library, unless it is there, and switch it on.
	 *
	 * @param string $name Family name in lower case.
	 * @return string|null Its slug, or null when it could not be added.
	 */
	private static function install( string $name ): ?string {
		$listed = null;
		foreach ( self::listed_families() as $family ) {
			if ( strtolower( (string) ( $family['font_family_settings']['name'] ?? '' ) ) === $name ) {
				$listed = $family['font_family_settings'];
				break;
			}
		}
		if ( null === $listed || ! isset( $listed['slug'], $listed['fontFamily'] ) ) {
			return null;
		}

		$slug  = (string) $listed['slug'];
		$found = \get_posts(
			[
				'post_type'   => 'wp_font_family',
				'name'        => $slug,
				'post_status' => 'publish',
				'numberposts' => 1,
				'fields'      => 'ids',
			]
		);
		$id    = $found ? (int) $found[0] : self::create_family( $listed );
		if ( null === $id ) {
			return null;
		}

		$before = self::face_ids( $id );
		$faces  = self::installed_faces( $id );
		if ( [] === $faces ) {
			$faces = self::add_faces( $id, $slug, (array) ( $listed['fontFace'] ?? [] ) );
		}
		$done = [] !== $faces && self::activate(
			[
				'name'       => (string) $listed['name'],
				'slug'       => $slug,
				'fontFamily' => (string) $listed['fontFamily'],
				'fontFace'   => $faces,
			]
		);
		if ( ! $done ) {
			// Only what this request made. Deleting a face takes its file with it.
			foreach ( array_diff( self::face_ids( $id ), $before ) as $face ) {
				\wp_delete_post( $face, true );
			}
			if ( ! $found ) {
				\wp_delete_post( $id, true );
			}
		}

		return $done ? $slug : null;
	}

	/**
	 * A new family in the library.
	 *
	 * @param array<string, mixed> $listed The collection's settings for it.
	 * @return int|null
	 */
	private static function create_family( array $listed ): ?int {
		$made = self::rest(
			'POST',
			'/wp/v2/font-families',
			[
				'font_family_settings' => (string) \wp_json_encode(
					[
						'name'       => $listed['name'],
						'slug'       => $listed['slug'],
						'fontFamily' => $listed['fontFamily'],
					]
				),
			]
		);

		return isset( $made['id'] ) ? (int) $made['id'] : null;
	}

	/**
	 * The faces a library family has.
	 *
	 * @param int $id Family.
	 * @return int[]
	 */
	private static function face_ids( int $id ): array {
		return array_map(
			'intval',
			\get_posts(
				[
					'post_type'   => 'wp_font_face',
					'post_parent' => $id,
					'post_status' => 'publish',
					'numberposts' => 100,
					'fields'      => 'ids',
				]
			)
		);
	}

	/**
	 * The settings of the faces a library family has.
	 *
	 * @param int $id Family.
	 * @return array<int, array<string, mixed>>
	 */
	private static function installed_faces( int $id ): array {
		$faces = [];
		foreach ( self::face_ids( $id ) as $face ) {
			$settings = json_decode( (string) \get_post_field( 'post_content', $face, 'raw' ), true );
			if ( is_array( $settings ) && isset( $settings['src'] ) ) {
				$faces[] = $settings;
			}
		}

		return $faces;
	}

	/**
	 * Keep the faces a page uses on this site.
	 *
	 * @param int                              $id     Family.
	 * @param string                           $slug   Family slug.
	 * @param array<int, array<string, mixed>> $listed The collection's faces.
	 * @return array<int, array<string, string>> Settings of the faces added.
	 */
	private static function add_faces( int $id, string $slug, array $listed ): array {
		$wanted = [];
		foreach ( $listed as $face ) {
			$is = ( $face['fontWeight'] ?? '' ) . ' ' . ( $face['fontStyle'] ?? '' );
			if ( in_array( $is, self::FACES, true ) ) {
				$wanted[ $is ] = $face;
			}
		}
		// Some families come in one weight that is not 400.
		if ( [] === $wanted ) {
			$upright = array_filter( $listed, static fn( array $face ): bool => 'normal' === ( $face['fontStyle'] ?? '' ) );
			$wanted  = array_slice( $upright, 0, 1 );
		}

		$added = [];
		foreach ( $wanted as $face ) {
			$source = (array) ( $face['src'] ?? [] );
			$file   = self::fetch( (string) reset( $source ), sanitize_file_name( "{$slug}-{$face['fontWeight']}-{$face['fontStyle']}.woff2" ) );
			if ( null === $file ) {
				continue;
			}
			$settings = [
				'fontFamily' => (string) ( $face['fontFamily'] ?? '' ),
				'fontStyle'  => (string) $face['fontStyle'],
				'fontWeight' => (string) $face['fontWeight'],
				'src'        => $file['url'],
			];
			$made     = self::rest( 'POST', "/wp/v2/font-families/{$id}/font-faces", [ 'font_face_settings' => (string) \wp_json_encode( $settings ) ] );
			if ( ! isset( $made['id'] ) ) {
				\wp_delete_file( $file['file'] );
				continue;
			}
			// Core writes this only for a file uploaded with the request. Without it, removing the font leaves the file.
			\add_post_meta( (int) $made['id'], '_wp_font_face_file', ltrim( str_replace( \wp_get_font_dir()['basedir'], '', $file['file'] ), '/' ) );
			$added[] = $settings;
		}

		return $added;
	}

	/**
	 * Fetch one font file into the site's fonts folder.
	 *
	 * @param string $address Address from the collection.
	 * @param string $name    File name to keep it as.
	 * @return array{file: string, url: string}|null
	 */
	private static function fetch( string $address, string $name ): ?array {
		$parts = \wp_parse_url( $address );
		if ( 'https' !== ( $parts['scheme'] ?? '' ) || self::HOST !== ( $parts['host'] ?? '' ) ) {
			return null;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$temporary = \wp_tempnam( $name );
		$response  = \wp_safe_remote_get(
			$address,
			[
				'stream'              => true,
				'filename'            => $temporary,
				'redirection'         => 0,
				'timeout'             => 20,
				'limit_response_size' => self::LARGEST,
			]
		);
		// A whole file in the one format asked for, and nothing else.
		if ( \is_wp_error( $response ) || 200 !== \wp_remote_retrieve_response_code( $response )
			|| filesize( $temporary ) >= self::LARGEST
			|| 'wOF2' !== file_get_contents( $temporary, false, null, 0, 4 ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file just written.
		) {
			\wp_delete_file( $temporary );
			return null;
		}

		$folder = \wp_get_font_dir();
		$there  = static fn( array $uploads ): array => $folder + $uploads;
		$types  = static fn(): array => \WP_Font_Utils::get_allowed_font_mime_types();
		\add_filter( 'upload_dir', $there );
		// Last, as a network's own list of file types has no fonts.
		\add_filter( 'upload_mimes', $types, PHP_INT_MAX );
		try {
			// Taken by reference, so it has to be a variable.
			$file  = [
				'name'     => $name,
				'tmp_name' => $temporary,
			];
			$moved = \wp_handle_sideload(
				$file,
				[
					'test_form' => false,
					'mimes'     => \WP_Font_Utils::get_allowed_font_mime_types(),
				]
			);
		} finally {
			\remove_filter( 'upload_dir', $there );
			\remove_filter( 'upload_mimes', $types, PHP_INT_MAX );
		}
		if ( ! isset( $moved['file'], $moved['url'] ) ) {
			\wp_delete_file( $temporary );
			return null;
		}

		return $moved;
	}

	/**
	 * Switch a library font on, adding to the site's own list and touching nothing else.
	 *
	 * @param array<string, mixed> $font Name, slug, fontFamily and fontFace.
	 * @return bool
	 */
	private static function activate( array $font ): bool {
		$id     = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$stored = $id ? json_decode( (string) \get_post_field( 'post_content', $id, 'raw' ), true ) : null;
		// Styles that cannot be read would be written over with nothing.
		if ( ! is_array( $stored ) || empty( $stored['isGlobalStylesUserThemeJSON'] ) ) {
			return false;
		}

		$settings = (array) ( $stored['settings'] ?? [] );
		$custom   = $settings['typography']['fontFamilies']['custom'] ?? [];
		$at       = array_search( $font['slug'], array_column( $custom, 'slug' ), true );
		if ( false === $at ) {
			$custom[] = $font;
		} else {
			$custom[ $at ] = $font;
		}
		$settings['typography']['fontFamilies']['custom'] = array_values( $custom );

		// Only the settings are sent, so the styles and custom CSS stay as they are.
		$saved = self::rest( 'POST', "/wp/v2/global-styles/{$id}", [ 'settings' => $settings ] );
		\wp_clean_theme_json_cache();

		return null !== $saved;
	}

	/**
	 * Ask one of core's own routes, which checks the person's right and the values.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $params Parameters.
	 * @return array<string, mixed>|null The answer, or null when it was refused.
	 */
	private static function rest( string $method, string $route, array $params ): ?array {
		$request = new \WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = \rest_do_request( $request );

		return $response->is_error() ? null : (array) $response->get_data();
	}
}
