<?php
/**
 * Tests: what Plume reports about providers WordPress's Connectors screen has set up.
 *
 * @package Plume\Tests\Unit\Providers\WordPressAi
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers\WordPressAi;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ProviderFactory;
use Plume\Providers\WordPressAi\Connectors;
use Plume\Settings\ProviderSettings;

/**
 * `ProviderFactory::ai_client_present()` and the class's own `probe()` and
 * `connector_auth()` are the seams, so no global function or SDK class is defined and
 * nothing leaks into a later test. The SDK call itself was checked against the real 7.0
 * source before merge (output on the pull request).
 *
 * @since NEXT_VERSION
 */
class ConnectorsTest extends TestCase {

	/**
	 * Every option name asked of get_option(), in order.
	 *
	 * @var string[]
	 */
	private array $reads = [];

	/**
	 * Options the test has stored, and every update_option() call.
	 *
	 * @var array<string,mixed>
	 */
	private array $store = [];

	/**
	 * Every update_option() call as [ name, autoload ].
	 *
	 * @var array<int,array{0:string,1:mixed}>
	 */
	private array $writes = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->reads  = [];
		$this->store  = [];
		$this->writes = [];

		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				$this->reads[] = $key;
				return $this->store[ $key ] ?? $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $key, $value, $autoload = null ) {
				$this->writes[]      = [ $key, $autoload ];
				$this->store[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build the class with a factory that says whether the AI Client is there.
	 *
	 * @param bool                           $present Whether the site has the AI Client.
	 * @param array<string,bool>             $answers Registry answer per connector id.
	 * @param array<string,array<mixed>>     $auth    `authentication` array per connector id.
	 * @return Connectors
	 */
	private function connectors( bool $present, array $answers = [], array $auth = [] ): Connectors {
		$factory = new class( new ProviderSettings(), $present ) extends ProviderFactory {
			public function __construct( ProviderSettings $settings, private readonly bool $present ) {
				parent::__construct( $settings );
			}

			public function ai_client_present(): bool {
				return $this->present;
			}
		};

		return new class( $factory, $answers, $auth ) extends Connectors {
			/** @var int How many times the registry was asked. */
			public int $probes = 0;

			/**
			 * @param ProviderFactory $factory Factory.
			 * @param array<string,bool> $answers Registry answers.
			 * @param array<string,array<mixed>> $auth Authentication arrays.
			 */
			public function __construct( ProviderFactory $factory, private array $answers, private array $auth ) {
				parent::__construct( $factory );
			}

			protected function probe( string $connector_id ): bool {
				++$this->probes;
				return $this->answers[ $connector_id ] ?? false;
			}

			protected function connector_auth( string $connector_id ): array {
				return $this->auth[ $connector_id ] ?? [];
			}
		};
	}

	/**
	 * Google and OpenAI always have their own choice, so only the other AIs that make
	 * pictures are listed, by the name each one gives itself.
	 */
	public function test_other_connected_image_ais_are_listed_by_name(): void {
		Functions\when( 'sanitize_text_field' )->alias( static fn( $value ) => strip_tags( $value ) );
		$factory = new class( new ProviderSettings() ) extends ProviderFactory {
			public function ai_client_present(): bool {
				return true;
			}
			public function connector_can_picture( string $connector_id ): bool {
				return 'mistral' !== $connector_id;
			}
		};
		$connectors = new class( $factory ) extends Connectors {
			protected function connectors(): array {
				$ai = static fn( string $name ) => [
					'name'           => $name,
					'type'           => 'ai_provider',
					'authentication' => [ 'method' => 'none' ],
				];
				return [
					'google'     => $ai( 'Google' ),
					'openrouter' => $ai( 'Open<b>Router</b>' ),
					'mistral'    => $ai( 'Mistral' ),
					'unnamed'    => $ai( '' ),
				];
			}
			protected function registered( string $connector_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Mirrors the signature it overrides.
				return true;
			}
			protected function probe( string $connector_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Mirrors the signature it overrides.
				return false;
			}
			protected function connector_auth( string $connector_id ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Mirrors the signature it overrides.
				return [];
			}
		};

		$this->assertSame(
			[
				[
					'value' => 'wp:openrouter',
					'label' => 'OpenRouter',
				],
				[
					'value' => 'wp:unnamed',
					'label' => 'unnamed',
				],
			],
			$connectors->data()['image_ais']
		);
	}

	public function test_no_provider_is_asked_while_the_site_waits_for_a_choice(): void {
		$this->store['plume_own_writer'] = 1;
		$connectors                      = $this->connectors( true, [ 'openai' => true ] );

		$this->assertFalse( $connectors->data()['present'] );
		$this->assertSame( 0, $connectors->probes );
	}

	/**
	 * WordPress 6.9 has no AI Client: nothing is on offer, and nothing is asked or kept.
	 */
	public function test_without_the_ai_client_nothing_is_reported_or_asked(): void {
		$connectors = $this->connectors( false, [ 'openai' => true ] );

		$data = $connectors->data();

		$this->assertSame(
			[
				'present'   => false,
				'url'       => '',
				'providers' => [],
				'image_ais' => [],
			],
			$data
		);
		$this->assertSame( 0, $connectors->probes );
		$this->assertNotContains( Connectors::CACHE_OPTION, $this->reads );
		$this->assertSame( [], $this->writes );
	}

	/**
	 * Defining PLUME_FORCE_LOCAL_KEY_STORAGE short-circuits Connectors entirely, even when
	 * the AI Client is present.
	 *
	 * Separate process, because a constant cannot be undefined.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_with_force_local_key_storage_nothing_is_reported_or_asked(): void {
		define( 'PLUME_FORCE_LOCAL_KEY_STORAGE', true );

		$connectors = $this->connectors( true, [ 'openai' => true ] );

		$data = $connectors->data();

		$this->assertSame(
			[
				'present'   => false,
				'url'       => '',
				'providers' => [],
				'image_ais' => [],
			],
			$data
		);
		$this->assertSame( 0, $connectors->probes );
	}

	/**
	 * Each provider is reported with the registry's answer, and the source only when connected.
	 */
	public function test_reports_each_provider_from_the_registry(): void {
		$data = $this->connectors( true, [ 'openai' => true ] )->data();

		$this->assertTrue( $data['present'] );
		$this->assertSame( 'https://example.test/wp-admin/options-connectors.php', $data['url'] );
		$this->assertSame(
			[
				'claude' => [
					'connected' => false,
					'source'    => '',
				],
				'openai' => [
					'connected' => true,
					'source'    => 'connectors',
				],
				'gemini' => [
					'connected' => false,
					'source'    => '',
				],
			],
			$data['providers']
		);
	}

	/**
	 * Someone who cannot open the Connectors screen is not handed its address.
	 */
	public function test_no_url_without_the_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$data = $this->connectors( true )->data();

		$this->assertTrue( $data['present'] );
		$this->assertSame( '', $data['url'] );
	}

	/**
	 * The answers are kept for a minute, as booleans and a time, without autoload.
	 */
	public function test_answers_are_kept_without_autoload_and_not_asked_twice(): void {
		$connectors = $this->connectors( true, [ 'google' => true ] );

		$connectors->data();
		$connectors->data();

		$this->assertSame( 3, $connectors->probes );
		$this->assertCount( 1, $this->writes );
		$this->assertSame( [ Connectors::CACHE_OPTION, false ], $this->writes[0] );

		$stored = $this->store[ Connectors::CACHE_OPTION ];
		$this->assertSame( [ 'at', 'ok' ], array_keys( $stored ) );
		$this->assertIsInt( $stored['at'] );
		$this->assertSame(
			[
				'claude' => false,
				'openai' => false,
				'gemini' => true,
			],
			$stored['ok']
		);
	}

	/**
	 * A "not connected" answer is kept like any other, so a broken provider is not asked
	 * again on every load.
	 */
	public function test_a_negative_answer_is_kept_too(): void {
		$connectors = $this->connectors( true, [] );

		$connectors->data();
		$connectors->data();

		$this->assertSame( 3, $connectors->probes );
	}

	/**
	 * An answer older than a minute, or dated in the future, is asked again.
	 *
	 * @dataProvider provide_untrusted_ages
	 * @param int $offset Seconds to add to now for the stored time.
	 */
	public function test_a_stale_or_future_answer_is_asked_again( int $offset ): void {
		$this->store[ Connectors::CACHE_OPTION ] = [
			'at' => time() + $offset,
			'ok' => [
				'claude' => true,
				'openai' => true,
				'gemini' => true,
			],
		];
		$connectors                              = $this->connectors( true, [] );

		$data = $connectors->data();

		$this->assertSame( 3, $connectors->probes );
		$this->assertFalse( $data['providers']['claude']['connected'] );
	}

	/**
	 * @return array<string,array{0:int}>
	 */
	public static function provide_untrusted_ages(): array {
		return [
			'a minute and a second old' => [ -61 ],
			'much older'                => [ -86400 ],
			'dated in the future'       => [ 500 ],
		];
	}

	/**
	 * A stored value that is not exactly what this class writes is ignored, never trusted.
	 *
	 * @dataProvider provide_malformed_caches
	 * @param mixed $bad What the option holds.
	 */
	public function test_a_malformed_cache_is_ignored( $bad ): void {
		$this->store[ Connectors::CACHE_OPTION ] = $bad;
		$connectors                              = $this->connectors( true, [ 'openai' => true ] );

		$data = $connectors->data();

		$this->assertSame( 3, $connectors->probes );
		$this->assertFalse( $data['providers']['claude']['connected'] );
		$this->assertTrue( $data['providers']['openai']['connected'] );
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public static function provide_malformed_caches(): array {
		$ok = [
			'claude' => true,
			'openai' => true,
			'gemini' => true,
		];

		return [
			'a string'           => [ 'junk' ],
			'no ok list'         => [ [ 'at' => time() ] ],
			'ok is a string'     => [
				[
					'at' => time(),
					'ok' => 'yes',
				],
			],
			'a non-bool answer'  => [
				[
					'at' => time(),
					'ok' => [
						'claude' => 1,
						'openai' => true,
						'gemini' => false,
					],
				],
			],
			'a missing provider' => [
				[
					'at' => time(),
					'ok' => [
						'claude' => true,
						'openai' => true,
					],
				],
			],
			'a string time'      => [
				[
					'at' => (string) time(),
					'ok' => $ok,
				],
			],
		];
	}

	/**
	 * Core's order: an environment variable, then a constant, then the rest.
	 */
	public function test_source_follows_core_order(): void {
		$name = 'PLUME_CONNECTORS_TEST_ENV';
		$auth = [
			'openai' => [
				'env_var_name'  => $name,
				'constant_name' => 'PLUME_CONNECTORS_TEST_NEVER_DEFINED',
			],
		];

		$this->assertSame( 'connectors', $this->connectors( true, [ 'openai' => true ], $auth )->data()['providers']['openai']['source'] );

		putenv( $name . '=server-held-value' );
		try {
			$data = $this->connectors( true, [ 'openai' => true ], $auth )->data();
		} finally {
			putenv( $name );
		}

		$this->assertSame( 'env', $data['providers']['openai']['source'] );
		$this->assertStringNotContainsString( 'server-held-value', (string) json_encode( $data ) );
	}

	/**
	 * Names core did not publish in a safe shape are never looked up.
	 */
	public function test_malformed_names_from_a_third_party_are_skipped(): void {
		putenv( 'plume_connectors_lower=1' );
		try {
			$data = $this->connectors(
				true,
				[ 'openai' => true ],
				[
					'openai' => [
						'env_var_name'  => 'plume_connectors_lower',
						'constant_name' => 'bad-name',
					],
				]
			)->data();
			$none = $this->connectors(
				true,
				[ 'openai' => true ],
				[
					'openai' => [
						'env_var_name'  => [ 'A' ],
						'constant_name' => 5,
					],
				]
			)->data();
		} finally {
			putenv( 'plume_connectors_lower' );
		}

		$this->assertSame( 'connectors', $data['providers']['openai']['source'] );
		$this->assertSame( 'connectors', $none['providers']['openai']['source'] );
	}

	/**
	 * A name with a trailing newline is not a plain name, even though `$` would let it pass.
	 */
	public function test_a_name_with_a_trailing_newline_is_skipped(): void {
		putenv( 'PLUME_CONNECTORS_NEWLINE=1' );
		try {
			$data = $this->connectors(
				true,
				[ 'openai' => true ],
				[ 'openai' => [ 'env_var_name' => "PLUME_CONNECTORS_NEWLINE\n" ] ]
			)->data();
		} finally {
			putenv( 'PLUME_CONNECTORS_NEWLINE' );
		}

		$this->assertSame( 'connectors', $data['providers']['openai']['source'] );
	}

	/**
	 * A constant that holds a value is reported as 'constant'.
	 *
	 * Separate process, because a constant cannot be undefined.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_defined_constant_is_reported_as_constant(): void {
		define( 'PLUME_CONNECTORS_TEST_CONST', 'server-held-value' );

		$data = $this->connectors(
			true,
			[ 'openai' => true ],
			[ 'openai' => [ 'constant_name' => 'PLUME_CONNECTORS_TEST_CONST' ] ]
		)->data();

		$this->assertSame( 'constant', $data['providers']['openai']['source'] );
		$this->assertStringNotContainsString( 'server-held-value', (string) json_encode( $data ) );
	}

	/**
	 * A Connectors key is a key source, not a licence, and Plume never reads one.
	 *
	 * Nothing on this path asks for a `connectors_*` option, so no Connectors key can reach
	 * `ProviderSettings`, the tier, or the routing, whatever the screen shows.
	 */
	public function test_no_connectors_option_is_ever_read(): void {
		$this->connectors( true, [ 'openai' => true ] )->data();

		foreach ( $this->reads as $name ) {
			$this->assertStringStartsNotWith( 'connectors_', (string) $name );
		}
	}
}
