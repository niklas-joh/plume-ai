<?php
/**
 * Contract test: Plume Pro uses only the free plugin's Extension API.
 *
 * @package Plume\Pro\Tests\Contract
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Contract;

use PHPUnit\Framework\TestCase;
use Plume\Pro\Core\Compat;

/**
 * Plume AI and Plume Pro update on separate schedules, so Pro may only touch what
 * Plume AI promises in `includes/Extension/manifest.json`.
 *
 * @since NEXT_VERSION
 */
class UsesOnlyManifestTest extends TestCase {

	/**
	 * Plume Pro's own PHP source files, keyed by path relative to plume-pro/.
	 *
	 * @return array<string, string>
	 */
	private static function sources(): array {
		$files = [ 'plume-pro.php' => (string) file_get_contents( PLUME_PRO_DIR . 'plume-pro.php' ) ];
		$iter  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( PLUME_PRO_DIR . 'includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iter as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[ substr( $file->getPathname(), strlen( PLUME_PRO_DIR ) ) ] = (string) file_get_contents( $file->getPathname() );
			}
		}
		ksort( $files );
		return $files;
	}

	/**
	 * The free plugin's manifest, or null when this copy predates it.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function manifest(): ?array {
		$file = PLUME_PRO_TESTS_FREE_DIR . '/includes/Extension/manifest.json';
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $data ) ? $data : null;
	}

	public function test_references_only_pro_and_extension_namespaces(): void {
		// Classes the manifest lists as contract classes (the background skill types) are part of the Extension API.
		$contract = [];
		foreach ( array_keys( self::manifest()['php']['contract_classes'] ?? [] ) as $class ) {
			$contract[] = substr( $class, strlen( 'Plume\\' ) );
		}

		foreach ( self::sources() as $path => $source ) {
			preg_match_all( '/\\\\?\bPlume\\\\([A-Za-z_\\\\]+)/', $source, $matches );
			foreach ( $matches[1] as $reference ) {
				if ( in_array( $reference, $contract, true ) ) {
					continue;
				}
				$this->assertMatchesRegularExpression(
					'/^(Pro|Extension)(\\\\|$)/',
					$reference,
					"{$path} references Plume\\{$reference}, which is not part of the Extension API."
				);
			}
		}
	}

	public function test_does_not_use_the_free_text_domain_or_script_data(): void {
		foreach ( self::sources() as $path => $source ) {
			$this->assertDoesNotMatchRegularExpression( "/,\\s*'plume'\\s*\\)/", $source, "{$path} uses the free 'plume' text domain." );
			$this->assertStringNotContainsString( 'plumeData', $source, "{$path} reads the free plugin's plumeData." );
		}
	}

	public function test_api_calls_hooks_and_capabilities_are_in_the_manifest(): void {
		$manifest = self::manifest();
		if ( null === $manifest ) {
			$this->markTestSkipped( 'This copy of Plume AI has no Extension API manifest.' );
		}

		foreach ( self::sources() as $path => $source ) {
			preg_match_all( '/\bApi::(?!class\b)([A-Za-z_]+)\s*(\()?/', $source, $calls, PREG_SET_ORDER );
			foreach ( $calls as $call ) {
				if ( isset( $call[2] ) && '(' === $call[2] ) {
					$this->assertArrayHasKey( $call[1], $manifest['php']['methods'], "{$path} calls Api::{$call[1]}(), which is not in the manifest." );
				} else {
					$this->assertContains( $call[1], $manifest['php']['constants'], "{$path} reads Api::{$call[1]}, which is not in the manifest." );
				}
			}
			preg_match_all( '/\bHooks::([A-Z_]+)/', $source, $hooks );
			foreach ( $hooks[1] as $hook ) {
				$this->assertArrayHasKey( $hook, $manifest['php']['hooks'], "{$path} uses Hooks::{$hook}, which is not in the manifest." );
			}
		}

		$hook_names = array_column( $manifest['php']['hooks'], 'name' );
		$this->assertContains( Compat::LOADED_HOOK, $hook_names );
		// An older Plume AI predates this hook and Pro works without it (the panel shows its "not active" card),
		// so the name is only checked against a Plume AI that offers the capability.
		if ( in_array( 'licence.account', $manifest['capabilities'], true ) ) {
			$this->assertContains( Compat::LICENCE_ACCOUNT_URL_HOOK, $hook_names );
		}
		foreach ( Compat::REQUIRED_CAPABILITIES as $capability ) {
			$this->assertContains( $capability, $manifest['capabilities'], "Pro needs '{$capability}', which Plume AI does not list." );
		}
		$this->assertSame( $manifest['api_major'], PLUME_PRO_REQUIRED_API_MAJOR );
	}
}
