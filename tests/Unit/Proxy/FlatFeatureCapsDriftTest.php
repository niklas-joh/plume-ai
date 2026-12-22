<?php
/**
 * Keeps the Worker's reply limits for the fixed price features at or above what the plugin asks for.
 *
 * @package Plume\Tests\Unit\Proxy
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Proxy;

use PHPUnit\Framework\TestCase;

/**
 * The Worker cuts `max_tokens` down to its limit per feature. A plugin prompt that asked for more would
 * get a shortened reply with no error, so this fails first: raise the Worker's limit and deploy it.
 *
 * @since NEXT_VERSION
 */
class FlatFeatureCapsDriftTest extends TestCase {

	/**
	 * A source file of the repository.
	 *
	 * @param string $path Path from the repository root.
	 * @return string
	 */
	private static function source( string $path ): string {
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/' . $path );
	}

	/**
	 * The Worker's `maxTokens` for a feature.
	 *
	 * @param string $feature Feature name.
	 * @return int
	 */
	private static function worker_limit( string $feature ): int {
		// Matches e.g. `seo: { maxTokens: 1_000 }` and relies on the feature object being on one line.
		preg_match(
			"/{$feature}:\s*\{[^}]*maxTokens:\s*([0-9_]+)/",
			self::source( 'plume-proxy/src/flatFeatures.ts' ),
			$found
		);

		return (int) str_replace( '_', '', $found[1] ?? '' );
	}

	/**
	 * Every `max_tokens` a module asks for, as numbers or constants.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function features(): array {
		return [
			'seo'       => [ 'seo', 'includes/Modules/Seo/SeoModule.php' ],
			'images'    => [ 'images', 'includes/Modules/Images/ImagesModule.php' ],
			'generator' => [ 'generator', 'includes/Modules/Generator/GeneratorModule.php' ],
		];
	}

	/**
	 * @dataProvider features
	 * @param string $feature Feature name.
	 * @param string $module  Module that builds its requests.
	 */
	public function test_the_worker_allows_what_the_plugin_asks_for( string $feature, string $module ): void {
		$source = self::source( $module );
		// Matches e.g. `max_tokens: self::MAX_TOKENS` or `max_tokens: 1000` and relies on named-argument syntax.
		preg_match_all( '/max_tokens:\s*(?:self::)?([A-Z_]+|[0-9]+)/', $source, $asked );
		$this->assertNotEmpty( $asked[1], "No max_tokens found in {$module}, so this would pass for the wrong reason." );

		foreach ( $asked[1] as $value ) {
			if ( ! is_numeric( $value ) ) {
				preg_match( "/const {$value}\s*=\s*([0-9]+)/", $source, $constant );
				$this->assertNotEmpty( $constant, "The constant {$value} was not found in {$module}." );
				$value = $constant[1];
			}
			$this->assertLessThanOrEqual( self::worker_limit( $feature ), (int) $value );
		}
	}
}
