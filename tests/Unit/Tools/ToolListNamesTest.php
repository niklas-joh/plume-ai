<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Plume\Tools\ToolAbilities;
use Plume\Tools\ToolRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The Worker keeps a chat tool list ready only when it knows every tool in it, so its
 * list of names must agree with the tools chat offers.
 */
class ToolListNamesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_the_worker_knows_every_tool_chat_offers(): void {
		$file  = dirname( __DIR__, 3 ) . '/plume-proxy/src/chat-tool-names.json';
		$known = json_decode( (string) file_get_contents( $file ), true )['tools'];

		$offered = array_diff(
			array_keys( ToolAbilities::registrations() ),
			array_map( [ ToolAbilities::class, 'ability_name' ], ToolRegistry::NOT_OFFERED_IN_CHAT )
		);
		// Plume Pro's own tools are offered beside these, and its tests keep them on the list.
		$known = array_diff( $known, [ 'change_contact_detail' ] );
		$known = array_map( [ ToolAbilities::class, 'ability_name' ], $known );
		sort( $offered );
		sort( $known );

		$this->assertSame( $offered, $known, 'Update plume-proxy/src/chat-tool-names.json.' );
	}
}
