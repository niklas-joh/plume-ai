<?php
/**
 * The chat tool's name is on the Worker's list.
 *
 * @package Plume\Pro\Tests\Unit
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\SiteWords;

use PHPUnit\Framework\TestCase;
use Plume\Pro\SiteWords\ChatTool;

/**
 * A tool the Worker does not know is not kept ready at the AI service.
 */
final class ChatToolTest extends TestCase {

	public function test_the_worker_knows_the_tool(): void {
		$list = json_decode( (string) file_get_contents( dirname( __DIR__, 4 ) . '/plume-proxy/src/chat-tool-names.json' ), true );

		$this->assertContains( ChatTool::TOOL, $list['tools'] );
	}
}
