<?php
declare( strict_types=1 );

namespace Plume\Tests\Helpers;

/**
 * Factory for the minimal $wpdb stub shared across the test suite.
 *
 * This stub satisfies UsageTracker::log_usage() without requiring a real database
 * connection. Individual tests that need specific $wpdb behaviour use Mockery instead.
 *
 * @since 1.4.1
 */
final class WpdbStubFactory {

	/**
	 * Creates a minimal $wpdb stub that satisfies log_usage() without crashing.
	 *
	 * @since 1.4.1
	 * @return object
	 */
	public static function create(): object {
		return new class() {
			public string $usermeta      = 'wp_usermeta';
			public string $prefix        = 'wp_';
			public int    $rows_affected = 1;
			public function prepare( string $sql, ...$args ): string { return $sql; }
			public function query( string $sql ): int { return 1; }
			public function get_var( string $sql ): ?string { return null; }
			public function get_charset_collate(): string { return ''; }
		};
	}

	/**
	 * The same stub, recording the credits of each write to the usage mirror.
	 *
	 * @since NEXT_VERSION
	 * @param int[] $logged Filled by reference, one entry per write.
	 * @return object
	 */
	public static function recording_credits( array &$logged ): object {
		return new class( $logged ) {
			public string $usermeta      = 'wp_usermeta';
			public string $prefix        = 'wp_';
			public int    $rows_affected = 1;
			private array $logged;
			public function __construct( array &$logged ) {
				$this->logged = &$logged;
			}
			public function prepare( string $sql, ...$args ): string {
				if ( str_contains( $sql, 'meta_value = meta_value +' ) ) {
					$this->logged[] = $args[0];
				}
				return $sql;
			}
			public function query( string $sql ): int { return 1; }
			public function get_var( string $sql ): ?string { return null; }
		};
	}
}
