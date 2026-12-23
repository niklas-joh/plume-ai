<?php
/**
 * Temporary check of how Anthropic keeps a tool list cached. Not for merging.
 *
 * @package Plume\Tests\RealIntegration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\RealIntegration\Chat;

use Plume\Tests\RealIntegration\RealIntegrationTestCase;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolWireFormat;

/**
 * Prints usage numbers only.
 */
class RealToolListCacheProbeTest extends RealIntegrationTestCase {

	private const RUN       = 'A';
	private const MODEL     = 'claude-sonnet-5-5';
	private const WORD_ONE  = 'tamarisk-6630';
	private const WORD_IDLE = 'copperbeech-4418';

	/**
	 * The model and settings of the next request.
	 *
	 * @var array<string, mixed>
	 */
	private $settings = [
		'model'         => self::MODEL,
		'thinking'      => [ 'type' => 'between_tools' ],
		'output_config' => [ 'effort' => 'medium' ],
	];

	/**
	 * Whether the API takes the eager streaming flag on a request that is not streamed.
	 *
	 * @var bool
	 */
	private $eager = true;

	/**
	 * Skip without a key.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::skip_without_api_key();
	}

	/**
	 * The chat tool list as the Worker sends it, kept for an hour.
	 *
	 * @param string $word Makes this list unlike the one real chats use.
	 * @return array<int, array<string, mixed>>
	 */
	private function tools( string $word ): array {
		update_option( 'plume_enable_write_tools', true );
		wp_set_current_user( self::$editor_user_id );
		$tools = ToolWireFormat::claude( ( new ToolRegistry() )->get_available() );

		$tools[0]['description'] .= ' ' . $word;
		foreach ( $tools as $i => $tool ) {
			if ( $this->eager && in_array( $tool['name'], ToolRegistry::SINGLE_USE_TOOLS, true ) ) {
				$tools[ $i ]['eager_input_streaming'] = true;
			}
		}
		$tools[ count( $tools ) - 1 ]['cache_control'] = [
			'type' => 'ephemeral',
			'ttl'  => '1h',
		];
		return $tools;
	}

	/**
	 * One request. Prints its usage and returns it.
	 *
	 * @param string               $label What this request is.
	 * @param string               $word  Which list.
	 * @param array<string, mixed> $extra Fields beside the model and the tools.
	 * @return array{status: int, read: int, write: int, error: string}
	 */
	private function send( string $label, string $word, array $extra ): array {
		$body = array_merge(
			$this->settings,
			[ 'tools' => $this->tools( $word ) ],
			$extra
		);

		$response = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			[
				'timeout' => 90,
				'headers' => [
					'x-api-key'         => getenv( 'CLAUDE_API_KEY' ),
					'anthropic-version' => '2023-06-01',
					'content-type'      => 'application/json',
				],
				'body'    => wp_json_encode( $body ),
			]
		);
		$this->assertNotWPError( $response );

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		$usage  = [];
		$error  = '';
		if ( 200 !== $status ) {
			$error = substr( $raw, 0, 500 );
		} elseif ( empty( $body['stream'] ) ) {
			$usage = json_decode( $raw, true )['usage'] ?? [];
		} elseif ( preg_match( '/^data: (\{"type":"message_start".*)$/m', $raw, $match ) ) {
			$usage = json_decode( $match[1], true )['message']['usage'] ?? [];
		}

		fwrite(
			STDERR,
			sprintf( "PROBE %s %s status=%d usage=%s %s\n", gmdate( 'H:i:s' ), $label, $status, wp_json_encode( $usage ), $error )
		);

		return [
			'status' => $status,
			'read'   => (int) ( $usage['cache_read_input_tokens'] ?? 0 ),
			'write'  => (int) ( $usage['cache_creation_input_tokens'] ?? 0 ),
			'error'  => $error,
		];
	}

	/**
	 * A request that asks for no reply, with a one hour marker on its own message too.
	 *
	 * @param string $label What this request is.
	 * @return array{status: int, read: int, write: int, error: string}
	 */
	private function marked_touch( string $label ): array {
		$extra  = [
			'max_tokens' => 0,
			'messages'   => [
				[
					'role'    => 'user',
					'content' => [
						[
							'type'          => 'text',
							'text'          => 'hi',
							'cache_control' => [
								'type' => 'ephemeral',
								'ttl'  => '1h',
							],
						],
					],
				],
			],
		];
		$result = $this->send( $label, self::WORD_ONE, $extra );
		if ( 400 === $result['status'] && false !== strpos( $result['error'], 'eager_input_streaming' ) ) {
			$this->eager = false;
			$result      = $this->send( $label . ' without the eager flag', self::WORD_ONE, $extra );
		}
		return $result;
	}

	/**
	 * A streamed chat request from one site.
	 *
	 * @param string $label What this request is.
	 * @param string $word  Which list.
	 * @param string $site  The site's name.
	 * @return array{status: int, read: int, write: int, error: string}
	 */
	private function chat( string $label, string $word, string $site ): array {
		return $this->send(
			$label,
			$word,
			[
				'max_tokens' => 16,
				'stream'     => true,
				'system'     => "You help with the website {$site}. Keep replies short.",
				'messages'   => [
					[
						'role'    => 'user',
						'content' => "hi from {$site}",
					],
				],
			]
		);
	}

	/**
	 * Run the check.
	 */
	public function test_tool_list_cache(): void {
		if ( 'A' === self::RUN ) {
			$stored = $this->chat( 'A1 site chat stores the list', self::WORD_ONE, 'Oak Bakery' );
			$this->assertGreaterThan( 0, $stored['write'], $stored['error'] );
			$first  = $this->marked_touch( 'A2 marked touch' );
			$second = $this->marked_touch( 'A3 marked touch again' );

			// Two other ways to shrink the uncached part. Printed only.
			$plain = [
				'max_tokens' => 0,
				'messages'   => [
					[
						'role'    => 'user',
						'content' => 'hi',
					],
				],
			];
			$this->send( 'A4 plain touch, tool choice none', self::WORD_ONE, $plain + [ 'tool_choice' => [ 'type' => 'none' ] ] );
			$settings       = $this->settings;
			$this->settings = [ 'model' => self::MODEL ];
			$this->send( 'A5 plain touch, no thinking setting', self::WORD_ONE, $plain );
			$this->settings = $settings;

			$idle = $this->chat( 'A6 second list, never touched', self::WORD_IDLE, 'Fern Studio' );
			$this->assertSame( 200, $first['status'], $first['error'] );
			$this->assertGreaterThan( 0, $second['read'] );
			$this->assertSame( 0, $second['write'] );
			$this->assertGreaterThan( 0, $idle['write'] );
			return;
		}

		if ( 'B' === self::RUN ) {
			$touch = $this->marked_touch( 'B marked touch' );
			$this->assertSame( 200, $touch['status'], $touch['error'] );
			$this->assertGreaterThan( 0, $touch['read'] );
			$this->assertSame( 0, $touch['write'] );
			return;
		}

		// More than an hour after run A: only the marked touch of run B has used list one since.
		$kept = $this->chat( 'C1 site chat reads the touched list', self::WORD_ONE, 'Harbour Cycles' );
		$idle = $this->chat( 'C2 site chat reads the untouched list', self::WORD_IDLE, 'Harbour Cycles' );
		$this->assertGreaterThan( 0, $idle['write'], 'An untouched list lapses within the hour.' );
		$this->assertGreaterThan( 0, $kept['read'], 'The marked touch renewed the list sites read.' );
		$this->assertSame( 0, $kept['write'] );
	}
}
