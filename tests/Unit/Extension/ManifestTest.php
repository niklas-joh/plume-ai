<?php
/**
 * Contract test for the Extension API manifest.
 *
 * @package Plume\Tests\Unit\Extension
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Extension;

use PHPUnit\Framework\TestCase;
use Plume\Extension\Api;
use Plume\Extension\BackgroundText;
use Plume\Extension\Content;
use Plume\Extension\Hooks;
use Plume\Extension\Pages;
use Plume\Extension\ScheduledPosts;
use Plume\Extension\SectionCanvas;
use ReflectionClass;
use ReflectionMethod;

/**
 * Keeps `includes/Extension/manifest.json` and the code in step, and stops a release
 * from breaking add-ons built against the previous one.
 *
 * @since NEXT_VERSION
 */
class ManifestTest extends TestCase {

	private const MANIFEST = 'includes/Extension/manifest.json';

	/**
	 * Released entries that were withdrawn without a new API major. Add-ons ask supports() before they use
	 * what sat behind these capabilities, so they see them go.
	 */
	private const WITHDRAWN = [
		'capabilities'     => [ 'background.batch', 'background.drafting', 'background.skills' ],
		'hooks'            => [ 'BACKGROUND_SKILLS' ],
		'contract_classes' => [ 'Plume\\Runs\\StepHandler', 'Plume\\Runs\\StepResult', 'Plume\\Runs\\RunContext' ],
	];

	/**
	 * Decoded manifest from the working tree.
	 *
	 * @return array<string, mixed>
	 */
	private static function manifest(): array {
		$json = file_get_contents( dirname( __DIR__, 3 ) . '/' . self::MANIFEST );
		self::assertIsString( $json );
		$data = json_decode( $json, true );
		self::assertIsArray( $data, 'manifest.json is not valid JSON.' );
		return $data;
	}

	/**
	 * Signature of a public method in the manifest's format, for example
	 * `supports(string $capability): bool`.
	 *
	 * @param ReflectionMethod $method Method to describe.
	 * @return string
	 */
	public static function signature( ReflectionMethod $method ): string {
		$params = [];
		foreach ( $method->getParameters() as $param ) {
			$type     = $param->hasType() ? (string) $param->getType() . ' ' : '';
			$default  = '';
			if ( $param->isDefaultValueAvailable() ) {
				$value   = $param->getDefaultValue();
				$default = ' = ' . ( [] === $value ? '[]' : var_export( $value, true ) );
			}
			$params[] = $type . '$' . $param->getName() . $default;
		}
		$return = $method->hasReturnType() ? ': ' . (string) $method->getReturnType() : '';
		return $method->getName() . '(' . implode( ', ', $params ) . ')' . $return;
	}

	/**
	 * Public methods of Api, keyed by name, as manifest signatures.
	 *
	 * @return array<string, string>
	 */
	private static function code_methods(): array {
		$methods = [];
		foreach ( ( new ReflectionClass( Api::class ) )->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			$methods[ $method->getName() ] = self::signature( $method );
		}
		ksort( $methods );
		return $methods;
	}

	/**
	 * Public methods a contract class lists, in the manifest's format.
	 * A listed method that is missing or not public is left out, so the comparison fails.
	 *
	 * @param ReflectionClass $class   Class to describe.
	 * @param string[]        $listed  Method names the manifest lists.
	 * @return array<string, string>
	 */
	private static function contract_methods( ReflectionClass $class, array $listed ): array {
		$methods = [];
		foreach ( $listed as $name ) {
			if ( $class->hasMethod( $name ) && $class->getMethod( $name )->isPublic() ) {
				$methods[ $name ] = self::signature( $class->getMethod( $name ) );
			}
		}
		ksort( $methods );
		return $methods;
	}

