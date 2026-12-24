<?php
/**
 * Enqueues the built script and stylesheet of one Plume bundle.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads `assets/{bundle}/` under the handle `plume-{bundle}`.
 *
 * Each screen has a bundle of its own, so it downloads only its own code.
 * The `admin` bundle is the chat screen.
 *
 * `$bundle` is always a literal in the calling code. It builds a `require` path,
 * so never pass request data to it.
 *
 * @since NEXT_VERSION
 */
final class ScreenAssets {

	/**
	 * Enqueue a bundle's script in the footer, with its translations.
	 *
	 * @since NEXT_VERSION
	 * @param string   $bundle Bundle folder name, for example "settings".
	 * @param string[] $deps   Dependencies the screen needs beyond the built ones.
	 * @return void
	 */
	public static function enqueue_script( string $bundle, array $deps = [] ): void {
		$asset  = self::asset( $bundle );
		$handle = 'plume-' . $bundle;

		// The built asset file lists these already; they matter without a build.
		$deps = array_merge( $asset['dependencies'], [ 'wp-element', 'wp-i18n', 'wp-api-fetch' ], $deps );

		wp_enqueue_script(
			$handle,
			PLUME_URL . 'assets/' . $bundle . '/index.js',
			array_values( array_unique( $deps ) ),
			$asset['version'],
			true
		);

		wp_set_script_translations( $handle, 'plume', PLUME_DIR . 'languages' );
	}

	/**
	 * Enqueue a bundle's stylesheet.
	 *
	 * @since NEXT_VERSION
	 * @param string   $bundle Bundle folder name.
	 * @param string[] $deps   Stylesheets to load first.
	 * @return void
	 */
	public static function enqueue_style( string $bundle, array $deps = [] ): void {
		wp_enqueue_style(
			'plume-' . $bundle,
			PLUME_URL . 'assets/' . $bundle . '/index.css',
			$deps,
			self::asset( $bundle )['version']
		);
		// The build writes index-rtl.css beside it, for right to left languages.
		wp_style_add_data( 'plume-' . $bundle, 'rtl', 'replace' );
	}

	/**
	 * Dependencies and version from the build, or a fallback when there is none.
	 *
	 * @param string $bundle Bundle folder name.
	 * @return array{dependencies: string[], version: string}
	 */
	private static function asset( string $bundle ): array {
		$file = PLUME_DIR . 'assets/' . $bundle . '/index.asset.php';

		// `require`, not `require_once`: it is read for the script and again for the style.
		return file_exists( $file )
			? require $file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];
	}
}
