<?php
/**
 * Stand-ins for the WordPress Abilities API (WordPress 6.9) in unit tests.
 *
 * Unit tests run without WordPress, so `wp_get_abilities()` returns Plume's own abilities
 * built from the same arguments ToolAbilities hands to `wp_register_ability()`. What core
 * does around an ability (input and output validation, the permission check) is not
 * imitated here; the integration tests in tests/Integration/Tools run it on real WordPress.
 *
 * @package Plume\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( '__' ) ) {
	/**
	 * Translation stand-in: the ability labels are translated when they are built.
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 * @return string The text unchanged.
	 */
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! class_exists( 'WP_Ability' ) ) {
	/**
	 * Minimal ability: stores the registration arguments and runs the execute callback.
	 */
	class WP_Ability {

		/**
		 * Build an ability from `wp_register_ability()` arguments.
		 *
		 * @param string               $name Ability name.
		 * @param array<string, mixed> $args Registration arguments.
		 */
		public function __construct( private string $name, private array $args ) {}

		public function get_name(): string {
			return $this->name;
		}

		public function get_label(): string {
			return $this->args['label'];
		}

		public function get_description(): string {
			return $this->args['description'];
		}

		public function get_category(): string {
			return $this->args['category'];
		}

		public function get_input_schema(): array {
			return $this->args['input_schema'] ?? [];
		}

		public function get_output_schema(): array {
			return $this->args['output_schema'] ?? [];
		}

		public function get_meta(): array {
			return $this->args['meta'] ?? [];
		}

		public function get_meta_item( string $key, $default_value = null ) {
			return $this->get_meta()[ $key ] ?? $default_value;
		}

		public function check_permissions( $input = null ) {
			return ( $this->args['permission_callback'] )( $input );
		}

		public function execute( $input = null ) {
			return ( $this->args['execute_callback'] )( $input );
		}
	}
}

if ( ! function_exists( 'wp_get_abilities' ) ) {
	/**
	 * Every ability Plume registers, as WP_Ability stand-ins.
	 *
	 * @return WP_Ability[]
	 */
	function wp_get_abilities(): array {
		$abilities = [];
		foreach ( \Plume\Tools\ToolAbilities::registrations() as $name => $args ) {
			$abilities[ $name ] = new WP_Ability( $name, $args );
		}
		return $abilities;
	}
}

if ( ! function_exists( 'wp_get_ability' ) ) {
	/**
	 * One ability by name.
	 *
	 * @param string $name Ability name.
	 * @return WP_Ability|null
	 */
	function wp_get_ability( string $name ): ?WP_Ability {
		return wp_get_abilities()[ $name ] ?? null;
	}
}
