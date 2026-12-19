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

	/**
	 * RunContext methods that exist only with the `background.batch` capability.
	 *
	 * @var string[]
	 */
	private const BATCH_METHODS = [ 'submit_ideas', 'collect_ideas', 'submit_draft', 'collect_draft' ];

	public function test_references_only_pro_extension_and_manifest_contract_namespaces(): void {
		$manifest = self::manifest();
		$contract = is_array( $manifest['php']['contract_classes'] ?? null ) ? array_keys( $manifest['php']['contract_classes'] ) : null;
		$predates = false;

		foreach ( self::sources() as $path => $source ) {
			preg_match_all( '/\\\\?\bPlume\\\\([A-Za-z_\\\\]+)/', $source, $matches );
			foreach ( $matches[1] as $reference ) {
				if ( 1 === preg_match( '/^(Pro|Extension)(\\\\|$)/', $reference ) ) {
					continue;
				}
				// The classes a skill implements or is handed are part of the Extension API too, but only
				// when the manifest lists them. A copy of Plume AI that predates the list is skipped.
				if ( null === $contract && str_starts_with( $reference, 'Runs\\' ) ) {
					$predates = true;
					continue;
				}
				$this->assertContains(
					'Plume\\' . $reference,
					$contract ?? [],
					"{$path} references Plume\\{$reference}, which is not part of the Extension API."
				);
			}
		}

		if ( $predates ) {
			$this->markTestSkipped( 'This copy of Plume AI does not list contract classes in its manifest.' );
		}
	}

	public function test_contract_class_methods_and_constants_used_are_in_the_manifest(): void {
		$manifest = self::manifest();
		$contract = $manifest['php']['contract_classes'] ?? null;
		if ( ! is_array( $contract ) ) {
			$this->markTestSkipped( 'This copy of Plume AI does not list contract classes in its manifest.' );
		}

		// Plan my week uses the batch methods only when `Api::supports( 'background.batch' )`. A copy of Plume AI
		// without that capability does not list them, and the skill never calls them there.
		$has_batch = in_array( 'background.batch', $manifest['capabilities'] ?? [], true );

		foreach ( self::sources() as $path => $source ) {
			// Static calls and constants on the contract classes, such as StepResult::done().
			preg_match_all( '/\bStepResult::(?!class\b)([A-Za-z_]+)\s*(\()?/', $source, $uses, PREG_SET_ORDER );
			foreach ( $uses as $use ) {
				if ( 'wait' === $use[1] && ! $has_batch ) {
					continue;
				}
				$list = '(' === ( $use[2] ?? '' ) ? array_keys( $contract['Plume\\Runs\\StepResult']['methods'] ) : $contract['Plume\\Runs\\StepResult']['constants'];
				$this->assertContains( $use[1], $list, "{$path} uses StepResult::{$use[1]}, which is not in the manifest." );
			}
			// Methods called on the RunContext a step is handed.
			preg_match_all( '/\$context->([a-z_]+)\s*\(/', $source, $calls );
			foreach ( $calls[1] as $method ) {
				if ( in_array( $method, self::BATCH_METHODS, true ) && ! $has_batch ) {
					continue;
				}
				$this->assertArrayHasKey( $method, $contract['Plume\\Runs\\RunContext']['methods'], "{$path} calls RunContext::{$method}(), which is not in the manifest." );
			}
		}
	}

	public function test_plan_my_week_capabilities_are_in_the_manifest(): void {
		$manifest = self::manifest();
		if ( null === $manifest || ! in_array( 'background.drafting', $manifest['capabilities'], true ) ) {
			$this->markTestSkipped( 'This copy of Plume AI predates the background capabilities.' );
		}

		foreach ( \Plume\Pro\Skills\Skills::PLAN_MY_WEEK_CAPABILITIES as $capability ) {
			$this->assertContains( $capability, $manifest['capabilities'] );
		}
		// The skill must never be made a reason to refuse to start the rest of Plume Pro.
		$this->assertNotContains( 'background.drafting', Compat::REQUIRED_CAPABILITIES );
		$this->assertNotContains( 'background.skills', Compat::REQUIRED_CAPABILITIES );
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

		// Symbols that arrived with a later capability. An older copy of Plume AI (the "Pro against released free"
		// job) does not list them, and Pro only uses them when that capability is offered.
		$later = [
			'start_background_run' => 'background.skills',
			'BACKGROUND_SKILLS'    => 'background.skills',
		];
		$has   = static fn( string $symbol ): bool => ! isset( $later[ $symbol ] ) || in_array( $later[ $symbol ], $manifest['capabilities'], true );

		foreach ( self::sources() as $path => $source ) {
			preg_match_all( '/\bApi::(?!class\b)([A-Za-z_]+)\s*(\()?/', $source, $calls, PREG_SET_ORDER );
			foreach ( $calls as $call ) {
				if ( ! $has( $call[1] ) ) {
					continue;
				}
				if ( isset( $call[2] ) && '(' === $call[2] ) {
					$this->assertArrayHasKey( $call[1], $manifest['php']['methods'], "{$path} calls Api::{$call[1]}(), which is not in the manifest." );
				} else {
					$this->assertContains( $call[1], $manifest['php']['constants'], "{$path} reads Api::{$call[1]}, which is not in the manifest." );
				}
			}
			preg_match_all( '/\bHooks::([A-Z_]+)/', $source, $hooks );
			foreach ( $hooks[1] as $hook ) {
				if ( ! $has( $hook ) ) {
					continue;
				}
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
