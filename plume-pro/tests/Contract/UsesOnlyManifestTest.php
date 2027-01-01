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
	 * The classes of the Extension API besides Api and Hooks, with the capability each arrived with.
	 *
	 * @var array<string,string>
	 */
	private const CONTRACT_CLASSES = [
		'BackgroundText' => 'background.text',
		'Content'        => 'content.words',
		'Pages'          => 'pages.make',
		'ScheduledPosts' => 'posts.schedule',
		'SectionCanvas'  => 'pages.layouts',
	];

	/**
	 * Where Pro localises the data its own bundles read, under the name they expect.
	 *
	 * @var string[]
	 */
	private const OWN_SCREENS = [ 'includes/Admin/ScreenBundle.php' ];

	public function test_references_only_pro_and_extension_namespaces(): void {
		foreach ( self::sources() as $path => $source ) {
			preg_match_all( '/\\\\?\bPlume\\\\([A-Za-z_\\\\]+)/', $source, $matches );
			foreach ( $matches[1] as $reference ) {
				$this->assertMatchesRegularExpression( '/^(Pro|Extension)(\\\\|$)/', $reference, "{$path} references Plume\\{$reference}, which is not part of the Extension API." );
			}
		}
	}

	public function test_contract_class_methods_and_constants_used_are_in_the_manifest(): void {
		$manifest = self::manifest();
		$later    = [
			'uses_allowance' => 'background.allowance',
			'create_draft'   => 'posts.draft',
		];

		foreach ( self::CONTRACT_CLASSES as $name => $capability ) {
			// An older Plume AI without pages is no reason to leave the other classes unchecked.
			if ( 'pages.make' === $capability && null !== $manifest && ! in_array( $capability, $manifest['capabilities'], true ) ) {
				continue;
			}
			if ( null === $manifest || ! in_array( $capability, $manifest['capabilities'], true ) ) {
				// An older Plume AI, and Pro asks for the capability before it uses the class.
				continue;
			}
			$listed = $manifest['php']['contract_classes'][ 'Plume\\Extension\\' . $name ];
			foreach ( self::sources() as $path => $source ) {
				preg_match_all( '/\b' . $name . '::(?!class\b)([A-Za-z_]+)\s*(\()?/', $source, $uses, PREG_SET_ORDER );
				foreach ( $uses as $use ) {
					// Arrived with a later capability, and Pro asks for that before each use.
					if ( isset( $later[ $use[1] ] ) && ! in_array( $later[ $use[1] ], $manifest['capabilities'], true ) ) {
						continue;
					}
					$allowed = '(' === ( $use[2] ?? '' ) ? array_keys( $listed['methods'] ) : $listed['constants'];
					$this->assertContains( $use[1], $allowed, "{$path} uses {$name}::{$use[1]}, which is not in the manifest." );
				}
			}
		}
	}

	/**
	 * Pro holds the canvas as a parameter rather than calling it by the class name.
	 */
	public function test_canvas_methods_used_are_in_the_manifest(): void {
		$manifest = self::manifest();
		if ( null === $manifest || ! in_array( 'pages.layouts', $manifest['capabilities'], true ) ) {
			$this->markTestSkipped( 'This copy of Plume AI predates page layouts.' );
		}
		$listed = array_keys( $manifest['php']['contract_classes']['Plume\\Extension\\SectionCanvas']['methods'] );

		preg_match_all( '/\$c(?:anvas)?->([a-z_]+)\(/', self::sources()['includes/Pages/Layouts.php'], $uses );
		$this->assertNotEmpty( $uses[1] );
		foreach ( array_unique( $uses[1] ) as $method ) {
			$this->assertContains( $method, $listed, "Layouts uses SectionCanvas::{$method}(), which is not in the manifest." );
		}
	}

	public function test_the_capabilities_of_the_background_features_are_listed_and_never_required_to_start(): void {
		$manifest = self::manifest();
		if ( null === $manifest || ! in_array( 'background.text', $manifest['capabilities'], true ) ) {
			$this->markTestSkipped( 'This copy of Plume AI predates the background capabilities.' );
		}

		foreach ( array_merge( \Plume\Pro\Skills\Skills::PLAN_MY_WEEK_CAPABILITIES, \Plume\Pro\Runs\Setup::REQUIRED_CAPABILITIES ) as $capability ) {
			// Dated drafts came later, and Plan my week stays off without them.
			if ( 'posts.draft' !== $capability ) {
				$this->assertContains( $capability, $manifest['capabilities'] );
			}
			// Never a reason to refuse to start the rest of Plume Pro.
			$this->assertNotContains( $capability, Compat::REQUIRED_CAPABILITIES );
		}
	}

	public function test_does_not_use_the_free_text_domain_or_script_data(): void {
		foreach ( self::sources() as $path => $source ) {
			$this->assertDoesNotMatchRegularExpression( "/,\\s*'plume'\\s*\\)/", $source, "{$path} uses the free 'plume' text domain." );
			if ( ! in_array( $path, self::OWN_SCREENS, true ) ) {
				$this->assertStringNotContainsString( 'plumeData', $source, "{$path} reads the free plugin's plumeData." );
			}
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
			'HOME_LINKS'         => 'home.links',
			'PAGE_LAYOUT'        => 'pages.layouts',
			'PAGE_LAYOUT_CHOICE' => 'pages.layouts',
			'can_request_web'    => 'web.request',
			'web_request'        => 'web.request',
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
