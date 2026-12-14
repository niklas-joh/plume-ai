<?php
/**
 * Admin page rendering the AI post-generator wizard.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Modules\Generator\GeneratorModule;

/**
 * Renders the Plume post-generator admin page.
 *
 * Outputs a React mount point and enqueues the generator bundle.
 */
class GeneratorPage {

	/**
	 * Output the page markup and enqueue all required assets.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function render(): void {
		self::enqueue_assets();
		echo '<div id="plume-generator" class="plume-page"></div>';
	}

	/**
	 * Enqueue the generator script and stylesheet, and localise runtime data.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function enqueue_assets(): void {
		$asset_file = PLUME_DIR . 'assets/generator/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		\wp_enqueue_script(
			'plume-generator',
			PLUME_URL . 'assets/generator/index.js',
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-api-fetch', 'wp-i18n' ] ),
			$asset['version'],
			true
		);

		\wp_set_script_translations( 'plume-generator', 'plume', PLUME_DIR . 'languages' );

		// Printed after GeneratorModule::enqueue_assets()'s localisation and wins, so it carries the same data.
		\wp_localize_script( 'plume-generator', 'plumeData', GeneratorModule::script_data() );

		\wp_enqueue_style(
			'plume-generator',
			PLUME_URL . 'assets/generator/index.css',
			[],
			$asset['version']
		);
	}
}
