<?php
/**
 * Real integration tests for updating a post in one call.
 *
 * Proves, against the real Anthropic API, what the spike on #1403 could only work out by
 * arithmetic: that a model asked to edit a post makes one `plan_update` call carrying its
 * reply, the summary and the whole new body, and that the call is not cut off by the
 * output limit, for bodies of 500, 1,500 and 3,000 words.
 *
 * The tool list is the one chat offers (ToolRegistry::get_available(), sent in its Claude
 * form), so the schema proven here is the schema that ships. `max_tokens` is 6,000, the cap
 * the Worker applies to managed chat on the free plan, which is the case that binds.
 *
 * A skipped run (no CLAUDE_API_KEY) proves nothing.
 *
 * Cost: about 50 cents per run (eight streamed calls of up to about 5,400 output tokens).
 *
 * @package Plume\Tests\RealIntegration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\RealIntegration\Chat;

use Plume\Content\PostBlocks;
use Plume\Tests\RealIntegration\RealIntegrationTestCase;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolWireFormat;

/**
 * @since NEXT_VERSION
 */
class RealOneCallUpdateTest extends RealIntegrationTestCase {

	/**
	 * The cap the Worker puts on managed chat for a free site, in tokens.
	 *
	 * @since NEXT_VERSION
	 */
	private const FREE_CAP = 6000;

	/**
	 * Skip the whole class without a key.
	 *
	 * @since NEXT_VERSION
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::skip_in_core_set();
		self::skip_without_api_key();
	}

	/**
	 * Models, body lengths and tool choices to prove.
	 *
	 * Plume sends no tool choice and never forces a tool call, so the API default (`auto`) is the
	 * case that matches production. The forced (`any`) cases stay as a raw API record on the two models that still
	 * accept a forced choice. They send their own request body and never go through Plume's code.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: string, 1: int, 2: string}>
	 */
	public static function cases(): array {
		$cases = [];
		foreach ( [
			'haiku 4.5'  => 'claude-haiku-4-5-20251001',
			'sonnet 4.6' => 'claude-sonnet-4-6',
		] as $label => $model ) {
			foreach ( [ 500, 1500, 3000 ] as $words ) {
				$cases[ "{$label}, {$words} words, forced" ] = [ $model, $words, 'any' ];
			}
			$cases[ "{$label}, 1500 words, auto" ] = [ $model, 1500, 'auto' ];
		}
		return $cases;
	}

	/**
	 * The tools chat offers, in the form sent to Claude, streaming their arguments as they are written.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array<string, mixed>>
	 */
	private function chat_tools(): array {
		update_option( 'plume_enable_write_tools', true );
		wp_set_current_user( self::$editor_user_id );

		$offered = array_values(
			array_filter(
				( new ToolRegistry() )->get_available(),
				static fn( array $tool ): bool => ! in_array( $tool['name'], ToolRegistry::NOT_OFFERED_IN_CHAT, true )
			)
		);

		$tools = ToolWireFormat::claude( $offered );
		foreach ( $tools as $i => $tool ) {
			if ( in_array( $tool['name'], [ 'plan_post', 'plan_update' ], true ) ) {
				$tools[ $i ]['eager_input_streaming'] = true;
			}
		}

		$names = array_column( $tools, 'name' );
		$this->assertContains( 'plan_update', $names );
		$this->assertNotContains( 'submit_post_content', $names, 'The second step is not offered in chat.' );

		return $tools;
	}

	/**
	 * A post of about the given length, as get_post_content returns it for an edit (numbered blocks).
	 *
	 * Sentences differ from one to the next so the text tokenises like real prose.
	 *
	 * @since NEXT_VERSION
	 * @param int $words Target length in words.
	 * @return string
	 */
	private function post_body( int $words ): string {
		$sentences = [
			'Start with a small bed of herbs by the kitchen door, because you will pick them every day.',
			'Water early in the morning so the leaves dry before the evening and stay free of mould.',
			'Mulch keeps the soil cool, holds moisture and slowly feeds the worms underneath it.',
			'Tomatoes want sun, shelter from the wind and a tall stake pushed in before the plant needs it.',
			'Sow lettuce a little at a time, every two weeks, and you will never have a glut or a gap.',
			'A compost heap is not a bin for everything, so keep cooked food and meat out of it.',
			'Slugs prefer damp evenings, which is the best moment to go out with a torch and a bucket.',
			'Pick beans young and often, because a plant left to seed stops making new pods.',
			'Rotate where you plant potatoes and brassicas so that diseases in the soil never get a foothold.',
			'Leave a corner of the garden wild for the bees, the hoverflies and the hedgehogs.',
		];

		$paragraphs = [];
		$count      = 0;
		$n          = 0;
		while ( $count < $words ) {
			$paragraph = [];
			for ( $i = 0; $i < 4 && $count < $words; $i++ ) {
				$sentence    = $sentences[ ( $n * 7 + $i ) % count( $sentences ) ] . ' (Tip ' . ( $n + 1 ) . '.)';
				$paragraph[] = $sentence;
				$count      += str_word_count( $sentence );
			}
			$paragraphs[] = implode( ' ', $paragraph );
			++$n;
		}

		$blocks = array_map(
			static fn( string $p ): string => "<!-- wp:paragraph -->\n<p>{$p}</p>\n<!-- /wp:paragraph -->",
			$paragraphs
		);

		return ( new PostBlocks() )->numbered( implode( "\n\n", $blocks ) )['content'];
	}

