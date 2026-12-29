<?php
/**
 * Loads the built script and style of a Plume Pro screen.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueues the script and style a screen has built under `assets/build/`.
 *
 * @since NEXT_VERSION
 */
final class ScreenBundle {

	/**
	 * Enqueue a screen's script, its translations and data, and its style.
	 *
	 * @since NEXT_VERSION
	 * @param string               $handle       Handle of both the script and the style.
	 * @param string               $folder       Folder under `assets/build/`, a literal in the code and never request data.
	 * @param array<string, mixed> $data         What the script reads as `plumeData`, empty for none.
	 * @param string[]             $dependencies Script dependencies besides the ones the build lists.
	 * @return void
	 */
	public static function enqueue( string $handle, string $folder, array $data = [], array $dependencies = [] ): void {
		$path       = 'assets/build/' . $folder . '/index';
		$asset_file = PLUME_PRO_DIR . $path . '.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_PRO_VERSION,
			];

		\wp_enqueue_script( $handle, \plugins_url( $path . '.js', PLUME_PRO_FILE ), array_merge( $asset['dependencies'], $dependencies ), $asset['version'], true );
		\wp_set_script_translations( $handle, 'plume-pro', PLUME_PRO_DIR . 'languages' );
		if ( [] !== $data ) {
			\wp_localize_script( $handle, 'plumeData', $data );
		}

		// wp-components: the screens render core Buttons and Notices.
		\wp_enqueue_style( $handle, \plugins_url( $path . '.css', PLUME_PRO_FILE ), [ 'wp-components' ], $asset['version'] );
		\wp_style_add_data( $handle, 'rtl', 'replace' );
	}
}
