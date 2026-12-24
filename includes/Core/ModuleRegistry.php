<?php
/**
 * Registry that tracks enabled/disabled state for all AI modules.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registry that tracks enabled/disabled state for all AI modules.
 *
 * State is persisted in the `plume_modules` option and merged with
 * hard-coded defaults so new modules are on by default without a migration.
 *
 * @since 1.0.0
 */
class ModuleRegistry {

	private const OPTION_KEY = 'plume_modules';

	/**
	 * Marker option set once maybe_migrate_defaults() has run.
	 *
	 * @since 2.3.0
	 */
	public const DEFAULTS_MARKER = 'plume_modules_defaults_v2';

	/** Modules that are on by default (no user action required). */
	private const DEFAULTS = [
		'chat'   => true,
		'seo'    => true,
		'images' => true,
		'usage'  => true,
	];

	/**
	 * Current module state merged from defaults and the saved option.
	 *
	 * @var array<string, bool>
	 */
	private array $state;

	/**
	 * Load saved module state from the database.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Ignores saved switches for modules that no longer exist.
	 */
	public function __construct() {
		$saved       = get_option( self::OPTION_KEY, [] );
		$this->state = array_merge( self::DEFAULTS, is_array( $saved ) ? array_intersect_key( $saved, self::DEFAULTS ) : [] );
	}

	/**
	 * One-time migration for the SEO and Images defaults changing from off to on.
	 *
	 * Saving Settings stores every module as an explicit boolean, so sites that
	 * saved while SEO and Images were off by default hold `false` for both and
	 * would never see the new default. Both being false is taken to be that old
	 * default: the two keys are removed so they inherit the current default. If
	 * either is true the admin made a choice, and the option is left alone.
	 *
	 * The autoloaded marker makes this a single cached option read once it has run.
	 *
	 * It also stores an empty, autoloaded module option on a site that has never saved one. The
	 * registry reads it on every request, and an option that does not exist costs a query each
	 * time. Saved values are merged over the defaults, so an empty array changes nothing.
	 *
	 * @since 2.3.0
	 * @since 2.6.0 Stores the empty module option when there is none.
	 * @return void
	 */
	public static function maybe_migrate_defaults(): void {
		// Before the marker check: sites that migrated long ago may still have no module option.
		if ( false === get_option( self::OPTION_KEY, false ) ) {
			add_option( self::OPTION_KEY, [], '', true );
		}

		if ( get_option( self::DEFAULTS_MARKER, false ) ) {
			return;
		}

		$saved = get_option( self::OPTION_KEY, [] );
		if (
			is_array( $saved )
			&& array_key_exists( 'seo', $saved )
			&& array_key_exists( 'images', $saved )
			&& false === $saved['seo']
			&& false === $saved['images']
		) {
			unset( $saved['seo'], $saved['images'] );
			update_option( self::OPTION_KEY, $saved );
		}

		update_option( self::DEFAULTS_MARKER, true, true );
	}

	/**
	 * Check whether a module is currently enabled.
	 *
	 * @since 1.0.0
	 * @param string $module Module slug (e.g. 'chat', 'seo').
	 * @return bool
	 */
	public function is_enabled( string $module ): bool {
		return (bool) ( $this->state[ $module ] ?? false );
	}

	/**
	 * Return the full module state map.
	 *
	 * @since 1.0.0
	 * @return array<string, bool>
	 */
	public function get_all(): array {
		return $this->state;
	}

	/**
	 * Enable or disable a module and persist the new state.
	 *
	 * @since 1.0.0
	 * @param string $module  Module slug.
	 * @param bool   $enabled Whether the module should be enabled.
	 * @return void
	 */
	public function set( string $module, bool $enabled ): void {
		$this->state[ $module ] = $enabled;
		update_option( self::OPTION_KEY, $this->state );
	}
}
