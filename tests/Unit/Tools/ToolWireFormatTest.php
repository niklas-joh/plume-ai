<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\GeminiProvider;
use Plume\Providers\OpenAIProvider;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolWireFormat;

/**
 * The canonical tool list is the only shape the controller handles, and each
 * provider formats it at the moment it sends. These tests pin that every
 * provider still sends exactly what it sent before the list became canonical.
 */
class ToolWireFormatTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( static fn( string $key, $default = false ) => 'plume_enable_write_tools' === $key ? true : $default );
		Functions\when( 'apply_filters' )->alias( static fn( string $tag, $value ) => $value );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// Reference: the wire shapes ToolRegistry produced before the canonical list.
	// -------------------------------------------------------------------------

	/**
	 * @param array<int, array<string, mixed>> $canonical Canonical tools.
	 * @return array<int, array<string, mixed>>
	 */
	private function legacy_claude( array $canonical ): array {
		return array_map(
			static fn( array $t ): array => [
				'name'         => $t['name'],
				'description'  => $t['description'],
				'input_schema' => [
					'type'       => 'object',
					'properties' => ! empty( $t['parameters']['properties'] ) ? $t['parameters']['properties'] : new \stdClass(),
					'required'   => $t['parameters']['required'] ?? [],
				],
			],
			$canonical
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $canonical Canonical tools.
	 * @return array<int, array<string, mixed>>
	 */
	private function legacy_openai( array $canonical ): array {
		return array_map(
			static fn( array $t ): array => [
				'type'     => 'function',
				'function' => [
					'name'        => $t['name'],
					'description' => $t['description'],
					'parameters'  => [
						'type'       => 'object',
						'properties' => ! empty( $t['parameters']['properties'] ) ? $t['parameters']['properties'] : new \stdClass(),
						'required'   => $t['parameters']['required'] ?? [],
					],
				],
			],
			$canonical
		);
	}

	/**
	 * The previous shape minus `additionalProperties`, which Gemini rejects with a 400.
	 *
	 * @param array<int, array<string, mixed>> $canonical Canonical tools.
	 * @return array<int, array<string, mixed>>
	 */
	private function legacy_gemini( array $canonical ): array {
		return [
			[
				'functionDeclarations' => array_map(
					static function ( array $t ): array {
						$parameters = self::without_additional_properties( $t['parameters'] );
						$properties = $parameters['properties'] ?? [];
						return [
							'name'        => $t['name'],
							'description' => $t['description'],
							'parameters'  => [
								'type'       => 'OBJECT',
								'properties' => ! empty( $properties ) ? $properties : new \stdClass(),
								'required'   => $t['parameters']['required'] ?? [],
							],
						];
					},
					$canonical
				),
			],
		];
	}

	/**
	 * @param array<int|string, mixed> $schema
	 * @return array<int|string, mixed>
	 */
	private static function without_additional_properties( array $schema ): array {
		unset( $schema['additionalProperties'] );
		return array_map(
			static fn( $value ) => is_array( $value ) ? self::without_additional_properties( $value ) : $value,
			$schema
		);
	}

	/**
	 * The full set, one tool and none.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function tool_sets(): array {
		return [
			'full set' => [ 'full' ],
			'one tool' => [ 'one' ],
			'no tools' => [ 'none' ],
		];
	}

	/**
	 * @param string $which One of full, one, none.
	 * @return array<int, array<string, mixed>>
	 */
	private function canonical( string $which ): array {
		$all = ( new ToolRegistry() )->get_available();
		return match ( $which ) {
			'full'  => $all,
			'one'   => [ $all[0] ],
			default => [],
		};
	}

	private function same_json( $expected, $actual ): void {
		$this->assertSame( json_encode( $expected ), json_encode( $actual ) );
	}

	// -------------------------------------------------------------------------
	// Formatters
	// -------------------------------------------------------------------------

	/** @dataProvider tool_sets */
	public function test_claude_format_matches_the_previous_wire_shape( string $which ): void {
		$canonical = $this->canonical( $which );
		$this->same_json( $this->legacy_claude( $canonical ), ToolWireFormat::claude( $canonical ) );
	}

	/** @dataProvider tool_sets */
	public function test_openai_format_matches_the_previous_wire_shape( string $which ): void {
		$canonical = $this->canonical( $which );
		$this->same_json( $this->legacy_openai( $canonical ), ToolWireFormat::openai( $canonical ) );
	}

	/** @dataProvider tool_sets */
	public function test_gemini_format_matches_the_previous_wire_shape( string $which ): void {
		$canonical = $this->canonical( $which );
		$this->same_json( $this->legacy_gemini( $canonical ), ToolWireFormat::gemini( $canonical ) );
	}

	/**
	 * Gemini answers 400 to the whole request when a schema holds a keyword it does not know,
	 * which stopped every chat turn that offered plan_post or plan_update (issue #1507).
	 */
	public function test_gemini_format_sends_no_additional_properties_at_any_depth(): void {
		$nested = [
			'name'        => 'nested',
			'description' => 'Nested maps.',
			'parameters'  => ToolWireFormat::schema(
				[
					'properties' => [
						'rows' => [
							'type'  => 'array',
							'items' => [
								'type'                 => 'object',
								'additionalProperties' => false,
								'properties'           => [ 'map' => [ 'type' => 'object', 'additionalProperties' => [ 'type' => 'string' ] ] ],
							],
						],
					],
				]
			),
		];
		$canonical = array_merge( $this->canonical( 'full' ), [ $nested ] );

		$this->assertStringContainsString( '"additionalProperties"', json_encode( $canonical ), 'The fixture must exercise the keyword.' );

		$wire = json_encode( ToolWireFormat::gemini( $canonical ) );
		$this->assertStringNotContainsString( '"additionalProperties"', $wire );
		$this->assertStringContainsString( '"map":{"type":"object"}', $wire );
	}

	public function test_a_tool_without_properties_encodes_an_empty_object_not_a_list(): void {
		$no_args = [ 'name' => 'ping', 'description' => 'No arguments.', 'parameters' => ToolWireFormat::schema( [] ) ];

		$this->assertStringContainsString( '"properties":{}', json_encode( $no_args ) );
		$this->assertStringContainsString( '"properties":{}', json_encode( ToolWireFormat::claude( [ $no_args ] ) ) );
		$this->assertStringContainsString( '"properties":{}', json_encode( ToolWireFormat::openai( [ $no_args ] ) ) );
		$this->assertStringContainsString( '"properties":{}', json_encode( ToolWireFormat::gemini( [ $no_args ] ) ) );
	}

	// -------------------------------------------------------------------------
	// What each provider sends
	// -------------------------------------------------------------------------

	/** @dataProvider tool_sets */
	public function test_claude_own_key_body_matches_the_previous_body( string $which ): void {
		$canonical = $this->canonical( $which );
		$provider  = new ClaudeProvider( 'sk-ant-test' );
		$method    = new \ReflectionMethod( $provider, 'build_body' );
		$request   = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ], tools: $canonical, force_tool_use: true );

		foreach ( [ false, true ] as $streaming ) {
			$expected = $this->legacy_claude( $canonical );
			if ( $streaming ) {
				foreach ( $expected as $i => $tool ) {
					if ( in_array( $tool['name'], [ 'chat_response', 'plan_post', 'plan_update', 'submit_post_content' ], true ) ) {
						$expected[ $i ]['eager_input_streaming'] = true;
					}
				}
			}
			if ( $expected ) {
				$expected[ array_key_last( $expected ) ]['cache_control'] = [ 'type' => 'ephemeral' ];
			}

			$body = $method->invoke( $provider, $request, $streaming );

			if ( $expected ) {
				$this->same_json( $expected, $body['tools'] );
			} else {
				$this->assertArrayNotHasKey( 'tools', $body );
			}
		}
	}

	/** @dataProvider tool_sets */
	public function test_openai_own_key_body_matches_the_previous_body( string $which ): void {
		$canonical = $this->canonical( $which );
		$provider  = new OpenAIProvider( 'sk-test' );
		$method    = new \ReflectionMethod( $provider, 'build_body' );
		$request   = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ], tools: $canonical );

		$body = $method->invoke( $provider, $request, 'gpt-test' );

		if ( $canonical ) {
			$this->same_json( $this->legacy_openai( $canonical ), $body['tools'] );
		} else {
			$this->assertArrayNotHasKey( 'tools', $body );
		}
	}

	/** @dataProvider tool_sets */
	public function test_gemini_own_key_body_matches_the_previous_body( string $which ): void {
		$canonical = $this->canonical( $which );
		$provider  = new GeminiProvider( 'gm-test' );
		$method    = new \ReflectionMethod( $provider, 'build_body' );
		$request   = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ], tools: $canonical );

		$body = $method->invoke( $provider, $request );

		if ( $canonical ) {
			$this->same_json( $this->legacy_gemini( $canonical ), $body['tools'] );
		} else {
			$this->assertArrayNotHasKey( 'tools', $body );
		}
	}

	/** @dataProvider tool_sets */
	public function test_every_managed_route_sends_the_controllers_list_unchanged( string $which ): void {
		$canonical = $this->canonical( $which );
		$request   = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ], tools: $canonical );

		$claude = new ClaudeProvider( '' );
		$openai = new OpenAIProvider( '' );
		$gemini = new GeminiProvider( '' );

		$options = [
			( new \ReflectionMethod( $claude, 'proxy_options' ) )->invoke( $claude, $request ),
			( new \ReflectionMethod( $openai, 'proxy_options' ) )->invoke( $openai, $request, 'gpt-test' ),
			( new \ReflectionMethod( $gemini, 'proxy_options' ) )->invoke( $gemini, $request, 'gemini-test' ),
		];

		foreach ( $options as $sent ) {
			if ( $canonical ) {
				$this->same_json( $canonical, $sent['tools'] );
			} else {
				$this->assertArrayNotHasKey( 'tools', $sent );
			}
		}
	}
}