	/**
	 * The manifest at the latest released `v*` tag, or null when there is none.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function released_manifest(): ?array {
		$root = escapeshellarg( dirname( __DIR__, 3 ) );
		$tag  = trim( (string) shell_exec( "git -C {$root} tag --list 'v*' --sort=-v:refname 2>/dev/null | head -n 1" ) );
		if ( '' === $tag || 1 !== preg_match( '/^v\d+\.\d+\.\d+$/', $tag ) ) {
			return null;
		}
		$json = shell_exec( "git -C {$root} show " . escapeshellarg( $tag . ':' . self::MANIFEST ) . ' 2>/dev/null' );
		if ( ! is_string( $json ) || '' === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		return is_array( $data ) ? $data : null;
	}

	public function test_api_major_and_capabilities_match_the_code(): void {
		$manifest = self::manifest();

		$this->assertSame( Api::VERSION_MAJOR, $manifest['api_major'] );

		$code = Api::CAPABILITIES;
		sort( $code );
		$listed = $manifest['capabilities'];
		sort( $listed );
		$this->assertSame( $listed, $code, 'Api::CAPABILITIES and manifest.json "capabilities" differ.' );

		foreach ( $listed as $capability ) {
			$this->assertTrue( Api::supports( $capability ), "Api::supports( '{$capability}' ) is false." );
		}
		$this->assertFalse( Api::supports( 'no.such.capability' ) );
	}

	public function test_public_methods_match_the_manifest(): void {
		$manifest = self::manifest();
		$listed   = $manifest['php']['methods'];
		ksort( $listed );

		$this->assertSame( Api::class, $manifest['php']['class'] );
		$this->assertSame( $listed, self::code_methods(), 'Api public methods and manifest.json "methods" differ.' );
	}

	public function test_public_constants_match_the_manifest(): void {
		$manifest = self::manifest();
		$code     = array_keys( ( new ReflectionClass( Api::class ) )->getConstants( \ReflectionClassConstant::IS_PUBLIC ) );
		sort( $code );
		$listed = $manifest['php']['constants'];
		sort( $listed );

		$this->assertSame( $listed, $code );
	}

	public function test_hooks_match_the_manifest(): void {
		$manifest = self::manifest();
		$code     = ( new ReflectionClass( Hooks::class ) )->getConstants();
		ksort( $code );
		$listed = array_map( static fn( array $hook ): string => $hook['name'], $manifest['php']['hooks'] );
		ksort( $listed );

		$this->assertSame( $listed, $code, 'Hooks constants and manifest.json "hooks" differ.' );
		foreach ( $manifest['php']['hooks'] as $constant => $hook ) {
			$this->assertContains( $hook['type'], [ 'action', 'filter' ], "Hook {$constant} needs a type." );
			$this->assertIsArray( $hook['args'], "Hook {$constant} needs its args listed." );
			$this->assertStringStartsWith( 'plume', $hook['name'] );
		}
	}

	/**
	 * The classes an add-on calls are listed with their public signatures, and the code must match.
	 */
	public function test_contract_classes_match_the_manifest(): void {
		$manifest = self::manifest();
		$this->assertContains( 'background.text', $manifest['capabilities'], 'BackgroundText is listed, so its capability must be too.' );
		$this->assertContains( 'posts.schedule', $manifest['capabilities'], 'ScheduledPosts is listed, so its capability must be too.' );
		$this->assertContains( 'pages.layouts', $manifest['capabilities'], 'SectionCanvas is listed, so its capability must be too.' );

		$this->assertContains( 'pages.make', $manifest['capabilities'], 'Pages is listed, so its capability must be too.' );
		$this->assertContains( 'content.words', $manifest['capabilities'], 'Content is listed, so its capability must be too.' );

		$classes = $manifest['php']['contract_classes'] ?? [];
		$this->assertEqualsCanonicalizing(
			[ BackgroundText::class, Content::class, Pages::class, ScheduledPosts::class, SectionCanvas::class ],
			array_keys( $classes ),
			'The contract classes changed. Change the capability list too.'
		);

		foreach ( $classes as $name => $entry ) {
			$this->assertTrue( class_exists( $name ) || interface_exists( $name ), "{$name} does not exist." );
			$reflection = new ReflectionClass( $name );
			$this->assertSame( $reflection->isInterface() ? 'interface' : 'class', $entry['kind'], "{$name} changed kind." );

			$methods = $entry['methods'];
			ksort( $methods );
			$public = array_map( static fn( ReflectionMethod $m ): string => $m->getName(), $reflection->getMethods( ReflectionMethod::IS_PUBLIC ) );
			$this->assertSame( $methods, self::contract_methods( $reflection, $public ), "{$name}: its public methods and manifest.json differ." );

			$constants = array_keys( $reflection->getConstants( \ReflectionClassConstant::IS_PUBLIC ) );
			$this->assertEqualsCanonicalizing( $entry['constants'], $constants, "{$name}: its public constants and manifest.json differ." );
		}
	}

