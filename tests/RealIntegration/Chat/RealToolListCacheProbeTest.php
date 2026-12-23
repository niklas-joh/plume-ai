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

	private const RUN      = 'B';
	private const MODEL    = 'claude-sonnet-5-5';
	private const WORD_ONE = 'quillwort-5183';
	private const WORD_TWO = 'marlstone-9047';
	private const WORD_NEW = 'saltbush-2761';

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
	 * A request that fills or reads the cache and asks for no reply.
	 *
	 * @param string $label What this request is.
	 * @param string $word  Which list.
	 * @return array{status: int, read: int, write: int, error: string}
	 */
	private function touch_list( string $label, string $word ): array {
		$extra  = [
			'max_tokens' => 0,
			'messages'   => [
				[
					'role'    => 'user',
					'content' => 'hi',
				],
			],
		];
		$result = $this->send( $label, $word, $extra );
		if ( 400 === $result['status'] && false !== strpos( $result['error'], 'eager_input_streaming' ) ) {
			$this->eager = false;
			$result      = $this->send( $label . ' without the eager flag', $word, $extra );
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
	 * Switch to the next chat model, which takes no thinking setting.
	 */
	private function use_new_model(): void {
		$this->settings = [
			'model'         => 'claude-sonnet-5-6',
			'output_config' => [ 'effort' => 'low' ],
		];
	}

	/**
	 * Run the check.
	 */
	public function test_tool_list_cache(): void {
		if ( 'A' !== self::RUN ) {
			$touch = $this->touch_list( 'run ' . self::RUN . ' touch', self::WORD_ONE );
			$this->assertSame( 200, $touch['status'], $touch['error'] );
			$this->assertGreaterThan( 0, $touch['read'], 'The list was still cached.' );
			$this->assertSame( 0, $touch['write'] );
			$this->use_new_model();
			$new = $this->touch_list( 'run ' . self::RUN . ' touch, new model', self::WORD_NEW );
			$this->assertGreaterThan( 0, $new['read'], 'The new model list was still cached.' );
			return;
		}

		$this->use_new_model();
		$six   = $this->touch_list( '7 new model touch', self::WORD_NEW );
		$seven = $this->chat( '8 new model, site one', self::WORD_NEW, 'Oak Bakery' );
		$this->settings = [
			'model'         => self::MODEL,
			'thinking'      => [ 'type' => 'between_tools' ],
			'output_config' => [ 'effort' => 'medium' ],
		];

		$first = $this->touch_list( '1 touch', self::WORD_ONE );
		$one   = $this->chat( '2 site one', self::WORD_ONE, 'Oak Bakery' );
		$two   = $this->chat( '3 site two', self::WORD_ONE, 'Harbour Cycles' );
		sleep( 370 );
		$three = $this->chat( '4 site three after six minutes', self::WORD_ONE, 'Fern Studio' );
		$four  = $this->chat( '5 second list, site one', self::WORD_TWO, 'Oak Bakery' );
		$five  = $this->chat( '6 second list, site two', self::WORD_TWO, 'Harbour Cycles' );

		$this->assertSame( 200, $first['status'], $first['error'] );
		$this->assertGreaterThan( 0, $first['write'], 'The touch stored the list.' );
		foreach ( [ $one, $two, $three, $five ] as $result ) {
			$this->assertSame( 200, $result['status'], $result['error'] );
			$this->assertGreaterThan( 0, $result['read'] );
			$this->assertSame( 0, $result['write'] );
		}
		$this->assertGreaterThan( 0, $four['write'] );
		$this->assertSame( 200, $six['status'], $six['error'] );
		$this->assertGreaterThan( 0, $seven['read'], 'The new model reads what its touch stored.' );
	}
}
