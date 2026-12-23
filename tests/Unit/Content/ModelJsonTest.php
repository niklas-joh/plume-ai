<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plume\Content\ModelJson;

/**
 * ModelJson: a model's reply is read whether or not it is wrapped in a code fence.
 */
class ModelJsonTest extends TestCase {

	/**
	 * @return array<string, array{0: string, 1: array<mixed>|null}>
	 */
	public static function replies(): array {
		return [
			'bare'             => [ '{"a":1}', [ 'a' => 1 ] ],
			'fenced as JSON'   => [ "```json\n{\"a\":1}\n```", [ 'a' => 1 ] ],
			'plain fence'      => [ "  ```\n{\"a\":1}\n```\n", [ 'a' => 1 ] ],
			'prose'            => [ 'sorry, no JSON today', null ],
			'a lone value'     => [ '"just text"', null ],
			'nothing returned' => [ '', null ],
		];
	}

	/**
	 * @dataProvider replies
	 */
	#[DataProvider( 'replies' )]
	public function test_reads_the_reply( string $reply, ?array $expected ): void {
		$this->assertSame( $expected, ModelJson::decode( $reply ) );
	}
}