	/**
	 * Within one API major, nothing released may be removed or changed, and anything
	 * added must come with a new capability so add-ons can test for it.
	 */
	public function test_nothing_released_was_removed_or_changed_without_a_major_bump(): void {
		$released = self::released_manifest();
		if ( null === $released ) {
			$this->markTestSkipped( 'No released manifest.json yet (or no v* tags in this checkout), so there is nothing to compare with.' );
		}
		$current = self::manifest();

		$this->assertGreaterThanOrEqual( $released['api_major'], $current['api_major'], 'The API major may not go down.' );
		if ( $current['api_major'] > $released['api_major'] ) {
			return; // A new major may break anything; add-ons check VERSION_MAJOR.
		}

		foreach ( array_diff( $released['capabilities'], self::WITHDRAWN['capabilities'] ) as $capability ) {
			$this->assertContains( $capability, $current['capabilities'], "Capability '{$capability}' was removed." );
		}
		foreach ( $released['php']['constants'] as $constant ) {
			$this->assertContains( $constant, $current['php']['constants'], "Constant {$constant} was removed." );
		}
		foreach ( $released['php']['methods'] as $name => $signature ) {
			$this->assertArrayHasKey( $name, $current['php']['methods'], "Method {$name}() was removed." );
			$this->assertSame( $signature, $current['php']['methods'][ $name ], "Method {$name}() changed its signature." );
		}
		foreach ( array_diff_key( $released['php']['hooks'], array_flip( self::WITHDRAWN['hooks'] ) ) as $constant => $hook ) {
			$this->assertArrayHasKey( $constant, $current['php']['hooks'], "Hook {$constant} was removed." );
			$this->assertSame( $hook, $current['php']['hooks'][ $constant ], "Hook {$constant} changed." );
		}

		$additions_to_existing = [];
		foreach ( array_diff_key( $released['php']['contract_classes'] ?? [], array_flip( self::WITHDRAWN['contract_classes'] ) ) as $name => $entry ) {
			$this->assertArrayHasKey( $name, $current['php']['contract_classes'] ?? [], "Contract class {$name} was removed." );
			$now = $current['php']['contract_classes'][ $name ];
			$this->assertSame( $entry['kind'], $now['kind'], "Contract class {$name} changed kind." );
			foreach ( $entry['constants'] as $constant ) {
				$this->assertContains( $constant, $now['constants'], "{$name}::{$constant} was removed." );
			}
			foreach ( $entry['methods'] as $method => $signature ) {
				$this->assertSame( $signature, $now['methods'][ $method ] ?? null, "{$name}::{$method}() was removed or changed its signature." );
			}
			foreach ( array_keys( array_diff_key( $now['methods'], $entry['methods'] ) ) as $method ) {
				$additions_to_existing[ "{$name}::{$method}" ] = true;
			}
			foreach ( array_diff( $now['constants'], $entry['constants'] ) as $constant ) {
				$additions_to_existing[ "{$name}::{$constant}" ] = true;
			}
		}

		$added = array_diff_key( $current['php']['methods'], $released['php']['methods'] )
			+ array_diff_key( $current['php']['hooks'], $released['php']['hooks'] )
			+ array_diff_key( $current['php']['contract_classes'] ?? [], $released['php']['contract_classes'] ?? [] )
			+ $additions_to_existing;
		if ( [] !== $added ) {
			$this->assertNotEmpty(
				array_diff( $current['capabilities'], $released['capabilities'] ),
				'New methods or hooks (' . implode( ', ', array_keys( $added ) ) . ') need a new capability.'
			);
		}
	}
}
