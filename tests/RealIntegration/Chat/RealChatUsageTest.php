<?php
/**
 * Real integration test that measures what a chat turn uses on Claude Sonnet 4.6 and on
 * Claude Sonnet 5.5, so the credit weight of chat on 5.5 rests on a measurement.
 *
 * Both models answer the same three chat turns (create a post, answer a question, edit a post)
 * through the same tool loop: the tools chat offers, a system prompt of realistic size with a
 * warm prompt cache, and the thinking settings the Worker sends for each model (none for 4.6,
 * `between_tools` at medium effort for 5.5, whose thinking blocks are replayed with every tool
 * result). Each turn runs a few times, because the answers differ from run to run.
 *
 * The test prints the tokens and the credits each model would be charged, at its own weight
 * and at the weight that would make the two equal. It asserts only that every call is
 * accepted, that every turn ends in a normal answer (not cut off, not refused) and that the
 * tool loop on 5.5 works with its reasoning replayed. The credit figures are for a person to
 * read, because there is no right answer for a machine to assert.
 *
 * A skipped run (no CLAUDE_API_KEY) proves nothing.
 *
 * Cost: at most about 225 short requests per run (three turns of up to five calls, five runs each, three models, each with a warm-up call).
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
class RealChatUsageTest extends RealIntegrationTestCase {

	private const OLD_MODEL = 'claude-sonnet-4-6';
	private const NEW_MODEL = 'claude-sonnet-5-5';
	private const CHEAP_CHAT_MODEL = 'claude-haiku-5-5';

	/**
	 * Credit weight per model, as in DEFAULT_MODEL_TOKEN_WEIGHT in plume-proxy/src/index.ts.
	 *
	 * @var array<string, float>
	 */
	private const WEIGHT = [
		self::OLD_MODEL        => 3.0,
		self::NEW_MODEL        => 2.1,
		self::CHEAP_CHAT_MODEL => 0.1,
	];

	/**
	 * Tokens per credit before the weight, as in plume-proxy/src/credits.ts.
	 */
	private const TOKENS_PER_CREDIT = 2000;

	/**
	 * Runs of each turn per model.
	 */
	private const RUNS = 5;

	/**
	 * Most calls one turn may make.
	 */
	private const MAX_CALLS = 5;

	/**
	 * Maximum output tokens per request, as the Worker sends.
	 */
	private const MAX_OUTPUT_TOKENS = 6000;

	/**
	 * Cache-write token multiplier, mirroring CACHE_PRICE_MULTIPLIERS in credits.ts.
	 */
	private const CACHE_WRITE_MULTIPLIER = 1.25;

	/**
	 * Cache-read token multiplier per model, mirroring CACHE_PRICE_MULTIPLIERS and
	 * CACHE_READ_MULTIPLIERS in credits.ts.
	 *
	 * @var array<string, float>
	 */
	private const CACHE_READ_MULTIPLIER = [
		self::OLD_MODEL        => 0.1,
		self::NEW_MODEL        => 0.05,
		self::CHEAP_CHAT_MODEL => 0.1,
	];

	/**
	 * The turns, as a person would type them.
	 *
	 * @var array<string, string>
	 */
	private const TURNS = [
		'create a post'     => 'Write me a short post about starting a vegetable garden in spring.',
		'answer a question' => 'What can you help me with on this site?',
		'edit a post'       => 'Please make the first paragraph of my latest post sound friendlier.',
	];

	/**
	 * Skip the whole class without a key.
	 *
	 * @since NEXT_VERSION
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::skip_unless_measuring();
		self::skip_without_api_key();
	}

	/**
	 * Set up the state chat requires once per test.
	 *
	 * @since NEXT_VERSION
	 */
	public function setUp(): void {
		parent::setUp();
		update_option( 'plume_enable_write_tools', true );
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * A system prompt of the size chat sends: how to use the tools, then a site voice of the usual length.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array<string, mixed>>
	 */
	private function system(): array {
		$voice = 'Write the way a friendly local expert talks to a neighbour: plain words, short sentences, '
			. 'concrete examples, no jargon and no hype. Use British English. Prefer active verbs. '
			. 'Never promise results you cannot check. Keep headings short and descriptive. '
			. 'Explain why a step matters before you list it. Address the reader as "you". '
			. 'Avoid filler openings such as "In today\'s world" and avoid ending with a summary that repeats the post. ';

		return [
			[
				'type'          => 'text',
				'text'          => 'You are Plume, an assistant inside WordPress. Use the tools to look at the site and to prepare changes. '
					. 'When the user wants a post written, call plan_post. When they want a post changed, read it with get_post_content, then call plan_update. '
					. 'To reply in words, answer in plain text. Never claim you have written or changed something unless a tool did it. '
					. 'Site voice: ' . str_repeat( $voice, 8 ),
				'cache_control' => [ 'type' => 'ephemeral' ],
			],
		];
	}

	/**
	 * The tools chat offers, in the form sent to Claude.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array<string, mixed>>
	 */
	private function chat_tools(): array {
		$offered = array_values(
			array_filter(
				( new ToolRegistry() )->get_available(),
				static fn( array $tool ): bool => ! in_array( $tool['name'], ToolRegistry::NOT_OFFERED_IN_CHAT, true )
			)
		);

		return ToolWireFormat::claude( $offered );
	}

	/**
	 * What the Worker sends for chat on this model, besides the request itself.
	 *
	 * @since NEXT_VERSION
	 * @param string $model Model id.
	 * @return array<string, mixed>
	 */
	private function thinking_settings( string $model ): array {
		if ( self::CHEAP_CHAT_MODEL === $model ) {
			return [ 'thinking' => [ 'type' => 'disabled' ] ];
		}
		if ( self::NEW_MODEL !== $model ) {
			return [];
		}
		return [
			'thinking'      => [ 'type' => 'between_tools' ],
			'output_config' => [ 'effort' => 'medium' ],
		];
	}

	/**
	 * One request to the Messages API.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $body Request body.
	 * @return array{status: int, body: string, json: array<string, mixed>}
	 */
	private function messages( array $body ): array {
		$response = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			[
				'timeout' => 180,
				'headers' => [
					'x-api-key'         => getenv( 'CLAUDE_API_KEY' ),
					'anthropic-version' => '2023-06-01',
					'content-type'      => 'application/json',
				],
				'body'    => wp_json_encode( $body ),
			]
		);
		$this->assertNotWPError( $response );
		$text = (string) wp_remote_retrieve_body( $response );
		return [
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => $text,
			'json'   => (array) json_decode( $text, true ),
		];
	}

	/**
	 * What a tool answers, for a tool the turn only reads from.
	 *
	 * @since NEXT_VERSION
	 * @param string $name Tool name.
	 * @return string JSON text.
	 */
	private function tool_result( string $name ): string {
		if ( 'get_post_content' === $name ) {
			$body = "<!-- wp:paragraph -->\n<p>Herbs are the easiest way to start growing food at home. You need a sunny windowsill, a few pots and about ten minutes a week.</p>\n<!-- /wp:paragraph -->\n\n"
				. "<!-- wp:paragraph -->\n<p>Basil, chives, mint, parsley and thyme all do well indoors, and each one gives you something to cook with within a month.</p>\n<!-- /wp:paragraph -->\n\n"
				. "<!-- wp:paragraph -->\n<p>This guide shows how to choose pots, when to water and how to pick leaves so the plants keep growing.</p>\n<!-- /wp:paragraph -->";

			return (string) wp_json_encode(
				[
					'id'           => 42,
					'title'        => 'Five easy herbs for a sunny windowsill',
					'content'      => ( new PostBlocks() )->numbered( $body )['content'],
					'status'       => 'publish',
					'base_version' => '1a2b3c4d',
				]
			);
		}
		return (string) wp_json_encode(
			[
				'site_name'    => 'Example Garden Blog',
				'language'     => 'en_GB',
				'post_count'   => 38,
				'recent_posts' => [
					[ 'id' => 42, 'title' => 'Five easy herbs for a sunny windowsill' ],
					[ 'id' => 41, 'title' => 'When to plant tomatoes' ],
				],
			]
		);
	}

	/**
	 * Run one chat turn to its end and add up what it used.
	 *
	 * The turn ends on a call to plan_post or plan_update (the tools whose analysis is the
	 * answer), or on a reply with no tool call. Each earlier tool call gets a short canned
	 * result, and the whole assistant turn, thinking blocks included, goes back with it.
	 *
	 * @since NEXT_VERSION
	 * @param string $model Model id.
	 * @param string $text  What the person typed.
	 * @return array{calls: int, input: int, output: int, cache_write: int, cache_read: int, thinking_blocks: int, largest_output: int}
	 */
	private function run_turn( string $model, string $text ): array {
		$tools    = $this->chat_tools();
		$messages = [ [ 'role' => 'user', 'content' => $text ] ];
		$total    = [
			'calls'           => 0,
			'input'           => 0,
			'output'          => 0,
			'cache_write'     => 0,
			'cache_read'      => 0,
			'thinking_blocks' => 0,
			'largest_output'  => 0,
		];

		for ( $call = 1; $call <= self::MAX_CALLS; $call++ ) {
			$reply = $this->messages(
				array_merge(
					[
						'model'      => $model,
						'max_tokens' => self::MAX_OUTPUT_TOKENS,
						'system'     => $this->system(),
						'tools'      => $tools,
						'messages'   => $messages,
					],
					$this->thinking_settings( $model )
				)
			);
			$this->assertSame( 200, $reply['status'], $model . ' call ' . $call . ' answered ' . $reply['status'] . ' (' . (string) ( $reply['json']['error']['type'] ?? 'no error type' ) . ': ' . substr( (string) ( $reply['json']['error']['message'] ?? '' ), 0, 200 ) . ')' );

			$usage                 = (array) ( $reply['json']['usage'] ?? [] );
			$total['calls']       += 1;
			$total['input']       += (int) ( $usage['input_tokens'] ?? 0 );
			$total['output']      += (int) ( $usage['output_tokens'] ?? 0 );
			$total['cache_write'] += (int) ( $usage['cache_creation_input_tokens'] ?? 0 );
			$total['cache_read']  += (int) ( $usage['cache_read_input_tokens'] ?? 0 );
			$total['largest_output'] = max( $total['largest_output'], (int) ( $usage['output_tokens'] ?? 0 ) );

			if ( 0 === (int) ( $usage['cache_read_input_tokens'] ?? 0 ) ) {
				fwrite( STDERR, "\n[chat usage] WARNING: " . $model . ' call ' . $call . " did not read the prompt cache; credits would not reflect a warm turn (cache may have expired during a network stall).\n" );
			}

			$stop = (string) ( $reply['json']['stop_reason'] ?? '' );
			$this->assertContains( $stop, [ 'end_turn', 'tool_use' ], $model . ' stopped with ' . $stop );

			$content = array_values( (array) ( $reply['json']['content'] ?? [] ) );
			foreach ( $content as $i => $block ) {
				// A tool called with no arguments comes back as `{}`, which decodes to an empty array
				// and would be sent back as `[]`, which the API refuses as the input of a tool call.
				if ( 'tool_use' === ( $block['type'] ?? '' ) && [] === ( $block['input'] ?? null ) ) {
					$content[ $i ]['input'] = (object) [];
				}
			}
			$results = [];
			$last    = false;
			foreach ( $content as $block ) {
				$type = (string) ( $block['type'] ?? '' );
				if ( in_array( $type, [ 'thinking', 'redacted_thinking' ], true ) ) {
					++$total['thinking_blocks'];
				}
				if ( 'tool_use' !== $type ) {
					continue;
				}
				if ( in_array( $block['name'], [ 'plan_post', 'plan_update' ], true ) ) {
					$last = true;
				}
				$results[] = [
					'type'        => 'tool_result',
					'tool_use_id' => (string) $block['id'],
					'content'     => $this->tool_result( (string) $block['name'] ),
				];
			}
			if ( $last || [] === $results ) {
				return $total;
			}

			$messages[] = [ 'role' => 'assistant', 'content' => $content ];
			$messages[] = [ 'role' => 'user', 'content' => $results ];
		}

		$this->fail( $model . ' made more than ' . self::MAX_CALLS . ' calls in one turn.' );
	}

	/**
	 * Credits for a set of token counts at a weight, as the Worker works them out.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, int> $usage  Token counts.
	 * @param string             $model  Model that was billed.
	 * @param float              $weight Credit weight.
	 * @return float Credits.
	 */
	private function credits( array $usage, string $model, float $weight ): float {
		$raw = $usage['input'] + $usage['output'] + self::CACHE_WRITE_MULTIPLIER * $usage['cache_write'] + self::CACHE_READ_MULTIPLIER[ $model ] * $usage['cache_read'];
		return $raw * $weight / self::TOKENS_PER_CREDIT;
	}

	/**
	 * Write the prompt cache once, so the turns that follow read it as a busy site would.
	 *
	 * @since NEXT_VERSION
	 * @param string $model Model id.
	 * @return int Tokens in the prompt as this model counts them (tools and system prompt, whether
	 *             they were written to the cache or read from it).
	 */
	private function warm_up( string $model ): int {
		$reply = $this->messages(
			array_merge(
				[
					'model'      => $model,
					'max_tokens' => 64,
					'system'     => $this->system(),
					'tools'      => $this->chat_tools(),
					'messages'   => [ [ 'role' => 'user', 'content' => 'Say hello in one word.' ] ],
				],
				$this->thinking_settings( $model )
			)
		);
		$this->assertSame( 200, $reply['status'], $model . ' warm-up answered ' . $reply['status'] . ' (' . (string) ( $reply['json']['error']['type'] ?? 'no error type' ) . ')' );

		$usage = (array) ( $reply['json']['usage'] ?? [] );
		return (int) ( $usage['input_tokens'] ?? 0 ) + (int) ( $usage['cache_creation_input_tokens'] ?? 0 ) + (int) ( $usage['cache_read_input_tokens'] ?? 0 );
	}

	/**
	 * Smallest, largest and mean of a list of numbers.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, float|int> $values Values.
	 * @return string For example "min 3.10, mean 4.20, max 5.60".
	 */
	private function spread( array $values ): string {
		return sprintf( 'min %.2f, mean %.2f, max %.2f', min( $values ), array_sum( $values ) / count( $values ), max( $values ) );
	}

	/**
	 * Measures what each model used on the same three turns, prints it, and checks every turn finished.
	 *
	 * The printed lines (token counts and credits only, never text) are what a person reads to
	 * decide whether chat on Sonnet 5.5 is charged fairly at its weight.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_chat_turns_on_both_models_are_measured(): void {
		$prompt_tokens = [];
		$runs          = [];
		$largest       = 0;

		foreach ( [ self::OLD_MODEL, self::NEW_MODEL, self::CHEAP_CHAT_MODEL ] as $model ) {
			$prompt_tokens[ $model ] = $this->warm_up( $model );
			foreach ( self::TURNS as $label => $text ) {
				for ( $run = 0; $run < self::RUNS; $run++ ) {
					$turn                       = $this->run_turn( $model, $text );
					$turn['credits']            = $this->credits( $turn, $model, self::WEIGHT[ $model ] );
					$turn['raw_credits']        = $this->credits( $turn, $model, 1.0 );
					$runs[ $model ][ $label ][] = $turn;
					$largest                    = max( $largest, $turn['largest_output'] );
				}
			}
		}

		$factor = $prompt_tokens[ self::NEW_MODEL ] / max( 1, $prompt_tokens[ self::OLD_MODEL ] );
		fwrite(
			STDERR,
			sprintf(
				"\n[chat usage] tokeniser: the same prompt is %d tokens on 4.6 and %d on 5.5, so 5.5 counts %.2f times as many | largest single answer %d tokens (cap %d) | %d runs per turn\n",
				$prompt_tokens[ self::OLD_MODEL ],
				$prompt_tokens[ self::NEW_MODEL ],
				$factor,
				$largest,
				self::MAX_OUTPUT_TOKENS,
				self::RUNS
			)
		);

		$mean_of = static function ( array $list, string $key ): float {
			return array_sum( array_column( $list, $key ) ) / count( $list );
		};

		$totals = [ self::OLD_MODEL => 0.0, self::NEW_MODEL => 0.0 ];
		$raw    = [ self::OLD_MODEL => 0.0, self::NEW_MODEL => 0.0 ];
		foreach ( self::TURNS as $label => $text ) {
			$old = $runs[ self::OLD_MODEL ][ $label ];
			$new = $runs[ self::NEW_MODEL ][ $label ];

			$old_mean = $mean_of( $old, 'credits' );
			$new_mean = $mean_of( $new, 'credits' );

			$totals[ self::OLD_MODEL ] += $old_mean;
			$totals[ self::NEW_MODEL ] += $new_mean;
			$raw[ self::OLD_MODEL ]    += $mean_of( $old, 'raw_credits' );
			$raw[ self::NEW_MODEL ]    += $mean_of( $new, 'raw_credits' );

			fwrite(
				STDERR,
				sprintf(
					"\n[chat usage] %s | credits per turn: 4.6 at weight %.1f (%s) | 5.5 at weight %.1f (%s) | change %+.1f%% | mean tokens per turn: 4.6 output %.0f, 5.5 output %.0f, so about %.0f extra on 5.5 beyond the tokeniser | mean calls %.1f and %.1f | thinking blocks on 5.5 %d\n",
					$label,
					self::WEIGHT[ self::OLD_MODEL ],
					$this->spread( array_column( $old, 'credits' ) ),
					self::WEIGHT[ self::NEW_MODEL ],
					$this->spread( array_column( $new, 'credits' ) ),
					100 * ( $new_mean / $old_mean - 1 ),
					$mean_of( $old, 'output' ),
					$mean_of( $new, 'output' ),
					$mean_of( $new, 'output' ) - $factor * $mean_of( $old, 'output' ),
					$mean_of( $old, 'calls' ),
					$mean_of( $new, 'calls' ),
					array_sum( array_column( $new, 'thinking_blocks' ) )
				)
			);
		}

		fwrite(
			STDERR,
			sprintf(
				"\n[chat usage] the three turns together, credits per turn on average | 4.6 at %.1f: %.2f | 5.5 at %.1f: %.2f | change %+.1f%% | weight at which 5.5 charges the same as 4.6: %.2f\n",
				self::WEIGHT[ self::OLD_MODEL ],
				$totals[ self::OLD_MODEL ] / count( self::TURNS ),
				self::WEIGHT[ self::NEW_MODEL ],
				$totals[ self::NEW_MODEL ] / count( self::TURNS ),
				100 * ( $totals[ self::NEW_MODEL ] / $totals[ self::OLD_MODEL ] - 1 ),
				self::WEIGHT[ self::OLD_MODEL ] * $raw[ self::OLD_MODEL ] / $raw[ self::NEW_MODEL ]
			)
		);

		// Claude Haiku 5.5 on the same turns: what a customer pays at the weight in use and at others.
		$haiku_raw = 0.0;
		foreach ( self::TURNS as $label => $text ) {
			$haiku_raw += $mean_of( $runs[ self::CHEAP_CHAT_MODEL ][ $label ], 'raw_credits' );
		}
		$haiku_raw /= count( self::TURNS );
		fwrite(
			STDERR,
			sprintf(
				"\n[chat usage] Haiku 5.5, the three turns together, credits per turn on average at weight 1.0: %.2f | 0.77: %.2f | 0.3: %.2f | 0.2: %.2f | 0.1: %.2f | turns per 100 credits at 0.2: %.0f, at 0.1: %.0f\n",
				$haiku_raw,
				$haiku_raw * 0.77,
				$haiku_raw * 0.3,
				$haiku_raw * 0.2,
				$haiku_raw * 0.1,
				100 / max( 0.001, $haiku_raw * 0.2 ),
				100 / max( 0.001, $haiku_raw * 0.1 )
			)
		);
	}
}