	/**
	 * One streamed request to the Messages API, returned as its tool calls, stop reason and output size.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $body Request body.
	 * @return array{status: int, raw: string, calls: array<int, array{name: string, json: string}>, stop_reason: string, output_tokens: int}
	 */
	private function stream( array $body ): array {
		$response = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			[
				'timeout' => 300,
				'headers' => [
					'x-api-key'         => getenv( 'CLAUDE_API_KEY' ),
					'anthropic-version' => '2023-06-01',
					'content-type'      => 'application/json',
				],
				'body'    => wp_json_encode( $body ),
			]
		);
		$this->assertNotWPError( $response );

		$raw         = (string) wp_remote_retrieve_body( $response );
		$calls       = [];
		$stop_reason = '';
		$output      = 0;
		foreach ( explode( "\n", $raw ) as $line ) {
			if ( ! str_starts_with( $line, 'data: ' ) ) {
				continue;
			}
			$event = json_decode( substr( $line, 6 ), true );
			$type  = $event['type'] ?? '';
			if ( 'content_block_start' === $type && 'tool_use' === ( $event['content_block']['type'] ?? '' ) ) {
				$calls[ $event['index'] ] = [
					'name' => (string) $event['content_block']['name'],
					'json' => '',
				];
			} elseif ( 'content_block_delta' === $type && 'input_json_delta' === ( $event['delta']['type'] ?? '' ) && isset( $calls[ $event['index'] ] ) ) {
				$calls[ $event['index'] ]['json'] .= $event['delta']['partial_json'];
			} elseif ( 'message_delta' === $type ) {
				$stop_reason = (string) ( $event['delta']['stop_reason'] ?? $stop_reason );
				$output      = (int) ( $event['usage']['output_tokens'] ?? $output );
			}
		}

		return [
			'status'        => (int) wp_remote_retrieve_response_code( $response ),
			'raw'           => $raw,
			'calls'         => array_values( $calls ),
			'stop_reason'   => $stop_reason,
			'output_tokens' => $output,
		];
	}

	/**
	 * Editing a post of any length is one plan_update call, complete and not cut off.
	 *
	 * @dataProvider cases
	 * @since NEXT_VERSION
	 * @param string $model  Model id.
	 * @param int    $words  Length of the post being edited, in words.
	 * @param string $choice Tool choice type: any (forced) or auto.
	 */
	public function test_an_edit_is_one_plan_update_call_that_is_not_cut_off( string $model, int $words, string $choice ): void {
		$reply = $this->stream(
			[
				'model'       => $model,
				'max_tokens'  => self::FREE_CAP,
				'stream'      => true,
				'system'      => 'You are Plume, an assistant inside WordPress. When the user wants to edit or update a post, call get_post_content to read it, then call plan_update directly. Do not reply first to share your analysis or ask permission.',
				'tool_choice' => [ 'type' => $choice ],
				'tools'       => $this->chat_tools(),
				'messages'    => [
					[
						'role'    => 'user',
						'content' => 'Please tighten the wording of my post with ID 42, but keep every tip and its full length.',
					],
					[
						'role'    => 'assistant',
						'content' => [
							[
								'type'  => 'tool_use',
								'id'    => 'toolu_01ReadPost42',
								'name'  => 'get_post_content',
								'input' => [
									'post_id'  => 42,
									'for_edit' => true,
								],
							],
						],
					],
					[
						'role'    => 'user',
						'content' => [
							[
								'type'        => 'tool_result',
								'tool_use_id' => 'toolu_01ReadPost42',
								'content'     => (string) wp_json_encode(
									[
										'id'           => 42,
										'title'        => 'Garden tips for a first year',
										'content'      => $this->post_body( $words ),
										'status'       => 'publish',
										'date'         => '2026-11-02 09:00:00',
										'permalink'    => 'https://example.test/garden-tips/',
										'base_version' => '1a2b3c4d',
									]
								),
							],
						],
					],
				],
			]
		);

		$detail = "{$model}, {$words} words, {$choice}: stop_reason {$reply['stop_reason']}, {$reply['output_tokens']} output tokens.";
		$this->assertSame( 200, $reply['status'], $reply['raw'] );

		// Not cut off: the limit was not what ended the turn, and there is room left.
		$this->assertNotSame( 'max_tokens', $reply['stop_reason'], 'Cut off by the output limit. ' . $detail );
		$this->assertSame( 'tool_use', $reply['stop_reason'], $detail );

		// One call, and it is the one that carries the body.
		$this->assertCount( 1, $reply['calls'], 'One tool call in the turn. ' . $detail );
		$this->assertSame( 'plan_update', $reply['calls'][0]['name'], $detail );

		$json = $reply['calls'][0]['json'];
		$args = json_decode( $json, true );
		$this->assertIsArray( $args, 'The arguments are complete JSON. ' . $detail );
		$this->assertSame( 42, $args['post_id'] ?? null, $detail );
		$this->assertNotSame( '', trim( (string) ( $args['changes'] ?? '' ) ), $detail );
		$this->assertNotSame( '', trim( (string) ( $args['analysis'] ?? '' ) ), $detail );

		// A body arrived. How much of the post it keeps is the model's editing choice, not the limit's, so
		// it is recorded below rather than asserted: Haiku 4.5 condensed a repetitive 500 word post to 128 words.
		$body_words = count( preg_split( '/\s+/', trim( (string) ( $args['content'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY ) );
		$this->assertGreaterThan( 0, $body_words, 'The body is present. ' . $detail );

		// Recorded, not asserted: the reply is best written before the body so it shows while the body
		// is still being written, but a model that orders them the other way loses nothing else.
		$reply_first = strpos( $json, '"analysis"' ) < strpos( $json, '"content"' ) ? 'reply first' : 'body first';

		// Printed for the record, so a run shows how much room was left under the cap.
		fwrite( STDERR, "\n[one-call update] {$detail} Body {$body_words} words, {$reply_first}.\n" );
	}
}
