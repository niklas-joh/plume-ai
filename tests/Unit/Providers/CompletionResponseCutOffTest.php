<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers;

use PHPUnit\Framework\TestCase;
use Plume\Providers\CompletionResponse;

/**
 * Each provider's way of saying that a reply reached the output limit is recognised.
 */
class CompletionResponseCutOffTest extends TestCase {

	/**
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public static function replies(): array {
		return [
			'Claude and the Worker, at the limit' => [ [ 'stop_reason' => 'max_tokens' ], true ],
			'Claude, finished'                    => [ [ 'stop_reason' => 'end_turn' ], false ],
			'OpenAI, at the limit'                => [ [ 'choices' => [ [ 'finish_reason' => 'length' ] ] ], true ],
			'OpenAI, finished'                    => [ [ 'choices' => [ [ 'finish_reason' => 'stop' ] ] ], false ],
			'Gemini, at the limit'                => [ [ 'candidates' => [ [ 'finishReason' => 'MAX_TOKENS' ] ] ], true ],
			'Gemini tool reply, at the limit'     => [ [ 'data' => [ 'candidates' => [ [ 'finishReason' => 'MAX_TOKENS' ] ] ] ], true ],
			'Ollama, at the limit'                => [ [ 'done_reason' => 'length' ], true ],
			'WordPress AI Client, at the limit'   => [ [ 'cut_off' => true ], true ],
			'nothing reported'                    => [ [], false ],
			'a raw value that is not an array'    => [ 'text', false ],
		];
	}

	/**
	 * @dataProvider replies
	 * @param mixed $raw      Raw provider reply.
	 * @param bool  $expected Whether it counts as cut off.
	 */
	public function test_a_reply_at_the_output_limit_is_recognised( mixed $raw, bool $expected ): void {
		$this->assertSame( $expected, ( new CompletionResponse( '', 'model', 1, 1, $raw ) )->is_cut_off() );
	}
}
