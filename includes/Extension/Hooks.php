<?php
/**
 * Names of the hooks that add-ons may rely on.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Extension;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hook name constants for the Extension API.
 *
 * Every hook listed here is part of the public contract in `manifest.json`. Removing
 * one or changing its arguments needs a new Api::VERSION_MAJOR.
 *
 * @since 2.4.0
 */
final class Hooks {

	/**
	 * Action fired once, after Plume has registered all its modules.
	 *
	 * Add-ons start here. Argument: `string $version`, the Plume version.
	 *
	 * @since 2.4.0
	 */
	public const LOADED = 'plume_loaded';
}
